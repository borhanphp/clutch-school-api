<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\FeeInvoice;
use App\Models\FeeType;
use App\Models\Student;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FeeInvoiceController extends Controller
{
    public function index(Request $request)
    {
        $this->denyTeachers($request);
        $ids = $request->user()->accessibleStudentIds();

        $query = FeeInvoice::query()
            ->with(['student:id,first_name,last_name,admission_no,section_id', 'student.section.schoolClass:id,name'])
            ->withSum('payments', 'amount')
            ->when($ids !== null, fn ($q) => $q->whereIn('student_id', $ids))
            ->when($request->filled('student_id'), fn ($q) => $q->where('student_id', $request->integer('student_id')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->when($request->filled('fee_type_id'), fn ($q) => $q->where('fee_type_id', $request->integer('fee_type_id')))
            ->when($request->filled('section_id'), fn ($q) => $q->whereHas('student', fn ($s) => $s->where('section_id', $request->integer('section_id'))))
            ->when($request->boolean('overdue'), fn ($q) => $q->where('status', '!=', 'paid')->whereDate('due_date', '<', now()))
            ->latest('due_date')
            ->latest('id');

        return $this->paginate(
            $this->applySearch($query, $request, ['title', 'student.first_name', 'student.last_name', 'student.admission_no']),
            $request,
        );
    }

    /**
     * Create an invoice for one student (student_id), or the same invoice for every
     * active student in a class (school_class_id) or section (section_id).
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'student_id' => ['required_without_all:school_class_id,section_id', 'nullable', 'exists:students,id'],
            'school_class_id' => ['nullable', 'exists:school_classes,id'],
            'section_id' => ['nullable', 'exists:sections,id'],
            'academic_year_id' => ['nullable', 'exists:academic_years,id'],
            'fee_type_id' => ['nullable', 'exists:fee_types,id'],
            'title' => ['required_without:fee_type_id', 'nullable', 'string', 'max:255'],
            'amount' => ['required_without:fee_type_id', 'nullable', 'numeric', 'min:0.01'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'due_date' => ['required', 'date'],
            'notes' => ['nullable', 'string'],
        ]);

        $data['academic_year_id'] ??= AcademicYear::current()?->id;
        $data['discount'] ??= 0;

        // A fee type fills in the title and amount when they are left blank.
        if (! empty($data['fee_type_id'])) {
            $type = FeeType::find($data['fee_type_id']);
            $data['title'] ??= $type->name;
            $data['amount'] ??= $type->amount;
        }
        if ($data['discount'] > $data['amount']) {
            throw ValidationException::withMessages(['discount' => 'The discount cannot be more than the amount.']);
        }

        $studentIds = match (true) {
            ! empty($data['student_id']) => [$data['student_id']],
            ! empty($data['section_id']) => Student::where('section_id', $data['section_id'])->where('status', 'active')->pluck('id')->all(),
            default => Student::where('status', 'active')
                ->whereHas('section', fn ($q) => $q->where('school_class_id', $data['school_class_id']))
                ->pluck('id')->all(),
        };

        abort_if(empty($studentIds), 422, 'No active students found to invoice.');

        $fields = Arr::only($data, ['academic_year_id', 'fee_type_id', 'title', 'amount', 'discount', 'due_date', 'notes']);
        $invoices = DB::transaction(fn () => collect($studentIds)->map(
            fn ($id) => FeeInvoice::create([...$fields, 'student_id' => $id, 'status' => 'unpaid'])
        ));

        return response()->json([
            'message' => count($invoices).' invoice(s) created.',
            'count' => count($invoices),
            'data' => $invoices->count() === 1 ? $invoices->first() : null,
        ], 201);
    }

    public function show(Request $request, FeeInvoice $feeInvoice): FeeInvoice
    {
        $this->denyTeachers($request);
        $this->authorizeStudent($request, $feeInvoice->student_id);

        return $feeInvoice->load(['student.section.schoolClass', 'student.guardian:id,name,phone', 'academicYear:id,name', 'feeType:id,name', 'payments.receiver:id,name'])
            ->loadSum('payments', 'amount');
    }

    public function update(Request $request, FeeInvoice $feeInvoice): FeeInvoice
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'discount' => ['nullable', 'numeric', 'min:0', 'lte:amount'],
            'due_date' => ['required', 'date'],
            'academic_year_id' => ['nullable', 'exists:academic_years,id'],
            'notes' => ['nullable', 'string'],
        ]);
        $data['discount'] ??= 0;

        $paid = (float) $feeInvoice->payments()->sum('amount');
        if ($paid > $data['amount'] - $data['discount'] + 0.001) {
            throw ValidationException::withMessages([
                'amount' => 'The amount after discount cannot be less than what has already been paid ('.number_format($paid, 2).').',
            ]);
        }

        $feeInvoice->update($data);
        $feeInvoice->refreshStatus();

        return $feeInvoice->loadSum('payments', 'amount');
    }

    public function destroy(FeeInvoice $feeInvoice): JsonResponse
    {
        $feeInvoice->delete();

        return response()->json(null, 204);
    }

    /** Fees are handled by the office (admin) and visible to the family; teachers have no access. */
    private function denyTeachers(Request $request): void
    {
        abort_if($request->user()->role === 'teacher', 403, 'Teachers do not have access to fee records.');
    }

    /** Totals for the fee overview cards. */
    public function summary(): JsonResponse
    {
        $invoiced = (float) FeeInvoice::sum('amount');
        $discount = (float) FeeInvoice::sum('discount');
        $collected = (float) DB::table('fee_payments')->sum('amount');

        return response()->json([
            'invoiced' => round($invoiced, 2),
            'discount' => round($discount, 2),
            'collected' => round($collected, 2),
            'outstanding' => round($invoiced - $discount - $collected, 2),
            'overdue_count' => FeeInvoice::where('status', '!=', 'paid')->whereDate('due_date', '<', now())->count(),
            'by_status' => FeeInvoice::select('status', DB::raw('count(*) as total'))->groupBy('status')->pluck('total', 'status'),
        ]);
    }
}
