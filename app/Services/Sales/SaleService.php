<?php

namespace App\Services\Sales;

use App\Models\Account;
use App\Models\Customer;
use App\Models\Godown;
use App\Models\Mechanic;
use App\Models\MechanicCommission;
use App\Models\Product;
use App\Models\SaleItems;
use App\Models\SalePayment;
use App\Models\Sales;
use App\Models\StockLedger;
use App\Models\Store;
use App\Services\AccountTransactionService;
use App\Services\CustomerLedgerService;
use App\Services\MechanicLedgerService;
use App\Services\StockService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Sale invoice booking shared by the web Sales screen and the mobile API.
 *
 * Moved verbatim from SalesController so both channels post identical
 * stock, customer-ledger, account and mechanic-commission entries.
 */
class SaleService
{
    public function __construct(
        private readonly AccountTransactionService $accountTransactionService,
        private readonly StockService $stockService,
        private readonly CustomerLedgerService $customerLedgerService,
        private readonly MechanicLedgerService $mechanicLedgerService
    ) {}

    public static function rules(): array
    {
        return [
            'print_after_save' => ['nullable', 'boolean'],
            'price_includes_gst' => ['nullable', 'boolean'],
            'invoice_date' => ['required', 'date'],

            'billing_type' => [
                'nullable',
                Rule::in([
                    'gst',
                    'non_gst',
                ]),
            ],

            'customer_id' => [
                'required',
                'integer',
                'exists:customers,id',
            ],

            'sale_source' => [
                'required',
                Rule::in([
                    'customer',
                    'mechanic',
                ]),
            ],

            'mechanic_id' => [
                'nullable',
                'integer',
                'exists:mechanics,id',
            ],

            'commission_type' => [
                'nullable',
                Rule::in([
                    'percentage',
                    'fixed',
                ]),
            ],

            'commission_percent' => [
                'nullable',
                'numeric',
                'min:0',
                'max:100',
            ],

            'commission_fixed_amount' => [
                'nullable',
                'numeric',
                'min:0',
            ],

            /*
            |--------------------------------------------------------------------------
            | Final Invoice Discount Only
            |--------------------------------------------------------------------------
            |
            | There is no separate sale-level discount in the new Sales UI.
            | The legacy sales.discount column is kept in the database as 0.
            |
            */

            'final_discount' => [
                'nullable',
                'numeric',
                'min:0',
            ],

            'paid_amount' => [
                'nullable',
                'numeric',
                'min:0',
            ],

            'payments' => [
                'nullable',
                'array',
            ],

            'payments.*.account_id' => [
                'required',
                'integer',
                'exists:accounts,id',
            ],

            'payments.*.payment_mode' => [
                'required',
                Rule::in([
                    'cash',
                    'gpay',
                    'phonepe',
                    'upi',
                    'bank_transfer',
                    'card',
                    'cheque',
                ]),
            ],

            'payments.*.amount' => [
                'required',
                'numeric',
                'gt:0',
            ],

            'payments.*.reference_no' => [
                'nullable',
                'string',
                'max:150',
            ],

            'remarks' => [
                'nullable',
                'string',
                'max:2000',
            ],

            /*
            |--------------------------------------------------------------------------
            | Product Rows
            |--------------------------------------------------------------------------
            */

            'product_id' => [
                'required',
                'array',
                'min:1',
            ],

            'product_id.*' => [
                'required',
                'integer',
                'exists:products,id',
            ],

            'godown_id' => [
                'required',
                'array',
            ],

            'godown_id.*' => [
                'nullable',
                'integer',
                'exists:godowns,id',
            ],

            'qty' => [
                'required',
                'array',
                'min:1',
            ],

            'qty.*' => [
                'required',
                'numeric',
                'min:0.001',
            ],

            'free_quantity' => [
                'nullable',
                'array',
            ],

            'free_quantity.*' => [
                'nullable',
                'numeric',
                'min:0',
            ],

            'sale_price' => [
                'required',
                'array',
                'min:1',
            ],

            'sale_price.*' => [
                'required',
                'numeric',
                'min:0',
            ],

            /*
            |--------------------------------------------------------------------------
            | Per-Item Discount
            |--------------------------------------------------------------------------
            |
            | percentage -> discount_value is a %
            | fixed      -> discount_value is a ₹ amount
            |
            */

            'discount_type' => [
                'nullable',
                'array',
            ],

            'discount_type.*' => [
                'nullable',
                Rule::in([
                    'percentage',
                    'fixed',
                ]),
            ],

            'discount_value' => [
                'nullable',
                'array',
            ],

            'discount_value.*' => [
                'nullable',
                'numeric',
                'min:0',
            ],

            /*
            |--------------------------------------------------------------------------
            | Legacy Item Discount Compatibility
            |--------------------------------------------------------------------------
            |
            | Allows the existing Edit page to keep working until it is upgraded
            | to discount_type + discount_value.
            |
            */

            'item_discount' => [
                'nullable',
                'array',
            ],

            'item_discount.*' => [
                'nullable',
                'numeric',
                'min:0',
            ],

            /*
            |--------------------------------------------------------------------------
            | GST
            |--------------------------------------------------------------------------
            |
            | GST is still calculated and stored for both gst and non_gst bills.
            | billing_type controls only customer-facing presentation.
            |
            */

            'gst' => [
                'nullable',
                'array',
            ],

            'gst.*' => [
                'nullable',
                'numeric',
                'min:0',
                'max:100',
            ],
        ];
    }

