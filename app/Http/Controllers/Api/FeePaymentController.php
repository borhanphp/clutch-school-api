<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FeeInvoice;
use App\Models\FeePayment;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class FeePaymentController extends Controller
{
    public const METHODS = ['cash', 'card', 'bank', 'mobile', 'online', 'cheque']; // mobile: bKash, Nagad, Rocket...

    public function index(Request $request)
    {
        $query = FeePayment::query()
            ->with(['invoice:id,title,student_id', 'invoice.student:id,first_name,last_name,admission_no', 'receiver:id,name'])
            ->when($request->filled('fee_invoice_id'), fn ($q) => $q->where('fee_invoice_id', $request->integer('fee_invoice_id')))
            ->when($request->filled('method'), fn ($q) => $q->where('method', $request->query('method')))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('paid_on', '>=', $request->date('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('paid_on', '<=', $request->date('to')))
            ->latest('paid_on')
            ->latest('id');

        return $this->paginate(
            $this->applySearch($query, $request, ['reference', 'invoice.title', 'invoice.student.first_name', 'invoice.student.last_name', 'invoice.student.admission_no']),
            $request,
        );
    }

    /** A payment with everything a printed receipt needs. Families may view their own. */
    public function show(Request $request, FeePayment $feePayment): FeePayment
    {
        abort_if($request->user()->role === 'teacher', 403, 'Teachers do not have access to fee records.');
        $feePayment->load(['invoice.student.section.schoolClass:id,name', 'invoice.student.guardian:id,name', 'receiver:id,name']);
        $this->authorizeStudent($request, $feePayment->invoice->student_id);
        $feePayment->invoice->loadSum('payments', 'amount');

        return $feePayment;
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'fee_invoice_id' => ['required', 'exists:fee_invoices,id'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'paid_on' => ['required', 'date', 'before_or_equal:today'],
            'method' => ['required', Rule::in(self::METHODS)],
            'reference' => ['nullable', 'string', 'max:255'],
        ]);

        $payment = DB::transaction(function () use ($data, $request) {
            $invoice = FeeInvoice::lockForUpdate()->findOrFail($data['fee_invoice_id']);

            if ($data['amount'] > $invoice->balance + 0.001) {
                abort(422, 'Payment exceeds the outstanding balance of '.number_format($invoice->balance, 2).'.');
            }

            $payment = $invoice->payments()->create([...$data, 'received_by' => $request->user()->id]);
            $invoice->refreshStatus();

            return $payment;
        });

        return response()->json($payment->load('invoice'), 201);
    }

    public function destroy(FeePayment $feePayment): JsonResponse
    {
        DB::transaction(function () use ($feePayment) {
            $invoice = $feePayment->invoice;
            $feePayment->delete();
            $invoice->refreshStatus();
        });

        return response()->json(null, 204);
    }

    /** Collections between two dates (?from=&to=, default this month): totals by method and by day. */
    public function collections(Request $request): JsonResponse
    {
        $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from']]);
        $from = $request->filled('from') ? CarbonImmutable::parse($request->query('from')) : CarbonImmutable::today()->startOfMonth();
        $to = $request->filled('to') ? CarbonImmutable::parse($request->query('to')) : CarbonImmutable::today();

        $base = FeePayment::whereBetween('paid_on', [$from->toDateString(), $to->toDateString()]);

        $byMethod = (clone $base)->select('method', DB::raw('SUM(amount) as total'), DB::raw('count(*) as payments'))
            ->groupBy('method')->get()
            ->map(fn ($r) => ['method' => $r->method, 'total' => round((float) $r->total, 2), 'payments' => (int) $r->payments]);

        $byDay = (clone $base)->select('paid_on', DB::raw('SUM(amount) as total'))
            ->groupBy('paid_on')->orderBy('paid_on')->get()
            ->map(fn ($r) => ['date' => CarbonImmutable::parse($r->paid_on)->toDateString(), 'total' => round((float) $r->total, 2)]);

        return response()->json([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'total' => round((float) (clone $base)->sum('amount'), 2),
            'payments' => (clone $base)->count(),
            'by_method' => $byMethod,
            'by_day' => $byDay,
        ]);
    }
}
