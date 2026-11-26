<?php

namespace App\Http\Controllers;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Godown;
use App\Models\Product;
use App\Models\StockLedger;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\Unit;
use App\Services\Products\ProductService;
use App\Support\AppResponse;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

use Inertia\Inertia;
use Inertia\Response;


class ProductController extends Controller implements HasMiddleware
{
    public function __construct(
        private readonly ProductService $productService
    ) {}

    /*
    |--------------------------------------------------------------------------
    | Middleware
    |--------------------------------------------------------------------------
    */

    public static function middleware(): array
    {
        return [

            new Middleware(
                'permission:product.view',
                only: [
                    'index',
                ]
            ),

            new Middleware(
                'permission:product.show',
                only: [
                    'show',
                ]
            ),

            new Middleware(
                'permission:product.create',
                only: [
                    'create',
                    'store',
                ]
            ),

            new Middleware(
                'permission:product.edit',
                only: [
                    'edit',
                    'update',
                    'toggleStatus',
                ]
            ),

            new Middleware(
                'permission:product.delete',
                only: [
                    'destroy',
                ]
            ),
        ];
    }


    /*
    |--------------------------------------------------------------------------
    | Index
    |--------------------------------------------------------------------------
    */

    public function index(
        Request $request
    ): Response {

        [
            $companyId,
            $storeId,
        ] = $this->context();


        $search =
            trim(
                (string) $request->input(
                    'search',
                    ''
                )
            );


        $categoryId =
            $request->input(
                'category_id'
            );


        $brandId =
            $request->input(
                'brand_id'
            );


        $status =
            $request->input(
                'status'
            );


        /*
        |--------------------------------------------------------------------------
        | Products
        |--------------------------------------------------------------------------
        */

        $products =
            Product::query()

            ->forContext(
                $companyId,
                $storeId
            )

            ->with([
                'category:id,name',
                'brand:id,brand_name',
                'unit:id,unit_name,short_name',
                'supplier:id,supplier_name',
            ])

            ->when(
                $search !== '',
                function (
                    Builder $query
                ) use (
                    $search
                ) {

                    $query->where(
                        function (
                            Builder $subQuery
                        ) use (
                            $search
                        ) {

                            $subQuery
                                ->where(
                                    'product_code',
                                    'like',
                                    "%{$search}%"
                                )

                                ->orWhere(
                                    'product_name',
                                    'like',
                                    "%{$search}%"
                                )

                                ->orWhere(
                                    'barcode',
                                    'like',
                                    "%{$search}%"
                                )

                                ->orWhere(
                                    'part_number',
                                    'like',
                                    "%{$search}%"
                                )

                                ->orWhere(
                                    'manufacturer',
                                    'like',
                                    "%{$search}%"
                                )

                                ->orWhere(
                                    'hsn_code',
                                    'like',
                                    "%{$search}%"
                                );
                        }
                    );
                }
            )

            ->when(
                filled(
                    $categoryId
                ),
                fn(
                    Builder $query
                ) =>
                $query->where(
                    'category_id',
                    (int) $categoryId
                )
            )

            ->when(
                filled(
                    $brandId
                ),
                fn(
                    Builder $query
                ) =>
                $query->where(
                    'brand_id',
                    (int) $brandId
                )
            )

            ->when(
                $status !== null
                    &&
                    $status !== '',
                fn(
                    Builder $query
                ) =>
                $query->where(
                    'status',
                    (bool) ((int) $status)
                )
            )

            ->orderBy(
                'product_name'
            )

            ->paginate(
                20
            )

            ->withQueryString();


        /*
        |--------------------------------------------------------------------------
        | Current Stock
        |--------------------------------------------------------------------------
        */

        $products
            ->getCollection()
            ->transform(
                function (
                    Product $product
                ) use (
                    $companyId,
                    $storeId
                ) {

                    $stock =
                        $this->stockSummary(
                            $product,
                            $companyId,
                            $storeId
                        );


                    return $this->productData(
                        $product,
                        $stock
                    );
                }
            );


        /*
        |--------------------------------------------------------------------------
        | Filter Masters
        |--------------------------------------------------------------------------
        */

        $categories =
            Category::query()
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
            ->orderBy(
                'name'
            )
            ->get([
                'id',
                'name',
            ]);


        $brands =
            Brand::query()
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
            ->orderBy(
                'brand_name'
            )
            ->get([
                'id',
                'brand_name',
            ]);


        /*
        |--------------------------------------------------------------------------
        | Summary
        |--------------------------------------------------------------------------
        */

        $baseQuery =
            Product::query()
            ->forContext(
                $companyId,
                $storeId
            );


        $summary = [

            'total' => (clone $baseQuery)
                ->count(),

            'active' => (clone $baseQuery)
                ->where(
                    'status',
                    true
                )
                ->count(),

            'inactive' => (clone $baseQuery)
                ->where(
                    'status',
                    false
                )
                ->count(),
        ];


        return Inertia::render(
            'Products/Index',
            [

                'products' =>
                $products,

                'categories' =>
                $categories,

                'brands' =>
                $brands,

                'summary' =>
                $summary,

                'filters' => [

                    'search' =>
                    $search,

                    'category_id' =>
                    $categoryId ?? '',

                    'brand_id' =>
                    $brandId ?? '',

                    'status' =>
                    $status ?? '',
                ],
            ]
        );
    }