    /**
     * Create a completed sale invoice inside one DB transaction.
     *
     * @param array $validated Data validated against self::rules().
     */
    public function create(
        array $validated,
        int $companyId,
        int $storeId,
        int $userId
    ): Sales {
        $stockService = $this->stockService;
        $customerLedgerService = $this->customerLedgerService;
        $mechanicLedgerService = $this->mechanicLedgerService;

        return DB::transaction(function () use (
            $validated,
            $companyId,
            $storeId,
            $stockService,
            $customerLedgerService,
            $mechanicLedgerService,
            $userId
        ) {
            $customer = $this->validateCustomer(
                (int) $validated['customer_id'],
                $companyId,
                $storeId
            );

            $customerLedgerService->ensureOpeningBalance(
                $customer,
                $companyId,
                $storeId,
                $userId
            );

            $lines = $this->buildSaleLines(
                $validated,
                $companyId,
                $storeId
            );

            if (count($lines) === 0) {
                throw ValidationException::withMessages([
                    'items' => 'Add at least one product to the sale.',
                ]);
            }

            /*
            |--------------------------------------------------------------------------
            | Totals
            |--------------------------------------------------------------------------
            |
            | sub_total is the taxable value after per-item discounts.
            | The legacy sales.discount column is no longer used and is saved as 0.
            |
            */

            $subTotal =
                round(
                    collect($lines)->sum(
                        'taxable_amount'
                    ),
                    2
                );


            $itemDiscountTotal =
                round(
                    collect($lines)->sum(
                        'discount'
                    ),
                    2
                );


            $gstTotal =
                round(
                    collect($lines)->sum(
                        'gst_amount'
                    ),
                    2
                );


            /*
            |--------------------------------------------------------------------------
            | Mechanic Commission Base
            |--------------------------------------------------------------------------
            |
            | Commission is calculated on taxable value after item discounts,
            | excluding GST and excluding final invoice discount.
            |
            */

            $commissionBase =
                max(
                    0,
                    $subTotal
                );


            $commission =
                $this->calculateCommission(
                    $validated,
                    $companyId,
                    $storeId,
                    $commissionBase
                );


            /*
            |--------------------------------------------------------------------------
            | Gross Total Before Final Discount
            |--------------------------------------------------------------------------
            */

            $grossTotal =
                max(
                    0,
                    round(
                        $subTotal
                            +
                            $gstTotal,
                        2
                    )
                );


            /*
            |--------------------------------------------------------------------------
            | Final Discount
            |--------------------------------------------------------------------------
            |
            | This is the final negotiated discount applied after GST.
            |
            */

            $finalDiscount = round(
                (float) ($validated['final_discount'] ?? 0),
                2
            );

            if ($finalDiscount > $grossTotal) {
                throw ValidationException::withMessages([
                    'final_discount' =>
                    'Final discount cannot exceed the invoice amount.',
                ]);
            }


            /*
            |--------------------------------------------------------------------------
            | Round Off
            |--------------------------------------------------------------------------
            |
            | Example:
            | 499.52 -> 500.00 => +0.48
            | 499.49 -> 499.00 => -0.49
            |
            */

            $beforeRoundOff = max(
                0,
                round(
                    $grossTotal - $finalDiscount,
                    2
                )
            );

            $grandTotal = round(
                $beforeRoundOff,
                0
            );

            $roundOff = round(
                $grandTotal - $beforeRoundOff,
                2
            );


            /*
            |--------------------------------------------------------------------------
            | Payment
            |--------------------------------------------------------------------------
            */

            $paymentLines = $this->buildPaymentLines(
                $validated,
                $companyId,
                $storeId
            );

            $directPaidAmount = $this->paymentTotal(
                $paymentLines,
                (float) ($validated['paid_amount'] ?? 0)
            );

            if ($directPaidAmount > $grandTotal) {
                throw ValidationException::withMessages([
                    'paid_amount' =>
                    'Paid amount cannot exceed the net invoice amount.',
                ]);
            }

            $availableAdvance = max(
                0,
                -$customerLedgerService->currentBalance(
                    $companyId,
                    $storeId,
                    $customer->id
                )
            );

            $advanceUsed = round(
                min(
                    $availableAdvance,
                    max(0, $grandTotal - $directPaidAmount)
                ),
                2
            );

            $paidAmount = round(
                $directPaidAmount + $advanceUsed,
                2
            );

            $balanceAmount = round(
                $grandTotal - $paidAmount,
                2
            );

            $paymentStatus = $this->paymentStatus(
                $paidAmount,
                $balanceAmount
            );

            $sale = Sales::create([
                'company_id' => $companyId,
                'store_id' => $storeId,
                'customer_id' => $customer->id,

                'sale_source' => $commission['sale_source'],
                'mechanic_id' => $commission['mechanic_id'],
                'commission_type' => $commission['commission_type'],
                'commission_percent' => $commission['commission_percent'],
                'commission_amount' => $commission['commission_amount'],
                'commission_status' => 'Pending',

                'invoice_no' => $this->generateInvoiceNo($storeId),
                'invoice_date' => $validated['invoice_date'],
                'billing_type' => $validated['billing_type'] ?? 'gst',

                'sub_total' => $subTotal,

                /*
                |--------------------------------------------------------------------------
                | Legacy Header Discount
                |--------------------------------------------------------------------------
                |
                | New Sales UI has no sale-level discount.
                |
                */

                'discount' => 0,

                'gst_total' => $gstTotal,
                'final_discount' => $finalDiscount,
                'round_off' => $roundOff,
                'grand_total' => $grandTotal,
                'advance_used' => $advanceUsed,
                'paid_amount' => $paidAmount,
                'balance_amount' => $balanceAmount,
                'payment_status' => $paymentStatus,

                'remarks' => $validated['remarks'] ?? null,
                'status' => 'Completed',
            ]);

            foreach ($lines as $line) {
                $stockSnapshot = $stockService->decreaseStock(
                    $line['product'],
                    $line['stock_quantity'],
                    'SALE',
                    $companyId,
                    $storeId,
                    $line['godown_id'],
                    $sale->id,
                    $sale->invoice_no,
                    0,
                    'Sales Invoice'
                );

                $costTotal = round(
                    (float) $stockSnapshot['cost_total'],
                    2
                );

                SaleItems::create([
                    'sale_id' => $sale->id,
                    'product_id' => $line['product']->id,
                    'godown_id' => $line['godown_id'],
                    'quantity' => $line['quantity'],
                    'free_quantity' => $line['free_quantity'],
                    'sale_price' => $line['sale_price'],
                    'unit_cost' => $stockSnapshot['unit_cost'],
                    'cost_total' => $costTotal,
                    'cost_source' => $stockSnapshot['cost_source'],
                    'discount_type' => $line['discount_type'],
                    'discount_value' => $line['discount_value'],
                    'discount' => $line['discount'],
                    'gst_percent' => $line['gst_percent'],
                    'gst_amount' => $line['gst_amount'],
                    'line_total' => $line['line_total'],
                    'net_sale_amount' => $line['taxable_amount'],
                    'gross_profit' => round(
                        $line['taxable_amount'] - $costTotal,
                        2
                    ),
                ]);
            }

            $this->recordSalePayments(
                $sale,
                $paymentLines,
                $directPaidAmount,
                $companyId,
                $storeId,
                $userId
            );

            $customerLedgerService->postSale(
                $sale,
                $userId
            );

            $customerLedgerService->syncSaleCollection(
                $sale,
                $directPaidAmount,
                $userId
            );

            if (
                $commission['sale_source'] === 'mechanic'
                && $commission['mechanic_id']
                && $commission['commission_amount'] > 0
            ) {
                $mechanicCommission = MechanicCommission::create([
                    'company_id' => $companyId,
                    'store_id' => $storeId,
                    'mechanic_id' => $commission['mechanic_id'],
                    'sale_id' => $sale->id,
                    'commission_type' => $commission['commission_type'],
                    'commission_percent' => $commission['commission_type'] === 'percentage'
                        ? $commission['commission_percent']
                        : null,
                    'commission_base' => $commissionBase,
                    'commission_amount' => $commission['commission_amount'],
                    'paid_amount' => 0,
                    'balance_amount' => $commission['commission_amount'],
                    'status' => 'Pending',
                    'remarks' => 'Commission generated from sale ' . $sale->invoice_no,
                ]);

                $mechanicLedgerService->recordCommission(
                    $mechanicCommission->load('sale'),
                    $userId
                );
            }

            return $sale;
        });
    }

