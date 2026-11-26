<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Customer;
use App\Models\CustomerPaymentAllocation;
use App\Models\Product;
use App\Models\SaleItems;
use App\Models\SalePayment;
use App\Models\Sales;
use App\Services\Api\BranchMetrics;
use App\Services\Sales\SaleService;
use App\Services\WalkInCustomerService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sales, invoices and sales reports for the selected branch.
 */
class SaleController extends ApiController
{
    public function __construct(
        private readonly SaleService $sales,
        private readonly BranchMetrics $metrics
    ) {}

    /**
     * GET /sales — invoice list.
     * Filters: search (invoice no / customer / mobile), customer_id,
     * payment_status (Paid|Partially Paid|Unpaid), status, from, to, billing_type.
     */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'customer_id' => ['nullable', 'integer'],
            'payment_status' => ['nullable', Rule::in(['Paid', 'Partially Paid', 'Unpaid'])],
            'status' => ['nullable', 'string', 'max:30'],
            'billing_type' => ['nullable', Rule::in(['gst', 'non_gst'])],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
        [$companyId, $storeId] = $this->context($request);

        $query = $this->filteredQuery($filters, $companyId, $storeId);

        $totals = (clone $query)
            ->where('status', '!=', 'Cancelled')
            ->selectRaw('COUNT(*) AS bills, COALESCE(SUM(grand_total),0) AS total, COALESCE(SUM(balance_amount),0) AS balance')
            ->first();

        $page = $query
            ->with('customer:id,customer_name,mobile')
            ->withCount('items')
            ->latest('invoice_date')
            ->latest('id')
            ->paginate($this->perPage($request));

