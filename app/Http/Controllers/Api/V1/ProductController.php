<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Product;
use App\Models\PurchaseItem;
use App\Models\StockLedger;
use App\Services\Products\ProductService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class ProductController extends ApiController
{
    public function __construct(
        private readonly ProductService $products
    ) {}

    /**
     * GET /products?search=&category_id=&brand_id=&stock_status=in_stock|low_stock|out_of_stock&per_page=
     */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'category_id' => ['nullable', 'integer'],
            'brand_id' => ['nullable', 'integer'],
            'stock_status' => ['nullable', Rule::in(['all', 'in_stock', 'low_stock', 'out_of_stock'])],
            'include_inactive' => ['nullable', 'boolean'],
        ]);
        [$companyId, $storeId] = $this->context($request);

        $search = trim((string) ($filters['search'] ?? ''));

        $query = Product::query()
            ->forContext($companyId, $storeId)
            ->with(['category:id,name', 'brand:id,brand_name', 'unit:id,unit_name,short_name'])
            ->when(!($filters['include_inactive'] ?? false), fn(Builder $q) => $q->active())
            ->when($search !== '', fn(Builder $q) => $q->where(function (Builder $q) use ($search) {
                $like = '%' . $search . '%';
                $q->where('product_name', 'like', $like)
                    ->orWhere('product_code', 'like', $like)
                    ->orWhere('barcode', $search)
                    ->orWhere('part_number', 'like', $like)
                    ->orWhere('manufacturer', 'like', $like);
            }))
            ->when($filters['category_id'] ?? null, fn(Builder $q, $id) => $q->where('category_id', $id))
            ->when($filters['brand_id'] ?? null, fn(Builder $q, $id) => $q->where('brand_id', $id))
            ->when(($filters['stock_status'] ?? 'all') !== 'all', function (Builder $q) use ($filters) {
                match ($filters['stock_status']) {
                    'out_of_stock' => $q->where('current_stock', '<=', 0),
                    'low_stock' => $q->where('current_stock', '>', 0)->whereColumn('current_stock', '<=', 'minimum_stock'),
                    'in_stock' => $q->where('current_stock', '>', 0),
                };
            })
            ->orderBy('product_name');

        return $this->paginated(
            $query->paginate($this->perPage($request)),
            fn(Product $p) => $this->productPayload($p)
        );
    }

    /** GET /products/{id} — details, stock by location, last purchase. */
    public function show(Request $request, int $product): JsonResponse
    {
        $model = $this->find($request, $product);
        $model->load(['category:id,name', 'brand:id,brand_name', 'unit:id,unit_name,short_name', 'supplier:id,supplier_name']);

        $latestIds = StockLedger::query()
            ->selectRaw('MAX(id)')
            ->where('company_id', $model->company_id)
            ->where('store_id', $model->store_id)
            ->where('product_id', $model->id)
            ->groupByRaw('COALESCE(godown_id, 0)');

        $locations = StockLedger::query()
            ->whereIn('id', $latestIds)
            ->with('godown:id,godown_name')
            ->get()
            ->map(fn(StockLedger $l) => [
                'godown_id' => $l->godown_id,
                'location' => $l->godown?->godown_name ?? 'Shop',
                'quantity' => round((float) $l->balance_qty, 3),
            ])
            ->values();

        $lastPurchase = PurchaseItem::query()
            ->where('product_id', $model->id)
            ->whereHas('purchase', fn(Builder $q) => $q
                ->where('company_id', $model->company_id)
                ->where('store_id', $model->store_id))
            ->with('purchase:id,purchase_no,purchase_date,supplier_id', 'purchase.supplier:id,supplier_name')
            ->latest('id')
            ->first();

        $data = $this->productPayload($model, true);
        $data['stock_locations'] = $locations;
        $data['last_purchase'] = $lastPurchase ? [
            'purchase_id' => $lastPurchase->purchase_id,
            'purchase_no' => $lastPurchase->purchase?->purchase_no,
            'date' => $this->date($lastPurchase->purchase?->purchase_date),
            'supplier' => $lastPurchase->purchase?->supplier?->supplier_name,
            'quantity' => round((float) $lastPurchase->quantity, 3),
            'purchase_price' => $this->money($lastPurchase->purchase_price),
        ] : null;

        return $this->ok($data);
    }

    /** GET /products/{id}/movements — stock ledger, newest first. */
    public function movements(Request $request, int $product): JsonResponse
    {
        $model = $this->find($request, $product);

        $page = StockLedger::query()
            ->where('company_id', $model->company_id)
            ->where('store_id', $model->store_id)
            ->where('product_id', $model->id)
            ->with('godown:id,godown_name')
            ->latest('id')
            ->paginate($this->perPage($request, 30));

        return $this->paginated($page, fn(StockLedger $l) => [
            'id' => $l->id,
            'date' => $this->date($l->transaction_date),
            'type' => $l->transaction_type,
            'reference_no' => $l->reference_no,
            'location' => $l->godown?->godown_name ?? 'Shop',
            'qty_in' => round((float) $l->qty_in, 3),
            'qty_out' => round((float) $l->qty_out, 3),
            'balance' => round((float) $l->balance_qty, 3),
            'remarks' => $l->remarks,
        ]);
    }

    /** POST /products (multipart allowed for `image`). */
    public function store(Request $request): JsonResponse
    {
        [$companyId, $storeId] = $this->context($request);

        // Opening stock is optional for the app: default to none, in the shop.
        $input = $request->all() + [
            'opening_stock' => 0,
            'opening_location' => 'shop',
        ];

        $validated = validator(
            $input,
            $this->products->rules($companyId, $storeId, null, $input)
        )->validate();

        $imagePath = $request->hasFile('image')
            ? $request->file('image')->store('products', 'public')
            : null;

        try {
            $product = $this->products->create($validated, $companyId, $storeId, $imagePath);
        } catch (\Throwable $e) {
            if ($imagePath) {
                Storage::disk('public')->delete($imagePath);
            }

            if ($e instanceof QueryException && $this->isDuplicate($e)) {
                abort(409, 'Product code or barcode already exists in this branch.');
            }

            throw $e;
        }

        return $this->created(
            $this->productPayload($product->fresh(['category', 'brand', 'unit']), true),
            "Product {$product->product_name} created."
        );
    }

    /** PUT /products/{id} — master fields only (stock changes via purchase/adjustment). */
    public function update(Request $request, int $product): JsonResponse
    {
        [$companyId, $storeId] = $this->context($request);
        $model = $this->find($request, $product);

        // Opening stock is not editable here (stock never changes on edit);
        // keep the stored value so the shared rules are satisfied.
        $input = $request->all() + [
            'opening_stock' => (float) $model->opening_stock,
            'opening_location' => 'shop',
        ];

        $validated = validator(
            $input,
            $this->products->rules($companyId, $storeId, $model, $input)
        )->validate();

        $newImage = $request->hasFile('image')
            ? $request->file('image')->store('products', 'public')
            : null;
        $oldImage = $model->image;

        try {
            $model = $this->products->update($model, $validated, $companyId, $storeId, $newImage);
        } catch (\Throwable $e) {
            if ($newImage) {
                Storage::disk('public')->delete($newImage);
            }

            if ($e instanceof QueryException && $this->isDuplicate($e)) {
                abort(409, 'Product code or barcode already exists in this branch.');
            }

            throw $e;
        }

        if ($newImage && $oldImage && $oldImage !== $newImage) {
            Storage::disk('public')->delete($oldImage);
        }

        return $this->ok(
            $this->productPayload($model->load(['category', 'brand', 'unit']), true),
            'Product updated.'
        );
    }

    private function find(Request $request, int $id): Product
    {
        [$companyId, $storeId] = $this->context($request);

        return Product::query()->forContext($companyId, $storeId)->findOrFail($id);
    }

    private function isDuplicate(QueryException $e): bool
    {
        $code = (string) ($e->errorInfo[0] ?? $e->getCode());

        return in_array($code, ['23000', '23505'], true)
            || str_contains(strtolower($e->getMessage()), 'unique');
    }

    public static function stockStatus(Product $p): string
    {
        $stock = (float) $p->current_stock;

        return match (true) {
            $stock <= 0 => 'out_of_stock',
            $stock <= (float) $p->minimum_stock => 'low_stock',
            default => 'in_stock',
        };
    }

    private function productPayload(Product $p, bool $detailed = false): array
    {
        $data = [
            'id' => $p->id,
            'code' => $p->product_code,
            'barcode' => $p->barcode,
            'name' => $p->product_name,
            'part_number' => $p->part_number,
            'category' => $p->category?->name,
            'brand' => $p->brand?->brand_name,
            'unit' => $p->unit?->short_name ?: $p->unit?->unit_name,
            'rack_location' => $p->rack_location,
            'selling_price' => $this->money($p->selling_price),
            'purchase_price' => $this->money($p->purchase_price),
            'mrp' => $this->money($p->mrp),
            'gst_percent' => (float) $p->gst_percent,
            'current_stock' => round((float) $p->current_stock, 3),
            'minimum_stock' => round((float) $p->minimum_stock, 3),
            'stock_status' => self::stockStatus($p),
            'is_active' => (bool) $p->status,
        ];

        if ($detailed) {
            $data += [
                'category_id' => $p->category_id,
                'brand_id' => $p->brand_id,
                'unit_id' => $p->unit_id,
                'supplier_id' => $p->supplier_id,
                'supplier' => $p->relationLoaded('supplier') ? $p->supplier?->supplier_name : null,
                'manufacturer' => $p->manufacturer,
                'hsn_code' => $p->hsn_code,
                'wholesale_price' => $this->money($p->wholesale_price),
                'mechanic_price' => $this->money($p->mechanic_price),
                'maximum_stock' => $p->maximum_stock !== null ? round((float) $p->maximum_stock, 3) : null,
                'description' => $p->description,
                'image_url' => $p->image ? Storage::disk('public')->url($p->image) : null,
            ];
        }

        return $data;
    }
}