    public function buildSaleLines(
        array $validated,
        int $companyId,
        int $storeId
    ): array {
        $lines = [];

        foreach ($validated['product_id'] as $index => $productId) {

            $quantity =
                round(
                    (float) (
                        $validated['qty'][$index]
                        ?? 0
                    ),
                    3
                );

            $freeQuantity =
                round(
                    (float) (
                        $validated['free_quantity'][$index]
                        ?? 0
                    ),
                    3
                );

            $salePrice =
                round(
                    (float) (
                        $validated['sale_price'][$index]
                        ?? 0
                    ),
                    2
                );

            $discountType =
                $validated['discount_type'][$index]
                ?? 'fixed';

            $discountValue =
                round(
                    (float) (
                        $validated['discount_value'][$index]
                        ??
                        $validated['item_discount'][$index]
                        ??
                        0
                    ),
                    2
                );

            $gstPercent =
                round(
                    (float) (
                        $validated['gst'][$index]
                        ?? 0
                    ),
                    2
                );

            $godownId =
                $validated['godown_id'][$index]
                ?? null;

            $godownId =
                filled($godownId)
                ? (int) $godownId
                : null;


            /*
            |--------------------------------------------------------------------------
            | Product Branch Isolation
            |--------------------------------------------------------------------------
            */

            $product =
                Product::query()
                ->where(
                    'company_id',
                    $companyId
                )
                ->where(
                    'store_id',
                    $storeId
                )
                ->where(
                    'status',
                    true
                )
                ->find(
                    $productId
                );


            if (!$product) {
                throw ValidationException::withMessages([
                    "product_id.{$index}" =>
                    'Selected product is not available in the active branch.',
                ]);
            }


            /*
            |--------------------------------------------------------------------------
            | Godown Branch Isolation
            |--------------------------------------------------------------------------
            */

            if ($godownId !== null) {

                $validGodown =
                    Godown::query()
                    ->where(
                        'company_id',
                        $companyId
                    )
                    ->where(
                        'store_id',
                        $storeId
                    )
                    ->where(
                        'status',
                        true
                    )
                    ->whereKey(
                        $godownId
                    )
                    ->exists();


                if (!$validGodown) {
                    throw ValidationException::withMessages([
                        "godown_id.{$index}" =>
                        'Selected godown is not available in the active branch.',
                    ]);
                }
            }


            /*
            |--------------------------------------------------------------------------
            | Gross Amount
            |--------------------------------------------------------------------------
            */

            $grossAmount =
                round(
                    $quantity
                        *
                        $salePrice,
                    2
                );


            /*
            |--------------------------------------------------------------------------
            | Discount Amount
            |--------------------------------------------------------------------------
            */

            if ($discountType === 'percentage') {

                if ($discountValue > 100) {
                    throw ValidationException::withMessages([
                        "discount_value.{$index}" =>
                        'Percentage discount cannot exceed 100%.',
                    ]);
                }


                $discountAmount =
                    round(
                        $grossAmount
                            *
                            $discountValue
                            /
                            100,
                        2
                    );
            } else {

                $discountAmount =
                    round(
                        $discountValue,
                        2
                    );
            }


            if ($discountAmount > $grossAmount) {
                throw ValidationException::withMessages([
                    "discount_value.{$index}" =>
                    'Item discount cannot exceed the item amount.',
                ]);
            }


            /*
            |--------------------------------------------------------------------------
            | Taxable + GST
            |--------------------------------------------------------------------------
            */

            $inclusivePricing = (bool) ($validated['price_includes_gst'] ?? false);
            $isGstBill = ($validated['billing_type'] ?? 'gst') === 'gst';
            if (! $isGstBill) {
                $gstPercent = 0.0;
            }

            if ($inclusivePricing) {
                $gstPercent = $isGstBill ? ($gstPercent > 0 ? $gstPercent : 18.0) : 0.0;
                $divisor = 1 + $gstPercent / 100;
                $lineTotal = round($grossAmount - $discountAmount, 2);
                $taxableAmount = round($lineTotal / $divisor, 2);
                $gstAmount = round($lineTotal - $taxableAmount, 2);

                // Existing item/print/edit fields use tax-exclusive rates.
                // Normalize inclusive input before storing those fields.
                $salePrice = round($salePrice / $divisor, 2);
                $grossAmount = round($grossAmount / $divisor, 2);
                $discountAmount = round($grossAmount - $taxableAmount, 2);
                if ($discountType === 'fixed') {
                    $discountValue = $discountAmount;
                }
            } else {
                // Legacy forms submit tax-exclusive rates.
                $taxableAmount = round($grossAmount - $discountAmount, 2);
                $gstAmount = round($taxableAmount * $gstPercent / 100, 2);
                $lineTotal = round($taxableAmount + $gstAmount, 2);
            }

            $lines[] = [
                'product' =>
                $product,

                'godown_id' =>
                $godownId,

                'quantity' =>
                $quantity,

                'free_quantity' =>
                $freeQuantity,

                'stock_quantity' =>
                round(
                    $quantity
                        +
                        $freeQuantity,
                    3
                ),

                'sale_price' =>
                $salePrice,

                'discount_type' =>
                $discountType,

                'discount_value' =>
                $discountValue,

                'discount' =>
                $discountAmount,

                'gross_amount' =>
                $grossAmount,

                'taxable_amount' =>
                $taxableAmount,

                'gst_percent' =>
                $gstPercent,

                'gst_amount' =>
                $gstAmount,

                'line_total' =>
                $lineTotal,
            ];
        }

        return $lines;
    }

