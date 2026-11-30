<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Product;
use App\Models\Sales;
use App\Services\Api\BranchMetrics;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Owner home screen for the selected branch.
 */
class DashboardController extends ApiController
{
    public function __construct(
        private readonly BranchMetrics $metrics
    ) {}

    /** GET /dashboard?date=YYYY-MM-DD (default today) */
    public function index(Request $request): JsonResponse
    {
        $request->validate(['date' => ['nullable', 'date']]);
        [$companyId, $storeId] = $this->context($request);

        $date = $request->query('date') ?: BranchMetrics::today();

        $restock = Product::query()
            ->forContext($companyId, $storeId)
            ->active()
            ->whereColumn('current_stock', '<=', 'minimum_stock')
            ->orderBy('current_stock')
            ->limit(5)
            ->get(['id', 'product_name', 'product_code', 'current_stock', 'minimum_stock']);

        $recent = Sales::query()
            ->forContext($companyId, $storeId)
            ->with('customer:id,customer_name')
            ->latest('id')
            ->limit(5)
            ->get();

        return $this->ok([
            'date' => $date,
            'branch' => [
                'id' => $storeId,
                'name' => $this->branch($request)->store_name,
            ],
            'sales' => $this->metrics->sales($companyId, $storeId, $date, $date),
            'expenses' => $this->metrics->expenses($companyId, $storeId, $date, $date),
            'receivable' => $this->metrics->receivable($companyId, $storeId),
            'payable' => $this->metrics->payable($companyId, $storeId),
            'stock' => $this->metrics->stock($companyId, $storeId),
            'last_7_days' => $this->metrics->dailySales($companyId, $storeId, 7, $date),
            'restock_preview' => $restock->map(fn(Product $p) => [
                'id' => $p->id,
                'name' => $p->product_name,
                'code' => $p->product_code,
                'current_stock' => round((float) $p->current_stock, 3),
                'minimum_stock' => round((float) $p->minimum_stock, 3),
            ]),
            'recent_invoices' => $recent->map(fn(Sales $s) => [
                'id' => $s->id,
                'invoice_no' => $s->invoice_no,
                'invoice_date' => $this->date($s->invoice_date),
                'customer' => $s->customer?->customer_name,
                'grand_total' => $this->money($s->grand_total),
                'balance_amount' => $this->money($s->balance_amount),
                'payment_status' => $s->payment_status,
                'status' => $s->status,
            ]),
        ]);
    }
}
