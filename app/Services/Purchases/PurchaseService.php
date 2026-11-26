<?php

namespace App\Services\Purchases;

use App\Models\Godown;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Store;
use App\Models\Supplier;
use App\Services\StockService;
use App\Services\SupplierLedgerService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Supplier purchase (stock-in) booking shared by the web Purchase screen
 * and the mobile API. Moved verbatim from PurchaseController.
 */
class PurchaseService
{
    public function __construct(
        private readonly StockService $stockService,
        private readonly SupplierLedgerService $supplierLedgerService
    ) {}

    /*
    |--------------------------------------------------------------------------
    | VALIDATE PURCHASE REQUEST
    |--------------------------------------------------------------------------
    |
    | New React form format:
    |
    | items: [
    |   {
    |       product_id: 1,
    |       godown_id: null,
    |       quantity: 10,
    |       free_quantity: 2,
    |       purchase_price: 100,
    |       discount: 50,
    |       gst_percent: 18
    |   }
    | ]
    |
    */

    public static function rules(): array
    {
        return [

            'supplier_id' => [
                'required',
                'integer',
                'exists:suppliers,id',
            ],


            'purchase_date' => [
                'required',
                'date',
            ],


            'invoice_no' => [
                'nullable',
                'string',
                'max:255',
            ],


            'invoice_date' => [
                'nullable',
                'date',
            ],


            'tax_type' => [
                'required',
                Rule::in([
                    'gst',
                    'non_gst',
                ]),
            ],


            'other_charges' => [
                'nullable',
                'numeric',
                'min:0',
            ],


            'paid_amount' => [
                'nullable',
                'numeric',
                'min:0',
                'max:0',
            ],


            'remarks' => [
                'nullable',
                'string',
                'max:2000',
            ],


            /*
            |--------------------------------------------------------------------------
            | Items
            |--------------------------------------------------------------------------
            */

            'items' => [
                'required',
                'array',
                'min:1',
            ],


            'items.*.product_id' => [
                'required',
                'integer',
                'exists:products,id',
            ],


            'items.*.godown_id' => [
                'nullable',
                'integer',
                'exists:godowns,id',
            ],


            'items.*.quantity' => [
                'required',
                'numeric',
                'gt:0',
            ],


            'items.*.free_quantity' => [
                'nullable',
                'numeric',
                'min:0',
            ],


            'items.*.purchase_price' => [
                'required',
                'numeric',
                'min:0',
            ],


            'items.*.discount' => [
                'nullable',
                'numeric',
                'min:0',
            ],


            'items.*.gst_percent' => [
                'nullable',
                'numeric',
                'min:0',
                'max:100',
            ],
        ];
    }

    public static function messages(): array
    {
        return [
            'paid_amount.max' =>
            'Record purchase payments from the Supplier Payments module so the supplier ledger and selected Cash/Bank account are updated together.',
        ];
    }

