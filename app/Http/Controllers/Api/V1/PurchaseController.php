<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use App\Services\Purchases\PurchaseService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Supplier purchases (stock in) and supplier lookups for the branch.
 */
class PurchaseController extends ApiController
{
    public function __construct(
        private readonly PurchaseService $purchases
    ) {}

    /** GET /suppliers?search= — with what the branch owes each supplier. */
    public function suppliers(Request $request): JsonResponse
    {
        [$companyId, $storeId] = $this->context($request);
        $search = trim((string) $request->query('search', ''));

        $page = Supplier::query()
            ->forContext($companyId, $storeId)
            ->where('status', true)
            ->when($search !== '', fn(Builder $q) => $q->where(function (Builder $q) use ($search) {
                $like = '%' . $search . '%';
                $q->where('supplier_name', 'like', $like)
                    ->orWhere('supplier_code', 'like', $like)
                    ->orWhere('phone', 'like', $like)
                    ->orWhere('gst_number', 'like', $like);
            }))
            ->addSelect([
                'payable' => SupplierLedgerEntry::query()
                    ->selectRaw('COALESCE(SUM(credit - debit), 0)')
                    ->whereColumn('supplier_ledger_entries.supplier_id', 'suppliers.id')
                    ->where('supplier_ledger_entries.company_id', $companyId)
                    ->where('supplier_ledger_entries.store_id', $storeId),
            ])
            ->orderBy('supplier_name')
            ->paginate($this->perPage($request, 50));

        return $this->paginated($page, fn(Supplier $s) => [
            'id' => $s->id,
            'code' => $s->supplier_code,
            'name' => $s->supplier_name,
            'phone' => $s->phone,
            'city' => $s->city,
            'gst_number' => $s->gst_number,
            'payable' => $this->money($s->payable),
        ]);
    }

    /** GET /purchases?search=&supplier_id=&from=&to= */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'supplier_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
        [$companyId, $storeId] = $this->context($request);
        $search = trim((string) ($filters['search'] ?? ''));

        $page = Purchase::query()
            ->where('company_id', $companyId)
            ->where('store_id', $storeId)
            ->with('supplier:id,supplier_name')
            ->withCount('items')
            ->when($search !== '', fn(Builder $q) => $q->where(function (Builder $q) use ($search) {
                $like = '%' . $search . '%';
                $q->where('purchase_no', 'like', $like)
                    ->orWhere('invoice_no', 'like', $like)
                    ->orWhereHas('supplier', fn(Builder $s) => $s->where('supplier_name', 'like', $like));
            }))
            ->when($filters['supplier_id'] ?? null, fn(Builder $q, $id) => $q->where('supplier_id', $id))
            ->when($filters['from'] ?? null, fn(Builder $q, $d) => $q->whereDate('purchase_date', '>=', $d))
            ->when($filters['to'] ?? null, fn(Builder $q, $d) => $q->whereDate('purchase_date', '<=', $d))
            ->latest('purchase_date')
            ->latest('id')
            ->paginate($this->perPage($request));

        return $this->paginated($page, fn(Purchase $p) => $this->purchasePayload($p));
    }

    /** GET /purchases/{id} */
    public function show(Request $request, int $purchase): JsonResponse
    {
        $model = $this->find($request, $purchase);
        $model->load([
            'supplier:id,supplier_name,phone,gst_number',
            'items.product:id,product_name,product_code',
            'items.godown:id,godown_name',
        ]);

        $data = $this->purchasePayload($model);
        $data['items'] = $model->items->map(fn($i) => [
            'product_id' => $i->product_id,
            'product' => $i->product?->product_name,
            'code' => $i->product?->product_code,
            'location' => $i->godown?->godown_name ?? 'Shop',
            'quantity' => round((float) $i->quantity, 3),
            'free_quantity' => round((float) $i->free_quantity, 3),
            'purchase_price' => $this->money($i->purchase_price),
            'discount' => $this->money($i->discount),
            'gst_percent' => (float) $i->gst_percent,
            'gst_amount' => $this->money($i->gst_amount),
            'line_total' => $this->money($i->line_total),
        ])->values();

        return $this->ok($data);
    }

    /**
     * POST /purchases — stock in from a supplier.
     * Same body as the web form: supplier_id, purchase_date, invoice_no?,
     * invoice_date?, tax_type (gst|non_gst), other_charges?, remarks?,
     * items:[{product_id, godown_id?, quantity, free_quantity?, purchase_price, discount?, gst_percent?}]
     * Pay the supplier separately (paid_amount must be 0, as on the web).
     */
    public function store(Request $request): JsonResponse
    {
        [$companyId, $storeId] = $this->context($request);

        $validated = $request->validate(
            PurchaseService::rules(),
            PurchaseService::messages()
        );

        $purchase = $this->purchases->create(
            $validated,
            $companyId,
            $storeId,
            $request->user()->id
        );

        return $this->created(
            $this->purchasePayload($purchase->load('supplier:id,supplier_name')->loadCount('items')),
            "Purchase {$purchase->purchase_no} saved and stock updated."
        );
    }

    private function find(Request $request, int $id): Purchase
    {
        [$companyId, $storeId] = $this->context($request);

        return Purchase::query()
            ->where('company_id', $companyId)
            ->where('store_id', $storeId)
            ->findOrFail($id);
    }

    private function purchasePayload(Purchase $p): array
    {
        return [
            'id' => $p->id,
            'purchase_no' => $p->purchase_no,
            'purchase_date' => $this->date($p->purchase_date),
            'supplier_id' => $p->supplier_id,
            'supplier' => $p->supplier?->supplier_name,
            'invoice_no' => $p->invoice_no,
            'invoice_date' => $this->date($p->invoice_date),
            'tax_type' => $p->tax_type,
            'items_count' => $p->items_count ?? null,
            'subtotal' => $this->money($p->subtotal),
            'discount' => $this->money($p->discount),
            'tax_amount' => $this->money($p->tax_amount),
            'other_charges' => $this->money($p->other_charges),
            'grand_total' => $this->money($p->grand_total),
            'paid_amount' => $this->money($p->paid_amount),
            'balance_amount' => $this->money($p->balance_amount),
            'remarks' => $p->remarks,
        ];
    }
}