    public function calculateCommission(
        array $validated,
        int $companyId,
        int $storeId,
        float $commissionBase
    ): array {
        if (($validated['sale_source'] ?? 'customer') !== 'mechanic') {
            return [
                'sale_source' => 'customer',
                'mechanic_id' => null,
                'commission_type' => null,
                'commission_percent' => null,
                'commission_amount' => 0,
            ];
        }

        $mechanicId = (int) ($validated['mechanic_id'] ?? 0);

        if ($mechanicId <= 0) {
            throw ValidationException::withMessages([
                'mechanic_id' => 'Please select a mechanic.',
            ]);
        }

        $mechanic = Mechanic::query()
            ->where('company_id', $companyId)
            ->where('status', true)
            ->whereHas('stores', fn(Builder $q) =>
            $q->where('stores.id', $storeId))
            ->find($mechanicId);

        if (!$mechanic) {
            throw ValidationException::withMessages([
                'mechanic_id' =>
                'Selected mechanic is not available for this branch.',
            ]);
        }

        $type = $validated['commission_type'] ?? null;

        if (!in_array($type, ['percentage', 'fixed'], true)) {
            throw ValidationException::withMessages([
                'commission_type' => 'Please select a commission type.',
            ]);
        }

        if ($type === 'percentage') {
            $percent = (float) ($validated['commission_percent'] ?? 0);

            if ($percent <= 0 || $percent > 100) {
                throw ValidationException::withMessages([
                    'commission_percent' =>
                    'Enter a valid commission percentage.',
                ]);
            }

            return [
                'sale_source' => 'mechanic',
                'mechanic_id' => $mechanic->id,
                'commission_type' => 'percentage',
                'commission_percent' => $percent,
                'commission_amount' => round(
                    $commissionBase * $percent / 100,
                    2
                ),
            ];
        }

        $fixed = round(
            (float) ($validated['commission_fixed_amount'] ?? 0),
            2
        );

        if ($fixed <= 0) {
            throw ValidationException::withMessages([
                'commission_fixed_amount' =>
                'Enter a valid fixed commission amount.',
            ]);
        }

        if ($fixed > $commissionBase) {
            throw ValidationException::withMessages([
                'commission_fixed_amount' =>
                'Commission cannot exceed taxable sale value.',
            ]);
        }

        return [
            'sale_source' => 'mechanic',
            'mechanic_id' => $mechanic->id,
            'commission_type' => 'fixed',
            'commission_percent' => null,
            'commission_amount' => $fixed,
        ];
    }

