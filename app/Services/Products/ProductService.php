<?php

namespace App\Services\Products;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Godown;
use App\Models\Product;
use App\Models\StockLedger;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\Unit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Product master operations shared by the web Products screen and the
 * mobile API. Moved from ProductController.
 */
class ProductService
{
    /*
    |--------------------------------------------------------------------------
    | Validation
    |--------------------------------------------------------------------------
    */

    public function rules(
        int $companyId,
        int $storeId,
        ?Product $product = null,
        array $input = []
    ): array {

        $productId =
            $product?->id;


        return [

            'category_id' => [
                'required',
                'integer',
            ],

            'brand_id' => [
                'nullable',
                'integer',
            ],

            'unit_id' => [
                'required',
                'integer',
            ],

            'supplier_id' => [
                'nullable',
                'integer',
            ],

            'product_code' => [
                'nullable',
                'string',
                'max:50',

                Rule::unique(
                    'products',
                    'product_code'
                )
                    ->where(
                        fn($query) =>
                        $query->where(
                            'store_id',
                            $storeId
                        )
                    )
                    ->ignore(
                        $productId
                    ),
            ],

            'barcode' => [
                'nullable',
                'string',
                'max:100',

                Rule::unique(
                    'products',
                    'barcode'
                )
                    ->where(
                        fn($query) =>
                        $query->where(
                            'store_id',
                            $storeId
                        )
                    )
                    ->ignore(
                        $productId
                    ),
            ],

            'product_name' => [
                'required',
                'string',
                'max:255',
            ],

            'part_number' => [
                'nullable',
                'string',
                'max:255',
            ],

            'manufacturer' => [
                'nullable',
                'string',
                'max:255',
            ],

            'rack_location' => [
                'nullable',
                'string',
                'max:255',
            ],

            'hsn_code' => [
                'nullable',
                'string',
                'max:20',
            ],

            'gst_percent' => [
                'required',
                'numeric',
                'min:0',
                'max:100',
            ],

            /*
            |--------------------------------------------------------------------------
            | Prices
            |--------------------------------------------------------------------------
            */

            'purchase_price' => [
                'required',
                'numeric',
                'min:0',
            ],

            'selling_price' => [
                'required',
                'numeric',
                'min:0',
            ],

            'wholesale_price' => [
                'required',
                'numeric',
                'min:0',
            ],

            'mechanic_price' => [
                'required',
                'numeric',
                'min:0',
            ],

            'mrp' => [
                'required',
                'numeric',
                'min:0',
            ],

            /*
            |--------------------------------------------------------------------------
            | Stock Limits
            |--------------------------------------------------------------------------
            */

            'opening_stock' => [
                'required',
                'numeric',
                'min:0',
            ],

            'opening_location' => [
                Rule::requiredIf(
                    $product === null
                ),
                'nullable',
                Rule::in([
                    'shop',
                    'godown',
                ]),
            ],

            'godown_id' => [
                Rule::requiredIf(
                    $product === null
                        &&
                        ($input['opening_location'] ?? null) === 'godown'
                        &&
                        (float) ($input['opening_stock'] ?? 0) > 0
                ),
                'nullable',
                'integer',
            ],

            'minimum_stock' => [
                'required',
                'numeric',
                'min:0',
            ],

            'maximum_stock' => [
                'nullable',
                'numeric',
                'gte:minimum_stock',
            ],

            /*
            |--------------------------------------------------------------------------
            | Other
            |--------------------------------------------------------------------------
            */

            'image' => [
                'nullable',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:3072',
            ],

            'description' => [
                'nullable',
                'string',
            ],

            'status' => [
                'required',
                'boolean',
            ],
        ];
    }

