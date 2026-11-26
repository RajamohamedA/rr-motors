<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Account;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Godown;
use App\Models\Unit;
use App\Services\Expenses\ExpenseService;
use App\Services\Payments\CustomerPaymentService;
use App\Services\WalkInCustomerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Dropdown data for the selected branch, fetched once and cached by the app.
 */
class LookupController extends ApiController
{
    /** Sale payment modes accepted by SaleService::rules(). */
    public const SALE_PAYMENT_MODES = [
        'cash' => 'Cash',
        'upi' => 'UPI',
        'gpay' => 'GPay',
        'phonepe' => 'PhonePe',
        'card' => 'Card',
        'bank_transfer' => 'Bank Transfer',
        'cheque' => 'Cheque',
    ];

    /** GET /lookups */
    public function index(Request $request, ExpenseService $expenses, WalkInCustomerService $walkIn): JsonResponse
    {
        [$companyId, $storeId] = $this->context($request);

        return $this->ok([
            'categories' => Category::query()->forContext($companyId, $storeId)
                ->where('status', true)->orderBy('name')
                ->get(['id', 'name', 'code']),
            'brands' => Brand::query()->forContext($companyId, $storeId)
                ->where('status', true)->orderBy('brand_name')
                ->get(['id', 'brand_name as name', 'brand_code as code']),
            'units' => Unit::query()->forContext($companyId, $storeId)
                ->where('status', true)->orderBy('unit_name')
                ->get(['id', 'unit_name as name', 'short_name']),
            'godowns' => Godown::query()->forContext($companyId, $storeId)
                ->where('status', true)->orderBy('godown_name')
                ->get(['id', 'godown_name as name', 'godown_code as code']),
            'accounts' => Account::query()->forContext($companyId, $storeId)
                ->active()->orderBy('account_name')->get()
                ->map(fn(Account $a) => [
                    'id' => $a->id,
                    'code' => $a->account_code,
                    'name' => $a->account_name,
                    'type' => $a->account_type,
                    'payment_mode' => $a->payment_mode,
                ])->values(),
            'sale_payment_modes' => self::SALE_PAYMENT_MODES,
            'receipt_payment_modes' => CustomerPaymentService::paymentModes(),
            'expense_payment_modes' => ExpenseService::paymentModes(),
            'expense_categories' => $expenses->categories($companyId, $storeId),
            'walk_in_customer_id' => $walkIn->getForStore($companyId, $storeId)?->id,
        ]);
    }
}