    public function validateCustomer(
        int $customerId,
        int $companyId,
        int $storeId
    ): Customer {
        $customer = Customer::query()
            ->where('company_id', $companyId)
            ->where('status', true)
            ->whereKey($customerId)
            ->whereHas('stores', fn(Builder $q) =>
            $q->where('stores.id', $storeId))
            ->first();

        if (!$customer) {
            throw ValidationException::withMessages([
                'customer_id' =>
                'Selected customer is not available for this branch.',
            ]);
        }

        return $customer;
    }

    /*
    |--------------------------------------------------------------------------
    | Sale Payment Lines
    |--------------------------------------------------------------------------
    */

    public function buildPaymentLines(
        array $validated,
        int $companyId,
        int $storeId
    ): array {
        $payments = $validated['payments'] ?? [];

        if (!is_array($payments) || count($payments) === 0) {
            return [];
        }

        $lines = [];

        foreach ($payments as $index => $payment) {
            $account = Account::query()
                ->where('company_id', $companyId)
                ->where('store_id', $storeId)
                ->where('status', true)
                ->find($payment['account_id']);

            if (!$account) {
                throw ValidationException::withMessages([
                    "payments.{$index}.account_id" =>
                    'The selected payment account is invalid for the active branch.',
                ]);
            }

            $lines[] = [
                'account_id' => $account->id,
                'payment_mode' => $payment['payment_mode'],
                'amount' => round((float) $payment['amount'], 2),
                'reference_no' => filled($payment['reference_no'] ?? null)
                    ? trim((string) $payment['reference_no'])
                    : null,
            ];
        }

        return $lines;
    }