    /**
     * Full create flow used by the API: masters check, opening stock
     * location, product code, record + opening stock ledger.
     *
     * @param array $validated Data validated against rules().
     */
    public function create(
        array $validated,
        int $companyId,
        int $storeId,
        ?string $imagePath = null
    ): Product {
        $this->validateMasters($validated, $companyId, $storeId);

        $openingStock = (float) ($validated['opening_stock'] ?? 0);

        $openingGodownId = $this->resolveOpeningGodownId(
            $validated,
            $companyId,
            $storeId,
            $openingStock
        );

        $productCode = filled($validated['product_code'] ?? null)
            ? strtoupper(trim($validated['product_code']))
            : $this->generateProductCode($storeId);

        return $this->createRecord(
            $validated,
            $companyId,
            $storeId,
            $productCode,
            $imagePath,
            $openingStock,
            $openingGodownId
        );
    }

    /**
     * Insert the product and its opening stock ledger atomically.
     */
    public function createRecord(
        array $validated,
        int $companyId,
        int $storeId,
        string $productCode,
        ?string $imagePath,
        float $openingStock,
        ?int $openingGodownId
    ): Product {
        return DB::transaction(function () use (
            $validated,
            $companyId,
            $storeId,
            $productCode,
            $imagePath,
            $openingStock,
            $openingGodownId
        ): Product {

            $product =
                Product::create([
                    'company_id' =>
                    $companyId,

                    'store_id' =>
                    $storeId,

                    'category_id' =>
                    $validated['category_id'],

                    'brand_id' =>
                    $validated['brand_id']
                        ?? null,

                    'unit_id' =>
                    $validated['unit_id'],

                    'supplier_id' =>
                    $validated['supplier_id']
                        ?? null,

                    'product_code' =>
                    $productCode,

                    'barcode' =>
                    $this->nullableString(
                        $validated['barcode']
                            ?? null
                    ),

                    'product_name' =>
                    trim(
                        $validated['product_name']
                    ),

                    'part_number' =>
                    $this->nullableString(
                        $validated['part_number']
                            ?? null
                    ),

                    'manufacturer' =>
                    $this->nullableString(
                        $validated['manufacturer']
                            ?? null
                    ),

                    'rack_location' =>
                    $this->nullableString(
                        $validated['rack_location']
                            ?? null
                    ),

                    'hsn_code' =>
                    $this->nullableString(
                        $validated['hsn_code']
                            ?? null
                    ),

                    'gst_percent' =>
                    $validated['gst_percent'],

                    'purchase_price' =>
                    $validated['purchase_price'],

                    'selling_price' =>
                    $validated['selling_price'],

                    'wholesale_price' =>
                    $validated['wholesale_price'],

                    'mechanic_price' =>
                    $validated['mechanic_price'],

                    'mrp' =>
                    $validated['mrp'],

                    'opening_stock' =>
                    $openingStock,

                    'current_stock' =>
                    $openingStock,

                    'minimum_stock' =>
                    $validated['minimum_stock'],

                    'maximum_stock' =>
                    $validated['maximum_stock']
                        ?? null,

                    'image' =>
                    $imagePath,

                    'description' =>
                    $this->nullableString(
                        $validated['description']
                            ?? null
                    ),

                    'status' =>
                    $validated['status'],
                ]);


            if (
                $openingStock > 0
            ) {
                $this->createOpeningStockLedger(
                    $product,
                    $companyId,
                    $storeId,
                    $openingGodownId,
                    $openingStock
                );
            }

            return $product;
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Validate Related Masters
    |--------------------------------------------------------------------------
    */

    /**
     * Update product master fields. Stock is never rewritten here; use
     * purchases / stock adjustments for quantity changes.
     */
    public function updateRecord(
        Product $product,
        array $validated,
        string $productCode,
        ?string $newImage
    ): void {
        DB::transaction(function () use (
            $product,
            $validated,
            $productCode,
            $newImage
        ) {

        $product->update([

            'category_id' =>
            $validated['category_id'],

            'brand_id' =>
            $validated['brand_id']
                ?? null,

            'unit_id' =>
            $validated['unit_id'],

            'supplier_id' =>
            $validated['supplier_id']
                ?? null,

            'product_code' =>
            $productCode,

            'barcode' =>
            $this->nullableString(
                $validated['barcode']
                    ?? null
            ),

            'product_name' =>
            trim(
                $validated['product_name']
            ),

            'part_number' =>
            $this->nullableString(
                $validated['part_number']
                    ?? null
            ),

            'manufacturer' =>
            $this->nullableString(
                $validated['manufacturer']
                    ?? null
            ),

            'rack_location' =>
            $this->nullableString(
                $validated['rack_location']
                    ?? null
            ),

            'hsn_code' =>
            $this->nullableString(
                $validated['hsn_code']
                    ?? null
            ),

            'gst_percent' =>
            $validated['gst_percent'],

            'purchase_price' =>
            $validated['purchase_price'],

            'selling_price' =>
            $validated['selling_price'],

            'wholesale_price' =>
            $validated['wholesale_price'],

            'mechanic_price' =>
            $validated['mechanic_price'],

            'mrp' =>
            $validated['mrp'],

            /*
            |--------------------------------------------------------------------------
            | Opening Stock
            |--------------------------------------------------------------------------
            |
            | Do not rewrite Stock Ledger from Product Edit.
            | This field is only retained for legacy/reference use.
            |
            */

            'minimum_stock' =>
            $validated['minimum_stock'],

            'maximum_stock' =>
            $validated['maximum_stock']
                ?? null,

            'image' =>
            $newImage
                ?? $product->image,

            'description' =>
            $this->nullableString(
                $validated['description']
                    ?? null
            ),

            'status' =>
            $validated['status'],
        ]);
    });
    }

    /**
     * Full update flow used by the API.
     */
    public function update(
        Product $product,
        array $validated,
        int $companyId,
        int $storeId,
        ?string $newImage = null
    ): Product {
        $this->validateMasters($validated, $companyId, $storeId);

        $productCode = filled($validated['product_code'] ?? null)
            ? strtoupper(trim($validated['product_code']))
            : $product->product_code;

        $this->updateRecord($product, $validated, $productCode, $newImage);

        return $product->refresh();
    }


    public function validateMasters(
        array $data,
        int $companyId,
        int $storeId
    ): void {

        /*
    |--------------------------------------------------------------------------
    | Category
    |--------------------------------------------------------------------------
    */

        $categoryExists =
            Category::query()
            ->where(
                'company_id',
                $companyId
            )
            ->where(
                'store_id',
                $storeId
            )
            ->whereKey(
                $data['category_id']
            )
            ->exists();


        if (
            !$categoryExists
        ) {

            throw \Illuminate\Validation\ValidationException::withMessages([
                'category_id' =>
                'The selected category does not belong to the active branch.',
            ]);
        }


        /*
    |--------------------------------------------------------------------------
    | Brand
    |--------------------------------------------------------------------------
    */

        if (
            filled(
                $data['brand_id']
                    ?? null
            )
        ) {

            $brandExists =
                Brand::query()
                ->where(
                    'company_id',
                    $companyId
                )
                ->where(
                    'store_id',
                    $storeId
                )
                ->whereKey(
                    $data['brand_id']
                )
                ->exists();


            if (
                !$brandExists
            ) {

                throw \Illuminate\Validation\ValidationException::withMessages([
                    'brand_id' =>
                    'The selected brand does not belong to the active branch.',
                ]);
            }
        }


        /*
    |--------------------------------------------------------------------------
    | Unit
    |--------------------------------------------------------------------------
    */

        $unitExists =
            Unit::query()
            ->where(
                'company_id',
                $companyId
            )
            ->where(
                'store_id',
                $storeId
            )
            ->whereKey(
                $data['unit_id']
            )
            ->exists();


        if (
            !$unitExists
        ) {

            throw \Illuminate\Validation\ValidationException::withMessages([
                'unit_id' =>
                'The selected unit does not belong to the active branch.',
            ]);
        }


        /*
    |--------------------------------------------------------------------------
    | Supplier
    |--------------------------------------------------------------------------
    */

        if (
            filled(
                $data['supplier_id']
                    ?? null
            )
        ) {

            $supplierExists =
                Supplier::query()
                ->where(
                    'company_id',
                    $companyId
                )
                ->whereKey(
                    $data['supplier_id']
                )
                ->whereHas(
                    'stores',
                    function (
                        Builder $query
                    ) use (
                        $storeId
                    ) {

                        $query->where(
                            'stores.id',
                            $storeId
                        );
                    }
                )
                ->exists();


            if (
                !$supplierExists
            ) {

                throw \Illuminate\Validation\ValidationException::withMessages([
                    'supplier_id' =>
                    'The selected supplier is not available for the active branch.',
                ]);
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Resolve Opening Godown
    |--------------------------------------------------------------------------
    */

    public function resolveOpeningGodownId(
        array $data,
        int $companyId,
        int $storeId,
        float $openingStock
    ): ?int {
        if (
            $openingStock <= 0
            ||
            ($data['opening_location'] ?? 'shop') === 'shop'
        ) {
            return null;
        }


        $godownId =
            (int) (
                $data['godown_id']
                ?? 0
            );


        if (
            !$godownId
        ) {
            abort(
                422,
                'Please select a Godown for the opening stock.'
            );
        }


        $godown =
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
            ->first();


        if (
            !$godown
        ) {
            abort(
                422,
                'The selected Godown is unavailable for this branch.'
            );
        }


        return (int) $godown->id;
    }

    /*
    |--------------------------------------------------------------------------
    | Create Opening Stock Ledger
    |--------------------------------------------------------------------------
    */

    public function createOpeningStockLedger(
        Product $product,
        int $companyId,
        int $storeId,
        ?int $godownId,
        float $openingStock
    ): void {
        $unitCost =
            (float) $product->purchase_price;


        StockLedger::create([
            'company_id' =>
            $companyId,

            'store_id' =>
            $storeId,

            'godown_id' =>
            $godownId,

            'product_id' =>
            $product->id,

            'transaction_date' =>
            now(),

            'transaction_type' =>
            'opening_stock',

            'reference_id' =>
            $product->id,

            'reference_no' =>
            $product->product_code,

            'qty_in' =>
            $openingStock,

            'qty_out' =>
            0,

            'balance_qty' =>
            $openingStock,

            'unit_cost' =>
            $unitCost,

            'total_cost' =>
            round(
                $openingStock
                    *
                    $unitCost,
                2
            ),

            'remarks' =>
            $godownId === null
                ? 'Opening stock added to Shop during product creation.'
                : 'Opening stock added to Godown during product creation.',
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Product Code
    |--------------------------------------------------------------------------
    */

    public function generateProductCode(
        int $storeId
    ): string {

        return DB::transaction(
            function () use (
                $storeId
            ) {

                $store =
                    Store::query()

                    ->whereKey(
                        $storeId
                    )

                    ->lockForUpdate()

                    ->firstOrFail();


                $lastProductId =
                    Product::query()

                    ->where(
                        'store_id',
                        $storeId
                    )

                    ->max(
                        'id'
                    )

                    ?? 0;


                $nextNumber =
                    ((int) $lastProductId)
                    + 1;


                $prefix =
                    strtoupper(
                        trim(
                            (string) (
                                $store->store_code
                                ?: 'PRD'
                            )
                        )
                    );


                return $prefix
                    .
                    '-P'
                    .
                    str_pad(
                        $nextNumber,
                        6,
                        '0',
                        STR_PAD_LEFT
                    );
            }
        );
    }

    private function nullableString(
        mixed $value
    ): ?string {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value !== '' ? $value : null;
    }
}