    /**
     * Validate supplier + duplicate bill, then create the purchase, its
     * items, stock-in entries and supplier ledger posting atomically.
     *
     * @param array $validated Data validated against self::rules().
     */
    public function create(
        array $validated,
        int $companyId,
        int $storeId,
        int $userId
    ): Purchase {
        $supplier =
            $this->validateSupplier(
                (int) $validated['supplier_id'],
                $companyId,
                $storeId
            );

        $this->validateDuplicateInvoice(
            $companyId,
            $storeId,
            $supplier->id,
            $validated['invoice_no'] ?? null
        );

        return DB::transaction(function () use (
            $validated,
            $companyId,
            $storeId,
            $supplier,
            $userId
        ): Purchase {
            /*
            |--------------------------------------------------------------------------
            | Generate Purchase Number
            |--------------------------------------------------------------------------
            */

            $purchaseNo =
                $this->generatePurchaseNumber(
                    $storeId
                );


            /*
            |--------------------------------------------------------------------------
            | Validate + Calculate Items
            |--------------------------------------------------------------------------
            */

            $calculated =
                $this->calculateItems(
                    $validated['items'],
                    $validated['tax_type'],
                    $companyId,
                    $storeId
                );


            /*
            |--------------------------------------------------------------------------
            | Header Totals
            |--------------------------------------------------------------------------
            */

            $subtotal =
                $calculated['subtotal'];


            $discount =
                $calculated['discount'];


            $taxAmount =
                $calculated['tax_amount'];


            $otherCharges =
                round(
                    (float)
                    (
                        $validated['other_charges']
                        ?? 0
                    ),
                    2
                );


            $grandTotal =
                round(
                    $calculated['line_total']
                        +
                        $otherCharges,
                    2
                );


            $paidAmount =
                round(
                    (float)
                    (
                        $validated['paid_amount']
                        ?? 0
                    ),
                    2
                );


            if (
                $paidAmount >
                $grandTotal
            ) {

                throw ValidationException::withMessages([
                    'paid_amount' =>
                    'Paid amount cannot be greater than the purchase total.',
                ]);
            }


            $balanceAmount =
                round(
                    $grandTotal
                        -
                        $paidAmount,
                    2
                );


            /*
            |--------------------------------------------------------------------------
            | Create Purchase
            |--------------------------------------------------------------------------
            */

            $purchase =
                Purchase::create([

                    'company_id' =>
                    $companyId,

                    'store_id' =>
                    $storeId,

                    'supplier_id' =>
                    $supplier->id,

                    'purchase_no' =>
                    $purchaseNo,

                    'purchase_date' =>
                    $validated['purchase_date'],

                    'invoice_no' =>
                    $this->nullableString(
                        $validated['invoice_no']
                            ?? null
                    ),

                    'invoice_date' =>
                    $validated['invoice_date']
                        ?? null,

                    'tax_type' =>
                    $validated['tax_type'],

                    'subtotal' =>
                    $subtotal,

                    'discount' =>
                    $discount,

                    'tax_amount' =>
                    $taxAmount,

                    'other_charges' =>
                    $otherCharges,

                    'grand_total' =>
                    $grandTotal,

                    'paid_amount' =>
                    $paidAmount,

                    'balance_amount' =>
                    $balanceAmount,

                    'remarks' =>
                    $this->nullableString(
                        $validated['remarks']
                            ?? null
                    ),

                    'status' =>
                    true,
                ]);


            /*
            |--------------------------------------------------------------------------
            | Create Items + Stock
            |--------------------------------------------------------------------------
            */

            foreach (
                $calculated['items']
                as $item
            ) {

                PurchaseItem::create([

                    'purchase_id' =>
                    $purchase->id,

                    'product_id' =>
                    $item['product']->id,

                    'godown_id' =>
                    $item['godown_id'],

                    'quantity' =>
                    $item['quantity'],

                    'free_quantity' =>
                    $item['free_quantity'],

                    'purchase_price' =>
                    $item['purchase_price'],

                    'discount' =>
                    $item['discount'],

                    'taxable_amount' =>
                    $item['taxable_amount'],

                    'gst_percent' =>
                    $item['gst_percent'],

                    'gst_amount' =>
                    $item['gst_amount'],

                    'line_total' =>
                    $item['line_total'],
                ]);


                /*
                |--------------------------------------------------------------------------
                | Physical Stock
                |--------------------------------------------------------------------------
                |
                | Qty + Free Qty both enter stock.
                |
                */

                $stockQty =
                    round(
                        $item['quantity']
                            +
                            $item['free_quantity'],
                        2
                    );


                $this->stockService
                    ->increaseStock(

                        $item['product'],

                        $stockQty,

                        'Purchase',

                        $companyId,

                        $storeId,

                        $item['godown_id'],

                        $purchase->id,

                        $purchase->purchase_no,

                        $item['purchase_price'],

                        'Purchase received'
                    );
            }


            $this->supplierLedgerService
                ->postPurchase(
                    $purchase,
                    $userId
                );


            return $purchase;
        });
    }

    /*
    |--------------------------------------------------------------------------
    | CALCULATE ITEMS
    |--------------------------------------------------------------------------
    */