    public function paymentTotal(
        array $paymentLines,
        float $legacyPaidAmount
    ): float {
        if (count($paymentLines) === 0) {
            return round(max(0, $legacyPaidAmount), 2);
        }

        return round(
            collect($paymentLines)->sum('amount'),
            2
        );
    }

    public function recordSalePayments(
        Sales $sale,
        array $paymentLines,
        float $paidAmount,
        int $companyId,
        int $storeId,
        int $userId
    ): void {
        if ($paidAmount <= 0) {
            return;
        }

        if (count($paymentLines) === 0) {
            SalePayment::create([
                'company_id' => $companyId,
                'store_id' => $storeId,
                'sale_id' => $sale->id,
                'account_id' => null,
                'payment_date' => $sale->invoice_date,
                'payment_mode' => 'legacy',
                'amount' => $paidAmount,
                'status' => SalePayment::STATUS_COMPLETED,
                'remarks' =>
                'Payment captured by the legacy paid amount field; payment account was not supplied.',
                'created_by' => $userId,
            ]);

            return;
        }

        foreach ($paymentLines as $line) {
            $payment = SalePayment::create([
                'company_id' => $companyId,
                'store_id' => $storeId,
                'sale_id' => $sale->id,
                'account_id' => $line['account_id'],
                'payment_date' => $sale->invoice_date,
                'payment_mode' => $line['payment_mode'],
                'amount' => $line['amount'],
                'reference_no' => $line['reference_no'],
                'status' => SalePayment::STATUS_COMPLETED,
                'remarks' => 'Payment received with sales invoice.',
                'created_by' => $userId,
            ]);

            $this->accountTransactionService->postSalePayment(
                $payment,
                $userId
            );
        }
    }