        return $this->paginated($page, fn(Sales $s) => $this->saleRow($s), [
            'totals' => [
                'bills' => (int) ($totals->bills ?? 0),
                'grand_total' => $this->money($totals->total ?? 0),
                'balance_amount' => $this->money($totals->balance ?? 0),
            ],
        ]);
    }

    /**
     * GET /sales/summary?from=&to= (default: today) — sales report.
     */
    public function summary(Request $request): JsonResponse
    {
        $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
        [$companyId, $storeId] = $this->context($request);

        $to = $request->query('to') ?: BranchMetrics::today();
        $from = $request->query('from') ?: $to;

        $days = Carbon::parse($from)->diffInDays(Carbon::parse($to)) + 1;

        return $this->ok([
            'totals' => $this->metrics->sales($companyId, $storeId, $from, $to),
            'expenses' => $this->metrics->expenses($companyId, $storeId, $from, $to),
            'daily' => $days <= 92 ? $this->metrics->dailySales($companyId, $storeId, (int) $days, $to) : [],
            'top_products' => $this->metrics->topProducts($companyId, $storeId, $from, $to, 10),
        ]);
    }

    /** GET /sales/{id} — full invoice. */
    public function show(Request $request, int $sale): JsonResponse
    {
        return $this->ok($this->invoicePayload($this->find($request, $sale)));
    }

    /** GET /sales/{id}/pdf?paper=a4|a5 — same PDF as the web invoice. */
    public function pdf(Request $request, int $sale): Response
    {
        $request->validate(['paper' => ['nullable', Rule::in(['a4', 'a5'])]]);
        $model = $this->find($request, $sale);
        $paper = $request->query('paper', 'a4');

        $model->load(['company', 'store', 'customer', 'mechanic', 'items.product.unit', 'items.godown']);

        return Pdf::loadView('sales.pdf', ['sale' => $model, 'paper' => $paper])
            ->setPaper($paper, 'portrait')
            ->download('invoice-' . $model->invoice_no . '-' . strtoupper($paper) . '.pdf');
    }

    /**
     * POST /sales — new sale invoice.
     *
     * {
     *   customer_id?: int            (omit for walk-in; walk-in must pay in full)
     *   invoice_date?: date          (default today)
     *   billing_type?: gst|non_gst   (default gst)
     *   price_includes_gst?: bool
     *   items: [{ product_id, quantity, sale_price?, godown_id?, free_quantity?,
     *             discount_type?: percentage|fixed, discount_value?, gst_percent? }]
     *   final_discount?: number
     *   payments?: [{ account_id, payment_mode, amount, reference_no? }]
     *   remarks?: string
     * }
     * Unpaid balance is added to the customer's outstanding.
     */
    public function store(Request $request, WalkInCustomerService $walkIn): JsonResponse
    {
        [$companyId, $storeId] = $this->context($request);

        $data = $request->validate([
            'customer_id' => ['nullable', 'integer'],
            'invoice_date' => ['nullable', 'date'],
            'billing_type' => ['nullable', Rule::in(['gst', 'non_gst'])],
            'price_includes_gst' => ['nullable', 'boolean'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001'],
            'items.*.sale_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.godown_id' => ['nullable', 'integer'],
            'items.*.free_quantity' => ['nullable', 'numeric', 'min:0'],
            'items.*.discount_type' => ['nullable', Rule::in(['percentage', 'fixed'])],
            'items.*.discount_value' => ['nullable', 'numeric', 'min:0'],
            'items.*.gst_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'final_discount' => ['nullable', 'numeric', 'min:0'],
            'payments' => ['nullable', 'array', 'max:10'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);

        $isWalkIn = empty($data['customer_id']);
        $customerId = $isWalkIn
            ? $this->walkInCustomerId($request, $walkIn)
            : (int) $data['customer_id'];

        // Default selling price from the product master when not sent.
        $prices = Product::query()
            ->forContext($companyId, $storeId)
            ->whereIn('id', collect($data['items'])->pluck('product_id'))
            ->pluck('selling_price', 'id');

        $items = collect($data['items'])->values();

        $input = [
            'invoice_date' => $data['invoice_date'] ?? BranchMetrics::today(),
            'billing_type' => $data['billing_type'] ?? 'gst',
            'price_includes_gst' => (bool) ($data['price_includes_gst'] ?? false),
            'customer_id' => $customerId,
            'sale_source' => 'customer',
            'final_discount' => $data['final_discount'] ?? 0,
            'remarks' => $data['remarks'] ?? null,
            'payments' => array_values($data['payments'] ?? []),
            'product_id' => $items->pluck('product_id')->all(),
            'godown_id' => $items->map(fn($i) => $i['godown_id'] ?? null)->all(),
            'qty' => $items->pluck('quantity')->all(),
            'free_quantity' => $items->map(fn($i) => $i['free_quantity'] ?? 0)->all(),
            'sale_price' => $items->map(fn($i) => $i['sale_price'] ?? ($prices[$i['product_id']] ?? 0))->all(),
            'discount_type' => $items->map(fn($i) => $i['discount_type'] ?? null)->all(),
            'discount_value' => $items->map(fn($i) => $i['discount_value'] ?? 0)->all(),
            'gst' => $items->map(fn($i) => $i['gst_percent'] ?? null)->all(),
        ];

        try {
            $validated = Validator::make($input, SaleService::rules())->validate();

            $sale = DB::transaction(function () use ($validated, $companyId, $storeId, $request, $isWalkIn) {
                $sale = $this->sales->create($validated, $companyId, $storeId, (int) $request->user()->id);

                if ($isWalkIn && (float) $sale->balance_amount > 0.009) {
                    throw ValidationException::withMessages([
                        'payments' => 'Walk-in sales must be paid in full. Select a customer to give credit.',
                    ]);
                }

                return $sale;
            });
        } catch (ValidationException $e) {
            throw ValidationException::withMessages($this->mapItemErrors($e->errors()));
        }

        return $this->created(
            $this->invoicePayload($sale->fresh()),
            "Invoice {$sale->invoice_no} created."
        );
    }

    // ---------------------------------------------------------------- helpers

    private function walkInCustomerId(Request $request, WalkInCustomerService $walkIn): int
    {
        [$companyId, $storeId] = $this->context($request);

        $customer = $walkIn->getForStore($companyId, $storeId)
            ?? $walkIn->attachToStore($request->attributes->get('company'), $this->branch($request));

        return (int) $customer->id;
    }

    /** Translate web-form error keys (qty.0) back to API keys (items.0.quantity). */
    private function mapItemErrors(array $errors): array
    {
        $map = [
            'product_id' => 'product_id',
            'qty' => 'quantity',
            'sale_price' => 'sale_price',
            'godown_id' => 'godown_id',
            'free_quantity' => 'free_quantity',
            'discount_type' => 'discount_type',
            'discount_value' => 'discount_value',
            'item_discount' => 'discount_value',
            'gst' => 'gst_percent',
        ];

        $out = [];
        foreach ($errors as $key => $messages) {
            if (preg_match('/^(' . implode('|', array_keys($map)) . ')\.(\d+)$/', $key, $m)) {
                $key = "items.{$m[2]}.{$map[$m[1]]}";
            } elseif (in_array($key, ['product_id', 'qty', 'sale_price', 'godown_id'], true)) {
                $key = 'items';
            }

            $out[$key] = array_merge($out[$key] ?? [], (array) $messages);
        }

        return $out;
    }

    private function filteredQuery(array $filters, int $companyId, int $storeId): Builder
    {
        $search = trim((string) ($filters['search'] ?? ''));

        return Sales::query()
            ->forContext($companyId, $storeId)
            ->when($search !== '', fn(Builder $q) => $q->where(function (Builder $q) use ($search) {
                $like = '%' . $search . '%';
                $q->where('invoice_no', 'like', $like)
                    ->orWhereHas('customer', fn(Builder $c) => $c
                        ->where('customer_name', 'like', $like)
                        ->orWhere('mobile', 'like', $like));
            }))
            ->when($filters['customer_id'] ?? null, fn(Builder $q, $id) => $q->where('customer_id', $id))
            ->when($filters['payment_status'] ?? null, fn(Builder $q, $v) => $q->where('payment_status', $v))
            ->when($filters['status'] ?? null, fn(Builder $q, $v) => $q->where('status', $v))
            ->when($filters['billing_type'] ?? null, fn(Builder $q, $v) => $q->where('billing_type', $v))
            ->when($filters['from'] ?? null, fn(Builder $q, $d) => $q->whereDate('invoice_date', '>=', $d))
            ->when($filters['to'] ?? null, fn(Builder $q, $d) => $q->whereDate('invoice_date', '<=', $d));
    }

    private function find(Request $request, int $id): Sales
    {
        [$companyId, $storeId] = $this->context($request);

        return Sales::query()->forContext($companyId, $storeId)->findOrFail($id);
    }

    private function saleRow(Sales $s): array
    {
        return [
            'id' => $s->id,
            'invoice_no' => $s->invoice_no,
            'invoice_date' => $this->date($s->invoice_date),
            'customer_id' => $s->customer_id,
            'customer' => $s->customer?->customer_name,
            'customer_mobile' => $s->customer?->mobile,
            'items_count' => $s->items_count ?? null,
            'billing_type' => $s->billing_type,
            'grand_total' => $this->money($s->grand_total),
            'paid_amount' => $this->money($s->paid_amount),
            'balance_amount' => $this->money($s->balance_amount),
            'payment_status' => $s->payment_status,
            'status' => $s->status,
        ];
    }

    private function invoicePayload(Sales $sale): array
    {
        $sale->load([
            'customer',
            'items.product:id,product_name,product_code',
            'items.godown:id,godown_name',
            'salePayments.account:id,account_name',
            'paymentAllocations.customerPayment:id,receipt_no,payment_date,payment_mode',
        ]);

        $customer = $sale->customer;

        return $this->saleRow($sale) + [
            'customer_details' => $customer ? [
                'id' => $customer->id,
                'code' => $customer->customer_code,
                'name' => $customer->customer_name,
                'mobile' => $customer->mobile,
                'gst_number' => $customer->gst_number,
                'is_walk_in' => $customer->customer_type === 'walk_in',
            ] : null,
            'sub_total' => $this->money($sale->sub_total),
            'gst_total' => $this->money($sale->gst_total),
            'final_discount' => $this->money($sale->final_discount),
            'round_off' => $this->money($sale->round_off),
            'advance_used' => $this->money($sale->advance_used),
            'remarks' => $sale->remarks,
            'items' => $sale->items->map(fn(SaleItems $i) => [
                'product_id' => $i->product_id,
                'product' => $i->product?->product_name,
                'code' => $i->product?->product_code,
                'location' => $i->godown?->godown_name ?? 'Shop',
                'quantity' => round((float) $i->quantity, 3),
                'free_quantity' => round((float) $i->free_quantity, 3),
                'sale_price' => $this->money($i->sale_price),
                'discount' => $this->money($i->discount),
                'gst_percent' => (float) $i->gst_percent,
                'gst_amount' => $this->money($i->gst_amount),
                'line_total' => $this->money($i->line_total),
                'gross_profit' => $this->money($i->gross_profit),
            ])->values(),
            'payments_at_sale' => $sale->salePayments->map(fn(SalePayment $p) => [
                'id' => $p->id,
                'date' => $this->date($p->payment_date),
                'account' => $p->account?->account_name,
                'payment_mode' => $p->payment_mode,
                'amount' => $this->money($p->amount),
                'reference_no' => $p->reference_no,
                'status' => $p->status,
            ])->values(),
            'later_receipts' => $sale->paymentAllocations->map(fn(CustomerPaymentAllocation $a) => [
                'receipt_id' => $a->customer_payment_id,
                'receipt_no' => $a->customerPayment?->receipt_no,
                'date' => $this->date($a->customerPayment?->payment_date),
                'payment_mode' => $a->customerPayment?->payment_mode,
                'amount' => $this->money($a->allocated_amount),
            ])->values(),
        ];
    }
}
