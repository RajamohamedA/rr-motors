<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\CustomerPayment;
use App\Models\CustomerPaymentAllocation;
use App\Services\Api\BranchMetrics;
use App\Services\Payments\CustomerPaymentService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Money received from customers against their outstanding.
 */
class CustomerPaymentController extends ApiController
{
    public function __construct(
        private readonly CustomerPaymentService $payments
    ) {}

    /** GET /customer-payments?customer_id=&from=&to= */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'customer_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
        [$companyId, $storeId] = $this->context($request);

        $page = CustomerPayment::query()
            ->forContext($companyId, $storeId)
            ->with(['customer:id,customer_name', 'account:id,account_name'])
            ->when($filters['customer_id'] ?? null, fn(Builder $q, $id) => $q->where('customer_id', $id))
            ->when($filters['from'] ?? null, fn(Builder $q, $d) => $q->whereDate('payment_date', '>=', $d))
            ->when($filters['to'] ?? null, fn(Builder $q, $d) => $q->whereDate('payment_date', '<=', $d))
            ->latest('payment_date')
            ->latest('id')
            ->paginate($this->perPage($request));

        return $this->paginated($page, fn(CustomerPayment $p) => $this->paymentPayload($p));
    }

    /** GET /customer-payments/{id} */
    public function show(Request $request, int $payment): JsonResponse
    {
        $model = $this->find($request, $payment);

        return $this->ok($this->paymentPayload($model, true));
    }

    /**
     * POST /customer-payments — collect due from a customer.
     * {
     *   customer_id, account_id, amount, payment_mode, payment_date?,
     *   reference_no?, remarks?,
     *   allocations?: [{sale_id, amount}]   // omit to settle oldest invoices first
     * }
     * Any amount not allocated to an invoice stays as customer advance.
     */
    public function store(Request $request): JsonResponse
    {
        [$companyId, $storeId] = $this->context($request);

        $input = $request->all();
        $input['payment_date'] = $input['payment_date'] ?? BranchMetrics::today();

        $validated = validator($input, CustomerPaymentService::rules())->validate();

        if (!array_key_exists('allocations', $request->all())) {
            $validated['allocations'] = $this->payments->oldestFirstAllocations(
                (int) $validated['customer_id'],
                (float) $validated['amount'],
                $companyId,
                $storeId
            );
        }

        $payment = $this->payments->create($validated, $companyId, $storeId, (int) $request->user()->id);

        return $this->created(
            $this->paymentPayload($payment->fresh(), true),
            "Payment {$payment->receipt_no} recorded."
        );
    }

    /** GET /customer-payments/{id}/pdf — receipt to share. */
    public function pdf(Request $request, int $payment): Response
    {
        $model = $this->find($request, $payment);
        $model->load(['company', 'store', 'customer', 'account', 'allocations.sale', 'creator:id,name', 'canceller:id,name']);

        return Pdf::loadView('customer_payments.pdf', ['payment' => $model, 'paper' => 'a4'])
            ->setPaper('a4', 'portrait')
            ->download("customer-payment-{$model->receipt_no}.pdf");
    }

    private function find(Request $request, int $id): CustomerPayment
    {
        [$companyId, $storeId] = $this->context($request);

        return CustomerPayment::query()->forContext($companyId, $storeId)->findOrFail($id);
    }

    private function paymentPayload(CustomerPayment $p, bool $detailed = false): array
    {
        $p->loadMissing(['customer:id,customer_name', 'account:id,account_name']);

        $data = [
            'id' => $p->id,
            'receipt_no' => $p->receipt_no,
            'payment_date' => $this->date($p->payment_date),
            'customer_id' => $p->customer_id,
            'customer' => $p->customer?->customer_name,
            'account' => $p->account?->account_name,
            'payment_mode' => $p->payment_mode,
            'amount' => $this->money($p->amount),
            'reference_no' => $p->reference_no,
            'status' => $p->status,
        ];

        if ($detailed) {
            $p->loadMissing('allocations.sale:id,invoice_no,balance_amount');
            $allocated = $p->allocations->sum('allocated_amount');

            $data += [
                'remarks' => $p->remarks,
                'allocations' => $p->allocations->map(fn(CustomerPaymentAllocation $a) => [
                    'sale_id' => $a->sale_id,
                    'invoice_no' => $a->sale?->invoice_no,
                    'amount' => $this->money($a->allocated_amount),
                    'invoice_balance_now' => $this->money($a->sale?->balance_amount),
                ])->values(),
                'unallocated_advance' => $this->money((float) $p->amount - (float) $allocated),
            ];
        }

        return $data;
    }
}
