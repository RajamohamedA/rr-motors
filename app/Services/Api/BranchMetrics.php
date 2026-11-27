<?php

namespace App\Services\Api;

use App\Models\CustomerLedgerEntry;
use App\Models\CustomerPayment;
use App\Models\Expense;
use App\Models\Product;
use App\Models\Sales;
use App\Models\SupplierLedgerEntry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Read-only business figures for one branch, used by the mobile
 * dashboard, branch overview and sales reports.
 */
class BranchMetrics
{
    public const TIMEZONE = 'Asia/Kolkata';

    public static function today(): string
    {
        return Carbon::now(self::TIMEZONE)->toDateString();
    }

    /**
     * Sales totals between two dates (inclusive), cancelled bills excluded.
     */
    public function sales(int $companyId, int $storeId, string $from, string $to): array
    {
        $base = Sales::query()
            ->forContext($companyId, $storeId)
            ->where('status', '!=', 'Cancelled')
            ->whereDate('invoice_date', '>=', $from)
            ->whereDate('invoice_date', '<=', $to);

        $totals = (clone $base)
            ->selectRaw('COUNT(*) AS bills')
            ->selectRaw('COALESCE(SUM(grand_total), 0) AS total')
            ->selectRaw('COALESCE(SUM(gst_total), 0) AS gst')
            ->first();

        // Money taken on the bill itself. sales.paid_amount also grows when a
        // later due receipt is allocated to the bill, so it would double count
        // with dues_collected; sale_payments holds only the at-sale payments.
        $paidAtSale = (float) DB::table('sale_payments')
            ->join('sales', 'sales.id', '=', 'sale_payments.sale_id')
            ->where('sales.company_id', $companyId)
            ->where('sales.store_id', $storeId)
            ->where('sales.status', '!=', 'Cancelled')
            ->where('sale_payments.status', 'Completed')
            ->whereDate('sales.invoice_date', '>=', $from)
            ->whereDate('sales.invoice_date', '<=', $to)
            ->sum('sale_payments.amount');
        $total = (float) ($totals->total ?? 0);

        $profit = DB::table('sale_items')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->where('sales.company_id', $companyId)
            ->where('sales.store_id', $storeId)
            ->where('sales.status', '!=', 'Cancelled')
            ->whereDate('sales.invoice_date', '>=', $from)
            ->whereDate('sales.invoice_date', '<=', $to)
            ->sum('sale_items.gross_profit');

        $collected = CustomerPayment::query()
            ->forContext($companyId, $storeId)
            ->completed()
            ->whereDate('payment_date', '>=', $from)
            ->whereDate('payment_date', '<=', $to)
            ->sum('amount');

        return [
            'from' => $from,
            'to' => $to,
            'bills' => (int) ($totals->bills ?? 0),
            'total' => round($total, 2),
            'paid_at_sale' => round($paidAtSale, 2),
            'credit_given' => round(max(0, $total - $paidAtSale), 2),
            'gst' => round((float) ($totals->gst ?? 0), 2),
            'gross_profit' => round((float) $profit, 2),
            'dues_collected' => round((float) $collected, 2),
        ];
    }

    /** Daily sales totals for the last [days] days, oldest first. */
    public function dailySales(int $companyId, int $storeId, int $days, ?string $endDate = null): array
    {
        $end = Carbon::parse($endDate ?? self::today(), self::TIMEZONE);
        $start = $end->copy()->subDays($days - 1);

        $rows = Sales::query()
            ->forContext($companyId, $storeId)
            ->where('status', '!=', 'Cancelled')
            ->whereDate('invoice_date', '>=', $start->toDateString())
            ->whereDate('invoice_date', '<=', $end->toDateString())
            ->get(['invoice_date', 'grand_total'])
            ->groupBy(fn(Sales $s) => Carbon::parse($s->invoice_date)->toDateString())
            ->map(fn($group) => round((float) $group->sum('grand_total'), 2));

        $series = [];
        for ($d = $start->copy(); $d->lte($end); $d->addDay()) {
            $key = $d->toDateString();
            $series[] = ['date' => $key, 'total' => $rows[$key] ?? 0.0];
        }

        return $series;
    }

