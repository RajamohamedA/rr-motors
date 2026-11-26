<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\CustomerLedgerEntry;
use App\Models\CustomerPayment;
use App\Models\Sales;
use App\Models\Store;
use App\Services\GstLookupService;
use App\Services\CustomerLedgerService;
use App\Services\Customers\CustomerService;
use App\Support\AppResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class CustomerController extends Controller implements HasMiddleware
{
    public function __construct(
        private readonly CustomerService $customerService
    ) {}

    /*
    |--------------------------------------------------------------------------
    | Controller Permission Middleware
    |--------------------------------------------------------------------------
    */

    public static function middleware(): array
    {
        return [

            new Middleware(
                'permission:customer.view',
                only: [
                    'index',
                    'duplicateLookup',
                ]
            ),

            new Middleware(
                'permission:customer.show',
                only: [
                    'show',
                ]
            ),

            new Middleware(
                'permission:customer.create',
                only: [
                    'create',
                    'store',
                    'attachExisting',
                ]
            ),

            new Middleware(
                'permission:customer.create|customer.edit',
                only: [
                    'gstLookup',
                ]
            ),

            new Middleware(
                'permission:customer.edit',
                only: [
                    'edit',
                    'update',
                    'toggleStatus',
                ]
            ),

            new Middleware(
                'permission:customer.delete',
                only: [
                    'removeFromBranch',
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
                $request
                    ->string('search')
                    ->toString()
            );


        $status =
            $request->input(
                'status'
            );


        $type =
            trim(
                $request
                    ->string('type')
                    ->toString()
            );


        $customers =
            Customer::query()

            ->where(
                'company_id',
                $companyId
            )

            ->whereHas(
                'stores',
                fn($query) =>
                $query->where(
                    'stores.id',
                    $storeId
                )
            )

            ->addSelect([
                'current_balance' => CustomerLedgerEntry::query()
                    ->selectRaw('COALESCE(SUM(debit - credit), 0)')
                    ->whereColumn('customer_id', 'customers.id')
                    ->where('company_id', $companyId)
                    ->where('store_id', $storeId),
            ])

            ->withCount(
                'stores'
            )

            ->when(
                $search !== '',
                function (
                    $query
                ) use (
                    $search
                ) {

                    $query->where(
                        function (
                            $q
                        ) use (
                            $search
                        ) {

                            $q->where(
                                'customer_name',
                                'like',
                                "%{$search}%"
                            )

                                ->orWhere(
                                    'customer_code',
                                    'like',
                                    "%{$search}%"
                                )

                                ->orWhere(
                                    'mobile',
                                    'like',
                                    "%{$search}%"
                                )

                                ->orWhere(
                                    'email',
                                    'like',
                                    "%{$search}%"
                                )

                                ->orWhere(
                                    'gst_number',
                                    'like',
                                    "%{$search}%"
                                );
                        }
                    );
                }
            )

            ->when(
                $status !== null &&
                    $status !== '',
                fn($query) =>
                $query->where(
                    'status',
                    (bool) ((int) $status)
                )
            )

            ->when(
                $type !== '',
                fn($query) =>
                $query->where(
                    'customer_type',
                    $type
                )
            )

            ->orderByDesc(
                'is_system_customer'
            )

            ->orderBy(
                'customer_name'
            )

            ->paginate(
                15
            )

            ->withQueryString();


        $customers->through(
            fn(
                Customer $customer
            ) => [

                'id' =>
                $customer->id,

                'customer_code' =>
                $customer->customer_code,

                'customer_name' =>
                $customer->customer_name,

                'customer_type' =>
                $customer->customer_type,

                'is_system_customer' =>
                (bool) $customer->is_system_customer,

                'mobile' =>
                $customer->mobile,

                'email' =>
                $customer->email,

                'gst_number' =>
                $customer->gst_number,

                'city' =>
                $customer->city,

                'state' =>
                $customer->state,

                'credit_limit' =>
                (float) $customer->credit_limit,

                'credit_days' =>
                (int) $customer->credit_days,

                'current_balance' =>
                round((float) $customer->current_balance, 2),

                'due_amount' =>
                max(0, round((float) $customer->current_balance, 2)),

                'advance_amount' =>
                max(0, -round((float) $customer->current_balance, 2)),

                'status' =>
                (bool) $customer->status,

                'stores_count' =>
                $customer->stores_count,
            ]
        );


        $summaryBase =
            Customer::query()

            ->where(
                'company_id',
                $companyId
            )

            ->whereHas(
                'stores',
                fn($query) =>
                $query->where(
                    'stores.id',
                    $storeId
                )
            );


        $summary = [

            'total' => (clone $summaryBase)
                ->count(),

            'active' => (clone $summaryBase)
                ->where(
                    'status',
                    true
                )
                ->count(),

            'inactive' => (clone $summaryBase)
                ->where(
                    'status',
                    false
                )
                ->count(),

            'credit_customers' => (clone $summaryBase)
                ->where(
                    'credit_limit',
                    '>',
                    0
                )
                ->count(),
        ];


        return Inertia::render(
            'Customers/Index',
            [

                'customers' =>
                $customers,

                'summary' =>
                $summary,

                'filters' => [

                    'search' =>
                    $search,

                    'status' =>
                    $status,

                    'type' =>
                    $type,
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
        return Inertia::render(
            'Customers/Create'
        );
    }


    /*
    |--------------------------------------------------------------------------
    | Store
    |--------------------------------------------------------------------------
    */

    public function store(
        Request $request,
        CustomerLedgerService $customerLedgerService
    ): RedirectResponse {

        [
            $companyId,
            $storeId,
        ] = $this->context();


        $validated =
            $this->customerService->normalizeCustomerData(
                $this->validateCustomer(
                    $request
                )
            );


        /*
        |--------------------------------------------------------------------------
        | Duplicate Detection
        |--------------------------------------------------------------------------
        */

        $duplicate =
            $this->customerService->findDuplicate(
                companyId: $companyId,

                gstNumber: $validated['gst_number']
                    ?? null,

                mobile: $validated['mobile']
                    ?? null,

                email: $validated['email']
                    ?? null
            );


        if (
            $duplicate
        ) {

            /*
            |--------------------------------------------------------------------------
            | Already In Current Branch
            |--------------------------------------------------------------------------
            */

            if (
                $duplicate
                ->stores()
                ->where(
                    'stores.id',
                    $storeId
                )
                ->exists()
            ) {

                return AppResponse::warning(
                    "Customer {$duplicate->customer_name} already exists in this branch."
                );
            }


            /*
            |--------------------------------------------------------------------------
            | Exists Elsewhere In Company
            |--------------------------------------------------------------------------
            */

            return redirect()

                ->route(
                    'customers.create'
                )

                ->withInput()

                ->with(
                    'duplicate_customer',
                    [

                        'id' =>
                        $duplicate->id,

                        'customer_code' =>
                        $duplicate->customer_code,

                        'customer_name' =>
                        $duplicate->customer_name,

                        'mobile' =>
                        $duplicate->mobile,

                        'email' =>
                        $duplicate->email,

                        'gst_number' =>
                        $duplicate->gst_number,

                        'city' =>
                        $duplicate->city,

                        'state' =>
                        $duplicate->state,

                        'message' =>
                        'This customer already exists in another branch of this company.',
                    ]
                )

                ->with(
                    'app_message',
                    [

                        'id' =>
                        uniqid(
                            'msg_',
                            true
                        ),

                        'type' =>
                        'warning',

                        'message' =>
                        'Matching customer found. Add the existing customer to this branch instead of creating a duplicate.',
                    ]
                );
        }


        /*
        |--------------------------------------------------------------------------
        | Create
        |--------------------------------------------------------------------------
        */

        $customer =
            $this->customerService->create(
                $validated,
                $companyId,
                $storeId,
                auth()->id()
            );


        return AppResponse::successRoute(
            'customers.show',
            'Customer created successfully.',
            $customer
        );
    }


    /*
    |--------------------------------------------------------------------------
    | Show
    |--------------------------------------------------------------------------
    */

    public function show(
        Request $request,
        Customer $customer
    ): Response {

        [
            $companyId,
            $storeId,
        ] = $this->context();


        $this->ensureCustomerAvailable(
            $customer,
            $companyId,
            $storeId
        );


        $customer->load([
            'stores:id,company_id,store_name,store_code,status',
        ]);


        /*
        |--------------------------------------------------------------------------
        | Sales - 15 Per Page
        |--------------------------------------------------------------------------
        */

        $sales =
            Sales::query()
            ->where(
                'company_id',
                $companyId
            )
            ->where(
                'store_id',
                $storeId
            )
            ->where(
                'customer_id',
                $customer->id
            )
            ->orderByDesc(
                'invoice_date'
            )
            ->orderByDesc(
                'id'
            )
            ->paginate(
                15,
                [
                    'id',
                    'store_id',
                    'invoice_no',
                    'invoice_date',
                    'grand_total',
                    'advance_used',
                    'paid_amount',
                    'balance_amount',
                    'status',
                ],
                'sales_page'
            )
            ->withQueryString();


        $sales->through(
            fn(
                Sales $sale
            ) => [
                'id' =>
                $sale->id,

                'invoice_no' =>
                $sale->invoice_no,

                'invoice_date' =>
                $sale->invoice_date,

                'grand_total' =>
                (float) $sale->grand_total,

                'advance_used' =>
                (float) $sale->advance_used,

                'direct_paid_amount' =>
                (float) $sale->direct_paid_amount,

                'paid_amount' =>
                (float) $sale->paid_amount,

                'balance_amount' =>
                (float) $sale->balance_amount,

                'status' =>
                $sale->status,
            ]
        );


        /*
        |--------------------------------------------------------------------------
        | Customer Payments - 15 Per Page
        |--------------------------------------------------------------------------
        */

        $payments =
            CustomerPayment::query()
            ->where(
                'company_id',
                $companyId
            )
            ->when(
                Schema::hasColumn(
                    'customer_payments',
                    'store_id'
                ),
                fn($query) =>
                $query->where(
                    'store_id',
                    $storeId
                )
            )
            ->where(
                'customer_id',
                $customer->id
            )
            ->orderByDesc(
                $this->paymentDateColumn()
            )
            ->orderByDesc(
                'id'
            )
            ->paginate(
                15,
                ['*'],
                'payments_page'
            )
            ->withQueryString();


        $payments->through(
            fn(
                CustomerPayment $payment
            ) =>
            $this->paymentData(
                $payment
            )
        );


        /*
        |--------------------------------------------------------------------------
        | Combined Ledger / Transactions - 15 Per Page
        |--------------------------------------------------------------------------
        */

        $transactions =
            $this->customerTransactions(
                customer: $customer,

                companyId: $companyId,

                storeId: $storeId
            );


        /*
        |--------------------------------------------------------------------------
        | Account Summary
        |--------------------------------------------------------------------------
        */

        $totalSales =
            (float) Sales::query()
                ->where(
                    'company_id',
                    $companyId
                )
                ->where(
                    'store_id',
                    $storeId
                )
                ->where(
                    'customer_id',
                    $customer->id
                )
                ->where('status', Sales::STATUS_COMPLETED)
                ->sum(
                    'grand_total'
                );


        $salesPaid =
            (float) Sales::query()
                ->where(
                    'company_id',
                    $companyId
                )
                ->where(
                    'store_id',
                    $storeId
                )
                ->where(
                    'customer_id',
                    $customer->id
                )
                ->where('status', Sales::STATUS_COMPLETED)
                ->sum(
                    'paid_amount'
                );


        $separatePayments =
            $this->totalCustomerPayments(
                companyId: $companyId,

                customerId: $customer->id,

                storeId: $storeId
            );


        $openingBalance =
            (float) $customer->opening_balance;


        $openingDebit =
            $customer->balance_type === 'Dr'
            ? $openingBalance
            : 0;


        $openingCredit =
            $customer->balance_type === 'Cr'
            ? $openingBalance
            : 0;


        $currentBalance = round(
            (float) CustomerLedgerEntry::query()
                ->forContext($companyId, $storeId)
                ->forCustomer($customer->id)
                ->selectRaw(
                    'COALESCE(SUM(debit - credit), 0) AS balance'
                )
                ->value('balance'),
            2
        );

        $dueAmount = max(0, $currentBalance);
        $advanceAmount = max(0, -$currentBalance);


        $creditLimit =
            (float) $customer->credit_limit;


        $availableCredit =
            $creditLimit > 0
            ? max(
                0,
                $creditLimit - $dueAmount
            )
            : 0;


        $lastSale =
            Sales::query()
            ->where(
                'company_id',
                $companyId
            )
            ->where(
                'store_id',
                $storeId
            )
            ->where(
                'customer_id',
                $customer->id
            )
            ->where('status', Sales::STATUS_COMPLETED)
            ->latest(
                'invoice_date'
            )
            ->first([
                'id',
                'invoice_no',
                'invoice_date',
                'grand_total',
            ]);


        $lastPayment =
            CustomerPayment::query()
            ->where(
                'company_id',
                $companyId
            )
            ->when(
                Schema::hasColumn(
                    'customer_payments',
                    'store_id'
                ),
                fn($query) =>
                $query->where(
                    'store_id',
                    $storeId
                )
            )
            ->where(
                'customer_id',
                $customer->id
            )
            ->orderByDesc(
                $this->paymentDateColumn()
            )
            ->first();


        return Inertia::render(
            'Customers/Show',
            [
                'customer' =>
                $this->customerData(
                    $customer
                ),

                'account_summary' => [
                    'company_id' =>
                    $companyId,

                    'store_id' =>
                    $storeId,

                    'store_name' =>
                    session(
                        'active_store_name'
                    ),

                    'opening_balance' =>
                    $openingBalance,

                    'balance_type' =>
                    $customer->balance_type,

                    'current_balance' =>
                    $currentBalance,

                    'due_amount' =>
                    $dueAmount,

                    'advance_amount' =>
                    $advanceAmount,

                    'credit_limit' =>
                    $creditLimit,

                    'available_credit' =>
                    $availableCredit,

                    'credit_days' =>
                    (int) $customer->credit_days,

                    'total_sales' =>
                    $totalSales,

                    'sales_paid' =>
                    $salesPaid,

                    'separate_payments' =>
                    $separatePayments,

                    'last_sale' =>
                    $lastSale
                        ? [
                            'id' =>
                            $lastSale->id,

                            'invoice_no' =>
                            $lastSale->invoice_no,

                            'date' =>
                            $lastSale->invoice_date,

                            'amount' =>
                            (float) $lastSale->grand_total,
                        ]
                        : null,

                    'last_payment' =>
                    $lastPayment
                        ? $this->paymentData(
                            $lastPayment
                        )
                        : null,
                ],

                'transactions' =>
                $transactions,

                'sales' =>
                $sales,

                'payments' =>
                $payments,
            ]
        );
    }


    /*
    |--------------------------------------------------------------------------
    | Edit
    |--------------------------------------------------------------------------
    */

    public function edit(
        Customer $customer
    ): Response {

        [
            $companyId,
            $storeId,
        ] = $this->context();


        $this->ensureCustomerAvailable(
            $customer,
            $companyId,
            $storeId
        );


        if (
            $customer->is_system_customer
        ) {

            abort(
                403,
                'System customers cannot be edited.'
            );
        }


        $customer->load([
            'stores:id,company_id,store_name,store_code,status',
        ]);


        return Inertia::render(
            'Customers/Edit',
            [

                'customer' =>
                $this->customerData(
                    $customer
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
        Customer $customer,
        CustomerLedgerService $customerLedgerService
    ): RedirectResponse {

        [
            $companyId,
            $storeId,
        ] = $this->context();


        $this->ensureCustomerAvailable(
            $customer,
            $companyId,
            $storeId
        );


        if (
            $customer->is_system_customer
        ) {

            return AppResponse::error(
                'System customers cannot be modified.'
            );
        }


        $validated =
            $this->customerService->normalizeCustomerData(
                $this->validateCustomer(
                    $request,
                    $customer->id
                )
            );


        $duplicate =
            $this->customerService->findDuplicate(
                companyId: $companyId,

                gstNumber: $validated['gst_number']
                    ?? null,

                mobile: $validated['mobile']
                    ?? null,

                email: $validated['email']
                    ?? null,

                ignoreCustomerId: $customer->id
            );


        if (
            $duplicate
        ) {

            return AppResponse::warning(
                "Another customer already uses the same GST, mobile or email: {$duplicate->customer_name}."
            );
        }


        $this->customerService->update(
            $customer,
            $validated,
            $companyId,
            $storeId,
            auth()->id()
        );


        return AppResponse::successRoute(
            'customers.show',
            'Customer updated successfully.',
            $customer
        );
    }


    /*
    |--------------------------------------------------------------------------
    | Attach Existing Customer To Current Branch
    |--------------------------------------------------------------------------
    */

    public function attachExisting(
        Customer $customer
    ): RedirectResponse {

        [
            $companyId,
            $storeId,
        ] = $this->context();


        abort_unless(
            (int) $customer->company_id ===
                $companyId,
            404
        );


        if (
            !$customer->status
        ) {

            return AppResponse::error(
                'Inactive customers cannot be added to this branch.'
            );
        }


        $customer
            ->stores()
            ->syncWithoutDetaching([
                $storeId,
            ]);


        return AppResponse::successRoute(
            'customers.show',
            'Customer added to this branch successfully.',
            $customer
        );
    }


    /*
    |--------------------------------------------------------------------------
    | Remove From Current Branch
    |--------------------------------------------------------------------------
    */

    public function removeFromBranch(
        Customer $customer
    ): RedirectResponse {

        [
            $companyId,
            $storeId,
        ] = $this->context();


        $this->ensureCustomerAvailable(
            $customer,
            $companyId,
            $storeId
        );


        if (
            $customer->is_system_customer
        ) {

            return AppResponse::error(
                'The Walk-in Customer cannot be removed from a branch.'
            );
        }


        $customer
            ->stores()
            ->detach(
                $storeId
            );


        return AppResponse::successRoute(
            'customers.index',
            'Customer removed from this branch.'
        );
    }


    /*
    |--------------------------------------------------------------------------
    | Destroy
    |--------------------------------------------------------------------------
    */

    public function destroy(
        Customer $customer
    ): RedirectResponse {

        [
            $companyId,
            $storeId,
        ] = $this->context();


        $this->ensureCustomerAvailable(
            $customer,
            $companyId,
            $storeId
        );


        if (
            $customer->is_system_customer
        ) {

            return AppResponse::error(
                'System customers cannot be deleted.'
            );
        }


        /*
        |--------------------------------------------------------------------------
        | Transaction Protection
        |--------------------------------------------------------------------------
        */

        if (
            $customer->sales()
            ->exists()
            ||
            $customer->payments()
            ->exists()
            ||
            $customer->quotations()
            ->exists()
        ) {

            return AppResponse::error(
                'This customer has transactions and cannot be permanently deleted. Remove the customer from this branch instead.'
            );
        }


        DB::transaction(
            function () use (
                $customer
            ) {

                $customer
                    ->stores()
                    ->detach();


                $customer->delete();
            }
        );


        return AppResponse::successRoute(
            'customers.index',
            'Customer deleted successfully.'
        );
    }


    /*
    |--------------------------------------------------------------------------
    | Duplicate Lookup
    |--------------------------------------------------------------------------
    |
    | Called by React while entering customer details.
    |
    */

    public function duplicateLookup(
        Request $request
    ) {

        [
            $companyId,
            $storeId,
        ] = $this->context();


        $validated =
            $request->validate([

                'gst_number' => [
                    'nullable',
                    'string',
                    'max:15',
                ],

                'mobile' => [
                    'nullable',
                    'string',
                    'max:20',
                ],

                'email' => [
                    'nullable',
                    'email',
                    'max:255',
                ],
            ]);


        $customer =
            $this->customerService->findDuplicate(
                companyId: $companyId,

                gstNumber: $validated['gst_number']
                    ?? null,

                mobile: $validated['mobile']
                    ?? null,

                email: $validated['email']
                    ?? null
            );


        if (
            !$customer
        ) {

            return response()->json([

                'found' =>
                false,
            ]);
        }


        $alreadyInBranch =
            $customer
            ->stores()
            ->where(
                'stores.id',
                $storeId
            )
            ->exists();


        return response()->json([

            'found' =>
            true,

            'already_in_branch' =>
            $alreadyInBranch,

            'customer' => [

                'id' =>
                $customer->id,

                'customer_code' =>
                $customer->customer_code,

                'customer_name' =>
                $customer->customer_name,

                'mobile' =>
                $customer->mobile,

                'email' =>
                $customer->email,

                'gst_number' =>
                $customer->gst_number,

                'city' =>
                $customer->city,

                'state' =>
                $customer->state,
            ],
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | GST Lookup
    |--------------------------------------------------------------------------
    |
    | The controller does NOT know which GST API provider is being used.
    |
    | GstLookupService handles the provider implementation.
    |
    */

    public function gstLookup(
        Request $request,
        GstLookupService $gstLookupService
    ) {

        $request->validate([

            'gst_number' => [
                'required',
                'string',
                'size:15',
                'regex:/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/',
            ],
        ]);


        $gstNumber =
            strtoupper(
                trim(
                    $request->gst_number
                )
            );


        try {

            $result =
                $gstLookupService->lookup(
                    $gstNumber
                );


            return response()->json([

                'success' =>
                true,

                'data' =>
                $result,
            ]);
        } catch (
            \Throwable $exception
        ) {

            report(
                $exception
            );


            return response()->json(
                [

                    'success' =>
                    false,

                    'message' =>
                    'GST details could not be fetched. You can continue entering the customer manually.',
                ],
                422
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Context
    |--------------------------------------------------------------------------
    */

    private function validateCustomer(
        Request $request,
        ?int $customerId = null
    ): array {
        [
            $companyId,
        ] = $this->context();

        return $request->validate(
            $this->customerService->rules(
                $companyId,
                $customerId
            )
        );
    }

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


        abort_if(
            !$companyId ||
                !$storeId,
            403,
            'Select an active company and branch before accessing customers.'
        );

        $validStore = Store::query()
            ->whereKey($storeId)
            ->where('company_id', $companyId)
            ->where('status', true)
            ->exists();

        abort_unless(
            $validStore,
            403,
            'The active branch is invalid or inactive.'
        );


        return [
            $companyId,
            $storeId,
        ];
    }


    /*
    |--------------------------------------------------------------------------
    | Customer Access
    |--------------------------------------------------------------------------
    */

    private function ensureCustomerAvailable(
        Customer $customer,
        int $companyId,
        int $storeId
    ): void {

        abort_unless(
            (int) $customer->company_id ===
                $companyId,
            404
        );


        abort_unless(
            $customer
                ->stores()
                ->where(
                    'stores.id',
                    $storeId
                )
                ->exists(),
            404
        );
    }


    /*
    |--------------------------------------------------------------------------
    | Customer Transactions
    |--------------------------------------------------------------------------
    */

    private function customerTransactions(
        Customer $customer,
        int $companyId,
        int $storeId
    ) {
        $transactions = CustomerLedgerEntry::query()
            ->forContext($companyId, $storeId)
            ->forCustomer($customer->id)
            ->orderByDesc('transaction_date')
            ->orderByDesc('id')
            ->paginate(
                15,
                ['*'],
                'transactions_page'
            )
            ->withQueryString();

        $transactions->through(function (
            CustomerLedgerEntry $entry
        ) use ($companyId, $storeId, $customer): array {
            $balanceAfter = (float) CustomerLedgerEntry::query()
                ->forContext($companyId, $storeId)
                ->forCustomer($customer->id)
                ->where(function ($query) use ($entry): void {
                    $query
                        ->whereDate(
                            'transaction_date',
                            '<',
                            $entry->transaction_date
                        )
                        ->orWhere(function ($sameDate) use ($entry): void {
                            $sameDate
                                ->whereDate(
                                    'transaction_date',
                                    $entry->transaction_date
                                )
                                ->where('id', '<=', $entry->id);
                        });
                })
                ->selectRaw(
                    'COALESCE(SUM(debit - credit), 0) AS balance'
                )
                ->value('balance');

            return [
                'id' => $entry->id,
                'date' => $entry->transaction_date,
                'type' => $entry->transaction_type,
                'reference' => $entry->reference_no,
                'reference_type' => $entry->reference_type,
                'reference_id' => $entry->reference_id,
                'debit' => (float) $entry->debit,
                'credit' => (float) $entry->credit,
                'is_reversal' => (bool) $entry->is_reversal,
                'remarks' => $entry->remarks,
                'page_balance' => round($balanceAfter, 2),
                'balance_type' => $balanceAfter < 0 ? 'Cr' : 'Dr',
            ];
        });

        return $transactions;
    }


    /*
    |--------------------------------------------------------------------------
    | Payment Schema Helpers
    |--------------------------------------------------------------------------
    |
    | These helpers make the Customer module compatible with the existing
    | customer_payments table even if the payment module uses amount,
    | paid_amount, payment_amount or similar naming.
    |
    */

    private function paymentAmountColumn(): string
    {
        foreach (
            [
                'amount',
                'payment_amount',
                'paid_amount',
            ] as $column
        ) {

            if (
                Schema::hasColumn(
                    'customer_payments',
                    $column
                )
            ) {

                return $column;
            }
        }


        return 'id';
    }


    private function paymentDateColumn(): string
    {
        foreach (
            [
                'payment_date',
                'date',
                'created_at',
            ] as $column
        ) {

            if (
                Schema::hasColumn(
                    'customer_payments',
                    $column
                )
            ) {

                return $column;
            }
        }


        return 'created_at';
    }


    private function paymentReferenceColumn(): string
    {
        foreach (
            [
                'receipt_no',
                'reference_no',
                'payment_no',
            ] as $column
        ) {

            if (
                Schema::hasColumn(
                    'customer_payments',
                    $column
                )
            ) {

                return $column;
            }
        }


        return 'id';
    }


    private function totalCustomerPayments(
        int $companyId,
        int $customerId,
        int $storeId
    ): float {

        $amountColumn =
            $this->paymentAmountColumn();


        if (
            $amountColumn === 'id'
        ) {

            return 0;
        }


        return (float)
        CustomerPayment::query()
            ->where(
                'company_id',
                $companyId
            )
            ->when(
                Schema::hasColumn(
                    'customer_payments',
                    'store_id'
                ),
                fn($query) =>
                $query->where(
                    'store_id',
                    $storeId
                )
            )
            ->where(
                'customer_id',
                $customerId
            )
            ->where(
                'status',
                CustomerPayment::STATUS_COMPLETED
            )
            ->sum(
                $amountColumn
            );
    }


    private function paymentData(
        CustomerPayment $payment
    ): array {

        $amountColumn =
            $this->paymentAmountColumn();


        $dateColumn =
            $this->paymentDateColumn();


        $referenceColumn =
            $this->paymentReferenceColumn();


        return [
            'id' =>
            $payment->id,

            'date' =>
            $payment->{$dateColumn},

            'reference_no' =>
            $payment->{$referenceColumn},

            'amount' =>
            $amountColumn === 'id'
                ? 0
                : (float) $payment->{$amountColumn},

            'payment_method' =>
            $payment->payment_method
                ?? $payment->payment_mode
                ?? null,

            'remarks' =>
            $payment->remarks
                ?? null,
        ];
    }


    /*
    |--------------------------------------------------------------------------
    | React Data
    |--------------------------------------------------------------------------
    */

    private function customerData(
        Customer $customer
    ): array {

        return [

            'id' =>
            $customer->id,

            'customer_code' =>
            $customer->customer_code,

            'customer_name' =>
            $customer->customer_name,

            'customer_type' =>
            $customer->customer_type,

            'is_system_customer' =>
            (bool) $customer->is_system_customer,

            'contact_person' =>
            $customer->contact_person,

            'mobile' =>
            $customer->mobile,

            'phone' =>
            $customer->phone,

            'email' =>
            $customer->email,

            'billing_address' =>
            $customer->billing_address,

            'shipping_address' =>
            $customer->shipping_address,

            'city' =>
            $customer->city,

            'state' =>
            $customer->state,

            'country' =>
            $customer->country,

            'pincode' =>
            $customer->pincode,

            'gst_number' =>
            $customer->gst_number,

            'pan_number' =>
            $customer->pan_number,

            'credit_limit' =>
            (float) $customer->credit_limit,

            'credit_days' =>
            (int) $customer->credit_days,

            'opening_balance' =>
            (float) $customer->opening_balance,

            'balance_type' =>
            $customer->balance_type,

            'status' =>
            (bool) $customer->status,

            'remarks' =>
            $customer->remarks,

            'shared' =>
            $customer->stores
                ->count() > 1,

            'stores_count' =>
            $customer->stores
                ->count(),

            'stores' =>
            $customer->stores

                ->map(
                    fn(
                        Store $store
                    ) => [

                        'id' =>
                        $store->id,

                        'store_name' =>
                        $store->store_name,

                        'store_code' =>
                        $store->store_code,

                        'status' =>
                        (bool) $store->status,
                    ]
                )

                ->values()

                ->all(),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Toggle Customer Status
    |--------------------------------------------------------------------------
    */

    public function toggleStatus(
        Customer $customer
    ) {

        /*
        |--------------------------------------------------------------------------
        | Resolve Active Context
        |--------------------------------------------------------------------------
        */

        $companyId =
            (int) session(
                'active_company_id'
            );


        $storeId =
            (int) session(
                'active_store_id'
            );


        if (
            !$companyId ||
            !$storeId
        ) {

            abort(
                403,
                'No active company or branch selected.'
            );
        }


        /*
        |--------------------------------------------------------------------------
        | Company Isolation
        |--------------------------------------------------------------------------
        */

        if (
            (int) $customer->company_id !==
            $companyId
        ) {

            abort(
                404
            );
        }


        /*
        |--------------------------------------------------------------------------
        | Branch Access
        |--------------------------------------------------------------------------
        */

        $belongsToBranch =
            $customer
            ->stores()
            ->where(
                'stores.id',
                $storeId
            )
            ->exists();


        if (
            !$belongsToBranch
        ) {

            abort(
                404
            );
        }


        /*
        |--------------------------------------------------------------------------
        | Protect Walk-in Customer
        |--------------------------------------------------------------------------
        */

        if (
            $customer->is_system_customer
        ) {

            return AppResponse::error(
                'The Walk-in Customer is a protected system customer and cannot be deactivated.'
            );
        }


        /*
        |--------------------------------------------------------------------------
        | Toggle
        |--------------------------------------------------------------------------
        */

        $newStatus =
            !$customer->status;


        try {

            $customer->update([
                'status' =>
                $newStatus,
            ]);
        } catch (
            \Throwable $exception
        ) {

            report(
                $exception
            );


            return AppResponse::error(
                'Customer status could not be updated. Please try again.'
            );
        }


        return AppResponse::success(
            $newStatus
                ? 'Customer activated successfully.'
                : 'Customer deactivated successfully.'
        );
    }
}
