<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Product;
use App\Models\PurchaseItem;
use App\Models\StockAdjustment;
use App\Services\Api\BranchMetrics;
use App\Services\Inventory\StockAdjustmentService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StockController extends ApiController
{
    /** GET /stock/summary */
    public function summary(Request $request, BranchMetrics $metrics): JsonResponse
    {
        [$companyId, $storeId] = $this->context($request);

        return $this->ok($metrics->stock($companyId, $storeId));
    }

    /**
     * GET /stock/restock — active products at or below minimum stock,
     * with a suggested order quantity and the last supplier/price.
     */
    public function restock(Request $request): JsonResponse
    {
        [$companyId, $storeId] = $this->context($request);

        $page = Product::query()
            ->forContext($companyId, $storeId)
            ->active()
            ->whereColumn('current_stock', '<=', 'minimum_stock')
            ->with(['unit:id,unit_name,short_name', 'supplier:id,supplier_name'])
            ->orderByRaw('CASE WHEN current_stock <= 0 THEN 0 ELSE 1 END')
            ->orderBy('current_stock')
            ->orderBy('product_name')
            ->paginate($this->perPage($request, 50));

        $productIds = collect($page->items())->pluck('id');

        // Latest purchase line per product in this branch.
        $lastPurchases = PurchaseItem::query()
            ->whereIn('product_id', $productIds)
            ->whereHas('purchase', fn(Builder $q) => $q
                ->where('company_id', $companyId)
                ->where('store_id', $storeId))
            ->with('purchase:id,supplier_id,purchase_date', 'purchase.supplier:id,supplier_name')
            ->orderByDesc('id')
            ->get()
            ->unique('product_id')
            ->keyBy('product_id');

        return $this->paginated($page, function (Product $p) use ($lastPurchases) {
            $current = (float) $p->current_stock;
            $min = (float) $p->minimum_stock;
            $target = $p->maximum_stock !== null && (float) $p->maximum_stock > $min
                ? (float) $p->maximum_stock
                : max($min * 2, 1);
            $last = $lastPurchases->get($p->id);

            return [
                'id' => $p->id,
                'code' => $p->product_code,
                'name' => $p->product_name,
                'unit' => $p->unit?->short_name ?: $p->unit?->unit_name,
                'current_stock' => round($current, 3),
                'minimum_stock' => round($min, 3),
                'stock_status' => ProductController::stockStatus($p),
                'suggested_order_qty' => round(max($target - $current, 0), 3),
                'purchase_price' => $this->money($p->purchase_price),
                'last_supplier_id' => $last?->purchase?->supplier_id ?? $p->supplier_id,
                'last_supplier' => $last?->purchase?->supplier?->supplier_name ?? $p->supplier?->supplier_name,
                'last_purchase_price' => $last ? $this->money($last->purchase_price) : null,
                'last_purchase_date' => $this->date($last?->purchase?->purchase_date),
            ];
        });
    }

    /**
     * POST /stock-adjustments
     * { adjustment_date, type: increase|decrease, remarks?, items:[{product_id, godown_id?, qty, unit_cost}] }
     */
    public function adjust(Request $request, StockAdjustmentService $adjustments): JsonResponse
    {
        [$companyId, $storeId] = $this->context($request);

        $validated = $request->validate(StockAdjustmentService::rules());

        $adjustment = $adjustments->create(
            $validated,
            $companyId,
            $storeId,
            $request->user()->id
        );

        $adjustment->load('items.product:id,product_name,current_stock');

        return $this->created([
            'id' => $adjustment->id,
            'adjustment_no' => $adjustment->adjustment_no,
            'date' => $this->date($adjustment->adjustment_date),
            'type' => $adjustment->type,
            'items' => $adjustment->items->map(fn($i) => [
                'product_id' => $i->product_id,
                'product' => $i->product?->product_name,
                'quantity' => round((float) $i->qty, 3),
                'stock_before' => round((float) $i->stock_before, 3),
                'stock_after' => round((float) $i->stock_after, 3),
            ])->values(),
        ], 'Stock updated.');
    }

    /** GET /stock-adjustments */
    public function adjustments(Request $request): JsonResponse
    {
        [$companyId, $storeId] = $this->context($request);

        $page = StockAdjustment::query()
            ->where('company_id', $companyId)
            ->where('store_id', $storeId)
            ->withCount('items')
            ->latest('id')
            ->paginate($this->perPage($request));

        return $this->paginated($page, fn(StockAdjustment $a) => [
            'id' => $a->id,
            'adjustment_no' => $a->adjustment_no,
            'date' => $this->date($a->adjustment_date),
            'type' => $a->type,
            'status' => $a->status,
            'items' => $a->items_count,
            'remarks' => $a->remarks,
        ]);
    }
}