    /** Best sellers by amount between two dates. */
    public function topProducts(int $companyId, int $storeId, string $from, string $to, int $limit = 5): array
    {
        return DB::table('sale_items')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->join('products', 'products.id', '=', 'sale_items.product_id')
            ->where('sales.company_id', $companyId)
            ->where('sales.store_id', $storeId)
            ->where('sales.status', '!=', 'Cancelled')
            ->whereDate('sales.invoice_date', '>=', $from)
            ->whereDate('sales.invoice_date', '<=', $to)
            ->groupBy('products.id', 'products.product_name', 'products.product_code')
            ->orderByDesc(DB::raw('SUM(sale_items.line_total)'))
            ->limit($limit)
            ->get([
                'products.id',
                'products.product_name',
                'products.product_code',
                DB::raw('SUM(sale_items.quantity) AS quantity'),
                DB::raw('SUM(sale_items.line_total) AS amount'),
            ])
            ->map(fn($r) => [
                'product_id' => (int) $r->id,
                'name' => $r->product_name,
                'code' => $r->product_code,
                'quantity' => round((float) $r->quantity, 3),
                'amount' => round((float) $r->amount, 2),
            ])
            ->all();
    }

    /** What customers owe this branch (positive) — sum of ledger balances. */
    public function receivable(int $companyId, int $storeId): float
    {
        $balances = CustomerLedgerEntry::query()
            ->forContext($companyId, $storeId)
            ->selectRaw('customer_id, SUM(debit - credit) AS balance')
            ->groupBy('customer_id')
            ->pluck('balance');

        return round((float) $balances->filter(fn($b) => $b > 0)->sum(), 2);
    }

    /** What this branch owes suppliers (purchases are credits). */
    public function payable(int $companyId, int $storeId): float
    {
        $balances = SupplierLedgerEntry::query()
            ->forContext($companyId, $storeId)
            ->selectRaw('supplier_id, SUM(credit - debit) AS balance')
            ->groupBy('supplier_id')
            ->pluck('balance');

        return round((float) $balances->filter(fn($b) => $b > 0)->sum(), 2);
    }

    public function expenses(int $companyId, int $storeId, string $from, string $to): float
    {
        return round((float) Expense::query()
            ->forContext($companyId, $storeId)
            ->completed()
            ->whereDate('expense_date', '>=', $from)
            ->whereDate('expense_date', '<=', $to)
            ->sum('amount'), 2);
    }

    /** Stock counts + value at purchase price for active products. */
    public function stock(int $companyId, int $storeId): array
    {
        $row = Product::query()
            ->forContext($companyId, $storeId)
            ->active()
            ->selectRaw('COUNT(*) AS products')
            ->selectRaw('COALESCE(SUM(current_stock), 0) AS units')
            ->selectRaw('COALESCE(SUM(CASE WHEN current_stock > 0 THEN current_stock * purchase_price ELSE 0 END), 0) AS value')
            ->selectRaw('SUM(CASE WHEN current_stock <= 0 THEN 1 ELSE 0 END) AS out_of_stock')
            ->selectRaw('SUM(CASE WHEN current_stock > 0 AND current_stock <= COALESCE(minimum_stock, 0) THEN 1 ELSE 0 END) AS low_stock')
            ->first();

        return [
            'products' => (int) ($row->products ?? 0),
            'units' => round((float) ($row->units ?? 0), 3),
            'value' => round((float) ($row->value ?? 0), 2),
            'low_stock' => (int) ($row->low_stock ?? 0),
            'out_of_stock' => (int) ($row->out_of_stock ?? 0),
        ];
    }
}
