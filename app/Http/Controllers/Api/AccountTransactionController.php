<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccountCategory;
use App\Models\AccountTransaction;
use App\Models\FeePayment;
use App\Models\Teacher;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The school's books: income and expenses entered by the office, plus payroll.
 * Fee payments are counted as income in the summary automatically (they are not copied here).
 */
class AccountTransactionController extends Controller
{
    public function index(Request $request)
    {
        $query = AccountTransaction::query()
            ->with(['category:id,name,type', 'teacher.user:id,name', 'creator:id,name'])
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->query('type')))
            ->when($request->filled('account_category_id'), fn ($q) => $q->where('account_category_id', $request->integer('account_category_id')))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('date', '>=', $request->date('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('date', '<=', $request->date('to')))
            ->latest('date')
            ->latest('id');

        return $this->paginate($this->applySearch($query, $request, ['description', 'payee', 'reference', 'category.name']), $request);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $transaction = AccountTransaction::create([...$data, 'created_by' => $request->user()->id]);

        return response()->json($transaction->load('category:id,name,type'), 201);
    }

    public function update(Request $request, AccountTransaction $accountTransaction): AccountTransaction
    {
        $accountTransaction->update($this->validated($request));

        return $accountTransaction->load('category:id,name,type');
    }

    public function destroy(AccountTransaction $accountTransaction): JsonResponse
    {
        $accountTransaction->delete();

        return response()->json(null, 204);
    }

    /** Income vs expenses for a year (?year=), month by month and by category. */
    public function summary(Request $request): JsonResponse
    {
        $year = $request->integer('year', now()->year);
        $from = CarbonImmutable::create($year)->startOfYear()->toDateString();
        $to = CarbonImmutable::create($year)->endOfYear()->toDateString();

        $months = collect(range(1, 12))->mapWithKeys(fn ($m) => [$m => ['fees' => 0.0, 'other_income' => 0.0, 'expense' => 0.0]])->all();

        // Grouped by day in SQL, bucketed by month here (portable across databases).
        FeePayment::whereBetween('paid_on', [$from, $to])
            ->select('paid_on', DB::raw('SUM(amount) as total'))->groupBy('paid_on')->get()
            ->each(function ($r) use (&$months) {
                $months[CarbonImmutable::parse($r->paid_on)->month]['fees'] += (float) $r->total;
            });

        $transactions = AccountTransaction::with('category:id,name')
            ->whereBetween('date', [$from, $to])
            ->get(['id', 'type', 'account_category_id', 'amount', 'date']);

        foreach ($transactions as $t) {
            $months[$t->date->month][$t->type === 'income' ? 'other_income' : 'expense'] += $t->amount;
        }

        $byCategory = fn (string $type) => $transactions->where('type', $type)
            ->groupBy('account_category_id')
            ->map(fn ($rows) => ['category' => $rows->first()->category?->name, 'total' => round($rows->sum('amount'), 2)])
            ->sortByDesc('total')->values();

        $monthly = collect($months)->map(fn ($m, $i) => [
            'month' => sprintf('%d-%02d', $year, $i),
            'fees' => round($m['fees'], 2),
            'other_income' => round($m['other_income'], 2),
            'income' => round($m['fees'] + $m['other_income'], 2),
            'expense' => round($m['expense'], 2),
            'net' => round($m['fees'] + $m['other_income'] - $m['expense'], 2),
        ])->values();

        return response()->json([
            'year' => $year,
            'totals' => [
                'fees' => round($monthly->sum('fees'), 2),
                'other_income' => round($monthly->sum('other_income'), 2),
                'income' => round($monthly->sum('income'), 2),
                'expense' => round($monthly->sum('expense'), 2),
                'net' => round($monthly->sum('net'), 2),
            ],
            'monthly' => $monthly,
            'income_by_category' => [
                ['category' => 'Student fees', 'total' => round($monthly->sum('fees'), 2)],
                ...$byCategory('income'),
            ],
            'expense_by_category' => $byCategory('expense'),
        ]);
    }

    /** Salary status of every active teacher for a month (?month=YYYY-MM). */
    public function payroll(Request $request): JsonResponse
    {
        $data = $request->validate(['month' => ['nullable', 'date_format:Y-m']]);
        $month = $data['month'] ?? now()->format('Y-m');

        $paid = AccountTransaction::where('period', $month)->whereNotNull('teacher_id')->get()->keyBy('teacher_id');

        $teachers = Teacher::with('user:id,name,is_active')->get()
            ->filter(fn ($t) => $t->user?->is_active || $paid->has($t->id))
            ->sortBy('user.name')->values();

        $rows = $teachers->map(fn (Teacher $t) => [
            'teacher_id' => $t->id,
            'name' => $t->user?->name,
            'employee_no' => $t->employee_no,
            'salary' => $t->salary,
            'payment' => $paid->get($t->id)?->only(['id', 'amount', 'date', 'method', 'reference']),
        ]);

        return response()->json([
            'month' => $month,
            'rows' => $rows,
            'total_salary' => round($rows->sum('salary'), 2),
            'total_paid' => round($paid->sum('amount'), 2),
        ]);
    }

    /** Pay the month's salary to the selected teachers (or everyone unpaid). Each becomes an expense. */
    public function runPayroll(Request $request): JsonResponse
    {
        $data = $request->validate([
            'month' => ['required', 'date_format:Y-m'],
            'date' => ['required', 'date', 'before_or_equal:today'],
            'method' => ['required', Rule::in(AccountTransaction::METHODS)],
            'teacher_ids' => ['nullable', 'array'],
            'teacher_ids.*' => ['integer', 'exists:teachers,id'],
        ]);

        $already = AccountTransaction::where('period', $data['month'])->whereNotNull('teacher_id')->pluck('teacher_id')->all();

        $teachers = Teacher::with('user:id,name,is_active')
            ->when(! empty($data['teacher_ids']), fn ($q) => $q->whereIn('id', $data['teacher_ids']))
            ->whereNotIn('id', $already)
            ->where('salary', '>', 0)
            ->get()
            ->filter(fn ($t) => $t->user?->is_active);

        if ($teachers->isEmpty()) {
            throw ValidationException::withMessages(['teacher_ids' => 'Everyone selected has already been paid for this month, or has no salary set.']);
        }

        $category = AccountCategory::firstOrCreate(['name' => AccountCategory::SALARIES, 'type' => 'expense']);
        $label = CarbonImmutable::parse($data['month'].'-01')->format('F Y');

        DB::transaction(function () use ($teachers, $data, $category, $label, $request) {
            foreach ($teachers as $t) {
                AccountTransaction::create([
                    'type' => 'expense',
                    'account_category_id' => $category->id,
                    'amount' => $t->salary,
                    'date' => $data['date'],
                    'description' => "Salary - {$label}",
                    'payee' => $t->user?->name,
                    'method' => $data['method'],
                    'teacher_id' => $t->id,
                    'period' => $data['month'],
                    'created_by' => $request->user()->id,
                ]);
            }
        });

        return response()->json([
            'message' => $teachers->count().' salary payment(s) recorded.',
            'count' => $teachers->count(),
            'total' => round($teachers->sum('salary'), 2),
        ], 201);
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(['income', 'expense'])],
            'account_category_id' => ['required', Rule::exists('account_categories', 'id')->where('type', $request->input('type'))],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'date' => ['required', 'date'],
            'description' => ['required', 'string', 'max:255'],
            'payee' => ['nullable', 'string', 'max:255'],
            'method' => ['required', Rule::in(AccountTransaction::METHODS)],
            'reference' => ['nullable', 'string', 'max:255'],
        ]);

        return $data;
    }
}