    /*
    |--------------------------------------------------------------------------
    | Create
    |--------------------------------------------------------------------------
    */

    public function create(): Response
    {
        [
            $companyId,
            $storeId,
        ] = $this->context();


        return Inertia::render(
            'Products/Create',
            [
                'categories' =>
                $this->categories(
                    $companyId,
                    $storeId
                ),

                'brands' =>
                $this->brands(
                    $companyId,
                    $storeId
                ),

                'units' =>
                $this->units(
                    $companyId,
                    $storeId
                ),

                'suppliers' =>
                $this->suppliers(
                    $companyId,
                    $storeId
                ),

                'godowns' =>
                $this->godowns(
                    $companyId,
                    $storeId
                ),
            ]
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Store
    |--------------------------------------------------------------------------
    */

    public function store(
        Request $request
    ) {
        [
            $companyId,
            $storeId,
        ] = $this->context();


        $validated =
            $this->validateProduct(
                $request,
                $companyId,
                $storeId
            );


        /*
        |--------------------------------------------------------------------------
        | Validate Related Masters
        |--------------------------------------------------------------------------
        */

        $this->productService->validateMasters(
            $validated,
            $companyId,
            $storeId
        );


        /*
        |--------------------------------------------------------------------------
        | Validate Opening Location
        |--------------------------------------------------------------------------
        */

        $openingStock =
            (float) (
                $validated['opening_stock']
                ?? 0
            );


        $openingGodownId =
            $this->productService->resolveOpeningGodownId(
                $validated,
                $companyId,
                $storeId,
                $openingStock
            );


        /*
        |--------------------------------------------------------------------------
        | Product Code
        |--------------------------------------------------------------------------
        */

        $productCode =
            filled(
                $validated['product_code']
                    ?? null
            )
            ? strtoupper(
                trim(
                    $validated['product_code']
                )
            )
            : $this->productService->generateProductCode(
                $storeId
            );


        /*
        |--------------------------------------------------------------------------
        | Image
        |--------------------------------------------------------------------------
        */

        $imagePath = null;


        if (
            $request->hasFile(
                'image'
            )
        ) {
            $imagePath =
                $request
                ->file(
                    'image'
                )
                ->store(
                    'products',
                    'public'
                );
        }


        /*
        |--------------------------------------------------------------------------
        | Create Product + Opening Stock Atomically
        |--------------------------------------------------------------------------
        */

        try {
            $product =
                $this->productService->createRecord(
                    $validated,
                    $companyId,
                    $storeId,
                    $productCode,
                    $imagePath,
                    $openingStock,
                    $openingGodownId
                );
        } catch (
            QueryException $exception
        ) {
            if (
                $imagePath
            ) {
                Storage::disk(
                    'public'
                )->delete(
                    $imagePath
                );
            }


            if (
                $this->isDuplicateException(
                    $exception
                )
            ) {
                return AppResponse::error(
                    'Product code or barcode already exists in this branch.',
                    true
                );
            }


            report(
                $exception
            );


            return AppResponse::error(
                'Product could not be created. Please try again.',
                true
            );
        } catch (
            \Throwable $exception
        ) {
            if (
                $imagePath
            ) {
                Storage::disk(
                    'public'
                )->delete(
                    $imagePath
                );
            }


            report(
                $exception
            );


            return AppResponse::error(
                'Product could not be created. Please try again.',
                true
            );
        }


        return AppResponse::successRoute(
            'products.index',
            "Product {$product->product_name} created successfully."
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Show
    |--------------------------------------------------------------------------
    */

    public function show(
        Product $product
    ): Response {

        [
            $companyId,
            $storeId,
        ] = $this->context();


        $this->ensureProductAvailable(
            $product
        );


        $product->load([
            'category:id,name',
            'brand:id,brand_name',
            'unit:id,unit_name,short_name',
            'supplier:id,supplier_name',
        ]);


        $stock =
            $this->stockSummary(
                $product,
                $companyId,
                $storeId
            );


        return Inertia::render(
            'Products/Show',
            [

                'product' =>
                $this->productData(
                    $product,
                    $stock,
                    true
                ),
            ]
        );
    }


    /*
    |--------------------------------------------------------------------------
    | Edit
    |--------------------------------------------------------------------------
    */

    public function edit(
        Product $product
    ): Response {

        [
            $companyId,
            $storeId,
        ] = $this->context();


        $this->ensureProductAvailable(
            $product
        );


        return Inertia::render(
            'Products/Edit',
            [

                'product' => [

                    'id' =>
                    $product->id,

                    'category_id' =>
                    $product->category_id,

                    'brand_id' =>
                    $product->brand_id,

                    'unit_id' =>
                    $product->unit_id,

                    'supplier_id' =>
                    $product->supplier_id,

                    'product_code' =>
                    $product->product_code,

                    'barcode' =>
                    $product->barcode,

                    'product_name' =>
                    $product->product_name,

                    'part_number' =>
                    $product->part_number,

                    'manufacturer' =>
                    $product->manufacturer,

                    'rack_location' =>
                    $product->rack_location,

                    'hsn_code' =>
                    $product->hsn_code,

                    'gst_percent' =>
                    $product->gst_percent,

                    'purchase_price' =>
                    $product->purchase_price,

                    'selling_price' =>
                    $product->selling_price,

                    'wholesale_price' =>
                    $product->wholesale_price,

                    'mechanic_price' =>
                    $product->mechanic_price,

                    'mrp' =>
                    $product->mrp,

                    'opening_stock' =>
                    $product->opening_stock,

                    'minimum_stock' =>
                    $product->minimum_stock,

                    'maximum_stock' =>
                    $product->maximum_stock,

                    'image' =>
                    $product->image,

                    'description' =>
                    $product->description,

                    'status' =>
                    (bool) $product->status,
                ],

                'categories' =>
                $this->categories(
                    $companyId,
                    $storeId,
                    true
                ),

                'brands' =>
                $this->brands(
                    $companyId,
                    $storeId,
                    true
                ),

                'units' =>
                $this->units(
                    $companyId,
                    $storeId,
                    true
                ),

                'suppliers' =>
                $this->suppliers(
                    $companyId,
                    $storeId,
                    true
                ),

                'godowns' =>
                $this->godowns(
                    $companyId,
                    $storeId,
                    true
                ),
            ]
        );
    }


    /*
    |--------------------------------------------------------------------------
    | Update
    |--------------------------------------------------------------------------
    */

    public function update(
        Request $request,
        Product $product
    ) {

        [
            $companyId,
            $storeId,
        ] = $this->context();


        $this->ensureProductAvailable(
            $product
        );


        $validated =
            $this->validateProduct(
                $request,
                $companyId,
                $storeId,
                $product
            );



        $this->productService->validateMasters(
            $validated,
            $companyId,
            $storeId
        );



        /*
        |--------------------------------------------------------------------------
        | Product Code
        |--------------------------------------------------------------------------
        */

        $productCode =
            filled(
                $validated['product_code']
                    ?? null
            )
            ? strtoupper(
                trim(
                    $validated['product_code']
                )
            )
            : $product->product_code;


        /*
        |--------------------------------------------------------------------------
        | Image
        |--------------------------------------------------------------------------
        */

        $oldImage =
            $product->image;


        $newImage =
            null;


        if (
            $request->hasFile(
                'image'
            )
        ) {

            $newImage =
                $request
                ->file(
                    'image'
                )
                ->store(
                    'products',
                    'public'
                );
        }


        try {

            $this->productService->updateRecord(
                $product,
                $validated,
                $productCode,
                $newImage
            );
        } catch (
            QueryException $exception
        ) {

            if (
                $newImage
            ) {

                Storage::disk(
                    'public'
                )->delete(
                    $newImage
                );
            }


            if (
                $this->isDuplicateException(
                    $exception
                )
            ) {

                return AppResponse::error(
                    'Product code or barcode already exists in this branch.',
                    true
                );
            }


            report(
                $exception
            );


            return AppResponse::error(
                'Product could not be updated. Please try again.',
                true
            );
        }


        /*
        |--------------------------------------------------------------------------
        | Remove Previous Image
        |--------------------------------------------------------------------------
        */

        if (
            $newImage
            &&
            $oldImage
            &&
            $oldImage !== $newImage
        ) {

            Storage::disk(
                'public'
            )->delete(
                $oldImage
            );
        }


        return AppResponse::successRoute(
            'products.index',
            'Product updated successfully.'
        );
    }


    /*
    |--------------------------------------------------------------------------
    | Toggle Status
    |--------------------------------------------------------------------------
    */

    public function toggleStatus(
        Product $product
    ) {

        $this->ensureProductAvailable(
            $product
        );


        $product->update([

            'status' =>
            !$product->status,
        ]);


        return AppResponse::success(
            $product->status
                ? 'Product activated successfully.'
                : 'Product deactivated successfully.'
        );
    }


    /*
    |--------------------------------------------------------------------------
    | Destroy
    |--------------------------------------------------------------------------
    */

    public function destroy(
        Product $product
    ) {

        $this->ensureProductAvailable(
            $product
        );


        /*
        |--------------------------------------------------------------------------
        | Stock Ledger Protection
        |--------------------------------------------------------------------------
        */

        if (
            DB::table(
                'stock_ledgers'
            )
            ->where(
                'product_id',
                $product->id
            )
            ->exists()
        ) {

            return AppResponse::error(
                'This product has stock transaction history and cannot be deleted. Deactivate it instead.'
            );
        }


        /*
        |--------------------------------------------------------------------------
        | Purchase Protection
        |--------------------------------------------------------------------------
        */

        if (
            DB::table(
                'purchase_items'
            )
            ->where(
                'product_id',
                $product->id
            )
            ->exists()
        ) {

            return AppResponse::error(
                'This product has purchase history and cannot be deleted. Deactivate it instead.'
            );
        }


        /*
        |--------------------------------------------------------------------------
        | Sales Protection
        |--------------------------------------------------------------------------
        */

        if (
            DB::table(
                'sale_items'
            )
            ->where(
                'product_id',
                $product->id
            )
            ->exists()
        ) {

            return $this->deleteProtectedResponse(
                'This product has sales history and cannot be deleted. Deactivate it instead.'
            );
        }


        $image =
            $product->image;


        try {

            $product->delete();
        } catch (
            QueryException $exception
        ) {

            report(
                $exception
            );


            return AppResponse::error(
                'This product is being used by another transaction and cannot be deleted.'
            );
        }


        if (
            $image
        ) {

            Storage::disk(
                'public'
            )->delete(
                $image
            );
        }


        return AppResponse::successRoute(
            'products.index',
            'Product deleted successfully.'
        );
    }


    /*
    |--------------------------------------------------------------------------
    | Product Search API
    |--------------------------------------------------------------------------
    |
    | Used by:
    |
    | Purchase
    | Sales
    | Quotation
    | Stock Adjustment
    | Stock Transfer
    |
    */

    public function search(
        Request $request
    ): JsonResponse {

        $user =
            $request->user();


        abort_unless(
            $user
                &&
                (
                    $user->is_super_user
                    ||
                    $user->hasRole(
                        'Company Admin'
                    )
                    ||
                    $user->can(
                        'product.view'
                    )
                    ||
                    $user->can(
                        'purchase.create'
                    )
                    ||
                    $user->can(
                        'purchase.edit'
                    )
                    ||
                    $user->can(
                        'sales.create'
                    )
                    ||
                    $user->can(
                        'sales.edit'
                    )
                    ||
                    $user->can(
                        'quotation.create'
                    )
                    ||
                    $user->can(
                        'quotation.edit'
                    )
                    ||
                    $user->can(
                        'stock-adjustment.create'
                    )
                ),
            403
        );


        [
            $companyId,
            $storeId,
        ] = $this->context();


        $search =
            trim(
                (string) $request->input(
                    'search',
                    ''
                )
            );


        if (
            mb_strlen(
                $search
            ) < 1
        ) {

            return response()->json(
                []
            );
        }


        $products =
            Product::query()

            ->forContext(
                $companyId,
                $storeId
            )

            ->where(
                'status',
                true
            )

            ->where(
                function (
                    Builder $query
                ) use (
                    $search
                ) {

                    $query
                        ->where(
                            'product_code',
                            'like',
                            "%{$search}%"
                        )

                        ->orWhere(
                            'barcode',
                            'like',
                            "%{$search}%"
                        )

                        ->orWhere(
                            'product_name',
                            'like',
                            "%{$search}%"
                        )

                        ->orWhere(
                            'part_number',
                            'like',
                            "%{$search}%"
                        )

                        ->orWhere(
                            'manufacturer',
                            'like',
                            "%{$search}%"
                        );
                }
            )

            ->with([
                'unit:id,unit_name,short_name',
                'brand:id,brand_name',
                'category:id,name',
            ])

            ->orderBy(
                'product_name'
            )

            ->limit(
                20
            )

            ->get();


        $result =
            $products
            ->map(
                function (
                    Product $product
                ) use (
                    $companyId,
                    $storeId
                ) {

                    $stock =
                        $this->stockSummary(
                            $product,
                            $companyId,
                            $storeId
                        );


                    return [

                        'id' =>
                        $product->id,

                        'product_code' =>
                        $product->product_code,

                        'barcode' =>
                        $product->barcode,

                        'product_name' =>
                        $product->product_name,

                        'part_number' =>
                        $product->part_number,

                        'manufacturer' =>
                        $product->manufacturer,

                        'hsn_code' =>
                        $product->hsn_code,

                        'gst_percent' =>
                        (float) $product->gst_percent,

                        /*
                            |--------------------------------------------------------------------------
                            | Pricing
                            |--------------------------------------------------------------------------
                            */

                        'purchase_price' =>
                        (float) $product->purchase_price,

                        'selling_price' =>
                        (float) $product->selling_price,

                        'wholesale_price' =>
                        (float) $product->wholesale_price,

                        'mechanic_price' =>
                        (float) $product->mechanic_price,

                        'mrp' =>
                        (float) $product->mrp,

                        /*
                            |--------------------------------------------------------------------------
                            | MRP Discounts
                            |--------------------------------------------------------------------------
                            */

                        'retail_discount' =>
                        $this->discountData(
                            (float) $product->mrp,
                            (float) $product->selling_price
                        ),

                        'wholesale_discount' =>
                        $this->discountData(
                            (float) $product->mrp,
                            (float) (
                                $product->wholesale_price > 0
                                ? $product->wholesale_price
                                : $product->selling_price
                            )
                        ),

                        'mechanic_discount' =>
                        $product->mechanic_price > 0
                            ? $this->discountData(
                                (float) $product->mrp,
                                (float) $product->mechanic_price
                            )
                            : $this->discountData(
                                (float) $product->mrp,
                                (float) $product->selling_price
                            ),

                        /*
                            |--------------------------------------------------------------------------
                            | Stock
                            |--------------------------------------------------------------------------
                            */

                        'current_stock' =>
                        $stock['total'],

                        'shop_stock' =>
                        $stock['shop'],

                        'godown_stock' =>
                        $stock['godown'],

                        'minimum_stock' =>
                        (float) $product->minimum_stock,

                        /*
                            |--------------------------------------------------------------------------
                            | Masters
                            |--------------------------------------------------------------------------
                            */

                        'unit' =>
                        $product->unit,

                        'brand' =>
                        $product->brand,

                        'category' =>
                        $product->category,
                    ];
                }
            );


        return response()->json(
            $result
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Categories
    |--------------------------------------------------------------------------
    */

    private function validateProduct(
        Request $request,
        int $companyId,
        int $storeId,
        ?Product $product = null
    ): array {
        return $request->validate(
            $this->productService->rules(
                $companyId,
                $storeId,
                $product,
                $request->all()
            )
        );
    }

    private function categories(
        int $companyId,
        int $storeId,
        bool $includeInactive = false
    ) {

        return Category::query()

            ->where(
                'company_id',
                $companyId
            )

            ->where(
                'store_id',
                $storeId
            )

            ->when(
                !$includeInactive,
                fn(
                    Builder $query
                ) =>
                $query->where(
                    'status',
                    true
                )
            )

            ->orderBy(
                'name'
            )

            ->get([
                'id',
                'name',
                'status',
            ]);
    }


    /*
    |--------------------------------------------------------------------------
    | Brands
    |--------------------------------------------------------------------------
    */

    private function brands(
        int $companyId,
        int $storeId,
        bool $includeInactive = false
    ) {

        return Brand::query()

            ->where(
                'company_id',
                $companyId
            )

            ->where(
                'store_id',
                $storeId
            )

            ->when(
                !$includeInactive,
                fn(
                    Builder $query
                ) =>
                $query->where(
                    'status',
                    true
                )
            )

            ->orderBy(
                'brand_name'
            )

            ->get([
                'id',
                'brand_name',
                'status',
            ]);
    }


    /*
    |--------------------------------------------------------------------------
    | Units
    |--------------------------------------------------------------------------
    */

    private function units(
        int $companyId,
        int $storeId,
        bool $includeInactive = false
    ) {

        return Unit::query()

            ->where(
                'company_id',
                $companyId
            )

            ->where(
                'store_id',
                $storeId
            )

            ->when(
                !$includeInactive,
                fn(
                    Builder $query
                ) =>
                $query->where(
                    'status',
                    true
                )
            )

            ->orderBy(
                'unit_name'
            )

            ->get([
                'id',
                'unit_name',
                'short_name',
                'is_system_unit',
                'status',
            ]);
    }


    /*
    |--------------------------------------------------------------------------
    | Suppliers
    |--------------------------------------------------------------------------
    */

    private function suppliers(
        int $companyId,
        int $storeId,
        bool $includeInactive = false
    ) {

        return Supplier::query()

            ->where(
                'company_id',
                $companyId
            )

            ->whereHas(
                'stores',
                fn(
                    Builder $query
                ) =>
                $query->where(
                    'stores.id',
                    $storeId
                )
            )

            ->when(
                !$includeInactive,
                fn(
                    Builder $query
                ) =>
                $query->where(
                    'status',
                    true
                )
            )

            ->orderBy(
                'supplier_name'
            )

            ->get([
                'id',
                'supplier_name',
                'status',
            ]);
    }


    /*
    |--------------------------------------------------------------------------
    | Godowns
    |--------------------------------------------------------------------------
    */

    private function godowns(
        int $companyId,
        int $storeId,
        bool $includeInactive = false
    ) {
        return Godown::query()
            ->where(
                'company_id',
                $companyId
            )
            ->where(
                'store_id',
                $storeId
            )
            ->when(
                !$includeInactive,
                fn(
                    Builder $query
                ) =>
                $query->where(
                    'status',
                    true
                )
            )
            ->orderBy(
                'godown_name'
            )
            ->get([
                'id',
                'godown_name',
                'godown_code',
                'status',
            ]);
    }


    /*
    |--------------------------------------------------------------------------
    | Product Data
    |--------------------------------------------------------------------------
    */

    private function productData(
        Product $product,
        array $stock,
        bool $full = false
    ): array {

        $data = [

            'id' =>
            $product->id,

            'product_code' =>
            $product->product_code,

            'barcode' =>
            $product->barcode,

            'product_name' =>
            $product->product_name,

            'part_number' =>
            $product->part_number,

            'manufacturer' =>
            $product->manufacturer,

            'rack_location' =>
            $product->rack_location,

            'hsn_code' =>
            $product->hsn_code,

            'gst_percent' =>
            (float) $product->gst_percent,

            /*
            |--------------------------------------------------------------------------
            | Pricing
            |--------------------------------------------------------------------------
            */

            'purchase_price' =>
            (float) $product->purchase_price,

            'selling_price' =>
            (float) $product->selling_price,

            'wholesale_price' =>
            (float) $product->wholesale_price,

            'mechanic_price' =>
            (float) $product->mechanic_price,

            'mrp' =>
            (float) $product->mrp,

            /*
            |--------------------------------------------------------------------------
            | Price Discounts
            |--------------------------------------------------------------------------
            */

            'retail_discount' =>
            $this->discountData(
                (float) $product->mrp,
                (float) $product->selling_price
            ),

            'wholesale_discount' =>
            $this->discountData(
                (float) $product->mrp,
                (float) (
                    $product->wholesale_price > 0
                    ? $product->wholesale_price
                    : $product->selling_price
                )
            ),

            'mechanic_discount' =>
            $this->discountData(
                (float) $product->mrp,
                (float) (
                    $product->mechanic_price > 0
                    ? $product->mechanic_price
                    : $product->selling_price
                )
            ),

            /*
            |--------------------------------------------------------------------------
            | Stock
            |--------------------------------------------------------------------------
            */

            'opening_stock' =>
            (float) $product->opening_stock,

            'current_stock' =>
            $stock['total'],

            'shop_stock' =>
            $stock['shop'],

            'godown_stock' =>
            $stock['godown'],

            'minimum_stock' =>
            (float) $product->minimum_stock,

            'maximum_stock' =>
            $product->maximum_stock !== null
                ? (float) $product->maximum_stock
                : null,

            'is_low_stock' =>
            $stock['total'] > 0
                &&
                (float) $product->minimum_stock > 0
                &&
                $stock['total']
                <=
                (float) $product->minimum_stock,

            'is_out_of_stock' =>
            $stock['total'] <= 0,

            /*
            |--------------------------------------------------------------------------
            | Masters
            |--------------------------------------------------------------------------
            */

            'category' =>
            $product->category,

            'brand' =>
            $product->brand,

            'unit' =>
            $product->unit,

            'supplier' =>
            $product->supplier,

            'image' =>
            $product->image,

            'status' =>
            (bool) $product->status,

            'created_at' =>
            $product->created_at
                ?->toISOString(),

            'updated_at' =>
            $product->updated_at
                ?->toISOString(),
        ];


        if (
            $full
        ) {

            $data['description'] =
                $product->description;


            $data['locations'] =
                $stock['locations'];
        }


        return $data;
    }


    /*
    |--------------------------------------------------------------------------
    | Stock Summary
    |--------------------------------------------------------------------------
    |
    | Latest StockLedger balance for:
    |
    | product + shop
    | product + each godown
    |
    */

    private function stockSummary(
        Product $product,
        int $companyId,
        int $storeId
    ): array {

        $latestLedgerIds =
            StockLedger::query()

            ->selectRaw(
                'MAX(id) AS id'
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
                'product_id',
                $product->id
            )

            ->groupBy(
                'godown_id'
            );


        $ledgers =
            StockLedger::query()

            ->whereIn(
                'id',
                $latestLedgerIds
            )

            ->with(
                'godown:id,godown_name,godown_code'
            )

            ->get();


        $shop =
            0.0;


        $godown =
            0.0;


        $locations =
            [];


        foreach (
            $ledgers as $ledger
        ) {

            $quantity =
                (float) $ledger->balance_qty;


            if (
                $ledger->godown_id === null
            ) {

                $shop =
                    $quantity;


                $locations[] = [

                    'godown_id' =>
                    null,

                    'location_type' =>
                    'shop',

                    'name' =>
                    'Shop',

                    'code' =>
                    null,

                    'quantity' =>
                    $quantity,
                ];


                continue;
            }


            $godown +=
                $quantity;


            $locations[] = [

                'godown_id' =>
                $ledger->godown_id,

                'location_type' =>
                'godown',

                'name' =>
                $ledger->godown?->godown_name
                    ?? 'Godown',

                'code' =>
                $ledger->godown?->godown_code,

                'quantity' =>
                $quantity,
            ];
        }


        return [

            'shop' =>
            round(
                $shop,
                3
            ),

            'godown' =>
            round(
                $godown,
                3
            ),

            'total' =>
            round(
                $shop
                    +
                    $godown,
                3
            ),

            'locations' =>
            $locations,
        ];
    }


    /*
    |--------------------------------------------------------------------------
    | Discount
    |--------------------------------------------------------------------------
    */

    private function discountData(
        float $mrp,
        float $price
    ): array {

        if (
            $mrp <= 0
        ) {

            return [

                'amount' =>
                0,

                'percent' =>
                0,
            ];
        }


        $amount =
            max(
                0,
                $mrp - $price
            );


        return [

            'amount' =>
            round(
                $amount,
                2
            ),

            'percent' =>
            round(
                (
                    $amount
                    /
                    $mrp
                ) * 100,
                2
            ),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Product Isolation
    |--------------------------------------------------------------------------
    */

    private function ensureProductAvailable(
        Product $product
    ): void {

        [
            $companyId,
            $storeId,
        ] = $this->context();


        abort_unless(
            (int) $product->company_id
                ===
                $companyId
                &&
                (int) $product->store_id
                ===
                $storeId,
            404
        );
    }


    /*
    |--------------------------------------------------------------------------
    | Business Context
    |--------------------------------------------------------------------------
    */

    private function context(): array
    {
        $companyId =
            (int) session(
                'active_company_id'
            );


        $storeId =
            (int) session(
                'active_store_id'
            );


        if (
            !$companyId
            ||
            !$storeId
        ) {

            abort(
                403,
                'No active company or branch is selected.'
            );
        }


        $valid =
            Store::query()

            ->whereKey(
                $storeId
            )

            ->where(
                'company_id',
                $companyId
            )

            ->where(
                'status',
                true
            )

            ->exists();


        if (
            !$valid
        ) {

            abort(
                403,
                'The active branch is unavailable or inactive.'
            );
        }


        return [
            $companyId,
            $storeId,
        ];
    }


    /*
    |--------------------------------------------------------------------------
    | Nullable String
    |--------------------------------------------------------------------------
    */

    private function nullableString(
        mixed $value
    ): ?string {

        if (
            !is_string(
                $value
            )
        ) {

            return null;
        }


        $value =
            trim(
                $value
            );


        return $value !== ''
            ? $value
            : null;
    }


    /*
    |--------------------------------------------------------------------------
    | Duplicate Exception
    |--------------------------------------------------------------------------
    */

    private function isDuplicateException(
        QueryException $exception
    ): bool {

        return (
            (string) $exception->getCode()
            ===
            '23000'
        );
    }


    /*
    |--------------------------------------------------------------------------
    | Delete Protection Response
    |--------------------------------------------------------------------------
    */

    private function deleteProtectedResponse(
        string $message
    ) {

        return AppResponse::error(
            $message
        );
    }
}