    public function reverseSalePayments(
        Sales $sale,
        int $companyId,
        int $storeId,
        int $userId,
        string $reason
    ): void {
        $payments = SalePayment::query()
            ->where('company_id', $companyId)
            ->where('store_id', $storeId)
            ->where('sale_id', $sale->id)
            ->where('status', SalePayment::STATUS_COMPLETED)
            ->lockForUpdate()
            ->get();

        foreach ($payments as $payment) {
            if ($payment->account_id !== null) {
                $reversals = $this->accountTransactionService
                    ->reverseReference(
                        companyId: $companyId,
                        storeId: $storeId,
                        referenceType: $payment->getMorphClass(),
                        referenceId: (int) $payment->id,
                        remarks: $reason,
                        createdBy: $userId,
                        transactionDate: now()->toDateString()
                    );

                if ($reversals === []) {
                    throw ValidationException::withMessages([
                        'payment' =>
                        "The account transaction for sale payment {$payment->id} "
                            . 'is missing or has already been reversed.',
                    ]);
                }
            }

            $payment->update([
                'status' => SalePayment::STATUS_CANCELLED,
                'cancelled_by' => $userId,
                'cancelled_at' => now(),
                'remarks' => trim(
                    ($payment->remarks ? $payment->remarks . ' ' : '')
                        . $reason
                ),
            ]);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Payment Status
    |--------------------------------------------------------------------------
    */

    public function paymentStatus(
        float $paidAmount,
        float $balanceAmount
    ): string {
        if ($paidAmount <= 0) {
            return 'Unpaid';
        }

        if ($balanceAmount > 0) {
            return 'Partially Paid';
        }

        return 'Paid';
    }

    public function currentStock(
        int $companyId,
        int $storeId,
        ?int $godownId,
        int $productId
    ): float {
        return (float) (
            StockLedger::query()
            ->where('company_id', $companyId)
            ->where('store_id', $storeId)
            ->where('product_id', $productId)
            ->when(
                $godownId === null,
                fn(Builder $q) => $q->whereNull('godown_id'),
                fn(Builder $q) => $q->where('godown_id', $godownId)
            )
            ->latest('id')
            ->value('balance_qty')
            ?? 0
        );
    }

    public function generateInvoiceNo(int $storeId): string
    {
        $lastSale = Sales::query()
            ->where('store_id', $storeId)
            ->latest('id')
            ->lockForUpdate()
            ->first();

        if (!$lastSale) {
            return 'INV000001';
        }

        $number = (int) preg_replace(
            '/\D/',
            '',
            (string) $lastSale->invoice_no
        );

        return 'INV' . str_pad(
            (string) ($number + 1),
            6,
            '0',
            STR_PAD_LEFT
        );
    }

    public function previewInvoiceNo(int $storeId): string
    {
        $lastSale = Sales::query()
            ->where('store_id', $storeId)
            ->latest('id')
            ->first();

        if (!$lastSale) {
            return 'INV000001';
        }

        $number = (int) preg_replace(
            '/\D/',
            '',
            (string) $lastSale->invoice_no
        );

        return 'INV' . str_pad(
            (string) ($number + 1),
            6,
            '0',
            STR_PAD_LEFT
        );
    }

    public function paymentAccountsForStore(
        int $companyId,
        int $storeId
    ) {
        return Account::query()
            ->where('company_id', $companyId)
            ->where('store_id', $storeId)
            ->where('status', true)
            ->orderByRaw(
                "FIELD(account_type, 'cash', 'upi', 'bank', 'card', 'other')"
            )
            ->orderBy('account_name')
            ->get([
                'id',
                'account_code',
                'account_name',
                'account_type',
                'payment_mode',
            ]);
    }
}