    public function calculateItems(
        array $items,
        string $taxType,
        int $companyId,
        int $storeId
    ): array {

        $calculatedItems =
            [];


        $subtotal =
            0;


        $totalDiscount =
            0;


        $totalTax =
            0;


        $totalLineAmount =
            0;


        foreach (
            $items
            as $index => $item
        ) {

            /*
            |--------------------------------------------------------------------------
            | Product Branch Isolation
            |--------------------------------------------------------------------------
            */

            $product =
                Product::query()
                ->where(
                    'id',
                    $item['product_id']
                )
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
                ->first();


            if (
                !$product
            ) {

                throw ValidationException::withMessages([
                    "items.{$index}.product_id" =>
                    'Selected product does not belong to the active branch or is inactive.',
                ]);
            }


            /*
            |--------------------------------------------------------------------------
            | Location
            |--------------------------------------------------------------------------
            */

            $godownId =
                !empty($item['godown_id'])
                ? (int) $item['godown_id']
                : null;


            if (
                $godownId !== null
            ) {

                $godownExists =
                    Godown::query()
                    ->where(
                        'id',
                        $godownId
                    )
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
                    ->exists();


                if (
                    !$godownExists
                ) {

                    throw ValidationException::withMessages([
                        "items.{$index}.godown_id" =>
                        'Selected godown does not belong to the active branch.',
                    ]);
                }
            }


            /*
            |--------------------------------------------------------------------------
            | Quantities
            |--------------------------------------------------------------------------
            */

            $quantity =
                round(
                    (float)
                    $item['quantity'],
                    2
                );


            $freeQuantity =
                round(
                    (float)
                    (
                        $item['free_quantity']
                        ?? 0
                    ),
                    2
                );


            /*
            |--------------------------------------------------------------------------
            | Price
            |--------------------------------------------------------------------------
            */

            $purchasePrice =
                round(
                    (float)
                    $item['purchase_price'],
                    2
                );


            /*
            |--------------------------------------------------------------------------
            | Gross
            |--------------------------------------------------------------------------
            |
            | Free quantity has no purchase cost.
            |
            */

            $grossAmount =
                round(
                    $quantity
                        *
                        $purchasePrice,
                    2
                );


            /*
            |--------------------------------------------------------------------------
            | Discount
            |--------------------------------------------------------------------------
            |
            | Discount is stored as line discount amount.
            |
            */

            $discount =
                round(
                    (float)
                    (
                        $item['discount']
                        ?? 0
                    ),
                    2
                );


            if (
                $discount >
                $grossAmount
            ) {

                throw ValidationException::withMessages([
                    "items.{$index}.discount" =>
                    'Line discount cannot exceed the gross line amount.',
                ]);
            }


            /*
            |--------------------------------------------------------------------------
            | Taxable
            |--------------------------------------------------------------------------
            */

            $taxableAmount =
                round(
                    max(
                        0,
                        $grossAmount
                            -
                            $discount
                    ),
                    2
                );


            /*
            |--------------------------------------------------------------------------
            | GST
            |--------------------------------------------------------------------------
            */

            $gstPercent =
                $taxType ===
                'gst'
                ? round(
                    (float)
                    (
                        $item['gst_percent']
                        ?? $product->gst_percent
                        ?? 0
                    ),
                    2
                )
                : 0;


            $gstAmount =
                $taxType ===
                'gst'
                ? round(
                    $taxableAmount
                        *
                        $gstPercent
                        /
                        100,
                    2
                )
                : 0;


            /*
            |--------------------------------------------------------------------------
            | Line Total
            |--------------------------------------------------------------------------
            */

            $lineTotal =
                round(
                    $taxableAmount
                        +
                        $gstAmount,
                    2
                );


            /*
            |--------------------------------------------------------------------------
            | Accumulate
            |--------------------------------------------------------------------------
            */

            $subtotal +=
                $grossAmount;


            $totalDiscount +=
                $discount;


            $totalTax +=
                $gstAmount;


            $totalLineAmount +=
                $lineTotal;


            /*
            |--------------------------------------------------------------------------
            | Item
            |--------------------------------------------------------------------------
            */

            $calculatedItems[] = [

                'product' =>
                $product,

                'godown_id' =>
                $godownId,

                'quantity' =>
                $quantity,

                'free_quantity' =>
                $freeQuantity,

                'purchase_price' =>
                $purchasePrice,

                'discount' =>
                $discount,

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


        return [

            'items' =>
            $calculatedItems,

            'subtotal' =>
            round(
                $subtotal,
                2
            ),

            'discount' =>
            round(
                $totalDiscount,
                2
            ),

            'tax_amount' =>
            round(
                $totalTax,
                2
            ),

            'line_total' =>
            round(
                $totalLineAmount,
                2
            ),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | VALIDATE SUPPLIER
    |--------------------------------------------------------------------------
    */

    public function validateSupplier(
        int $supplierId,
        int $companyId,
        int $storeId
    ): Supplier {

        $supplier =
            Supplier::query()
            ->where(
                'id',
                $supplierId
            )
            ->where(
                'company_id',
                $companyId
            )
            ->where(
                'status',
                true
            )
            ->whereHas(
                'stores',
                function ($query) use (
                    $storeId
                ) {

                    $query->where(
                        'stores.id',
                        $storeId
                    );
                }
            )
            ->first();


        if (
            !$supplier
        ) {

            throw ValidationException::withMessages([
                'supplier_id' =>
                'Selected supplier is not available for the active branch.',
            ]);
        }


        return $supplier;
    }

    /*
    |--------------------------------------------------------------------------
    | DUPLICATE SUPPLIER INVOICE
    |--------------------------------------------------------------------------
    */

    public function validateDuplicateInvoice(
        int $companyId,
        int $storeId,
        int $supplierId,
        ?string $invoiceNo,
        ?int $ignorePurchaseId = null
    ): void {

        $invoiceNo =
            $this->nullableString(
                $invoiceNo
            );


        if (
            $invoiceNo === null
        ) {
            return;
        }


        $query =
            Purchase::query()
            ->where(
                'company_id',
                $companyId
            )
            ->where(
                'store_id',
                $storeId
            )
            ->where(
                'supplier_id',
                $supplierId
            )
            ->where(
                'invoice_no',
                $invoiceNo
            );


        if (
            $ignorePurchaseId !== null
        ) {

            $query->where(
                'id',
                '!=',
                $ignorePurchaseId
            );
        }


        if (
            $query->exists()
        ) {

            throw ValidationException::withMessages([
                'invoice_no' =>
                'This supplier invoice number already exists in the active branch.',
            ]);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | GENERATE PURCHASE NUMBER
    |--------------------------------------------------------------------------
    */

    public function generatePurchaseNumber(
        int $storeId
    ): string {

        /*
        |--------------------------------------------------------------------------
        | Lock the branch's latest purchase while generating the next number.
        |--------------------------------------------------------------------------
        */

        $lastPurchase =
            Purchase::query()
            ->where(
                'store_id',
                $storeId
            )
            ->orderByDesc(
                'id'
            )
            ->lockForUpdate()
            ->first([
                'purchase_no',
            ]);


        $next =
            $this->extractPurchaseSequence(
                $lastPurchase?->purchase_no
            )
            +
            1;


        return 'PUR'
            .
            str_pad(
                (string) $next,
                6,
                '0',
                STR_PAD_LEFT
            );
    }

    /*
    |--------------------------------------------------------------------------
    | EXTRACT NUMBER
    |--------------------------------------------------------------------------
    */

    public function extractPurchaseSequence(
        ?string $purchaseNo
    ): int {

        if (
            !$purchaseNo
        ) {
            return 0;
        }


        if (
            preg_match(
                '/(\d+)$/',
                $purchaseNo,
                $matches
            )
        ) {

            return (int) $matches[1];
        }


        return 0;
    }

    /*
    |--------------------------------------------------------------------------
    | PREVIEW PURCHASE NUMBER
    |--------------------------------------------------------------------------
    */

    public function previewPurchaseNumber(
        int $storeId
    ): string {

        $lastPurchase =
            Purchase::query()
            ->where(
                'store_id',
                $storeId
            )
            ->orderByDesc(
                'id'
            )
            ->first([
                'purchase_no',
            ]);


        $next =
            $this->extractPurchaseSequence(
                $lastPurchase?->purchase_no
            )
            +
            1;


        return 'PUR'
            .
            str_pad(
                (string) $next,
                6,
                '0',
                STR_PAD_LEFT
            );
    }

    private function nullableString(
        mixed $value
    ): ?string {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
