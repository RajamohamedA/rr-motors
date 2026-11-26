<?php

namespace App\Services\Customers;

use App\Models\Customer;
use App\Services\CustomerLedgerService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Customer master operations shared by the web Customers screen and the
 * mobile API. Moved from CustomerController.
 */
class CustomerService
{
    public function __construct(
        private readonly CustomerLedgerService $customerLedgerService
    ) {}

    /*
    |--------------------------------------------------------------------------
    | Validate Customer
    |--------------------------------------------------------------------------
    */

    public function rules(
        int $companyId,
        ?int $customerId = null
    ): array {
        return [

            'customer_name' => [
                'required',
                'string',
                'max:255',
            ],

            'contact_person' => [
                'nullable',
                'string',
                'max:255',
            ],

            'mobile' => [
                'nullable',
                'string',
                'max:20',
            ],

            'phone' => [
                'nullable',
                'string',
                'max:30',
            ],

            'email' => [
                'nullable',
                'email',
                'max:255',
            ],

            'billing_address' => [
                'nullable',
                'string',
                'max:2000',
            ],

            'shipping_address' => [
                'nullable',
                'string',
                'max:2000',
            ],

            'city' => [
                'nullable',
                'string',
                'max:100',
            ],

            'state' => [
                'nullable',
                'string',
                'max:100',
            ],

            'country' => [
                'nullable',
                'string',
                'max:100',
            ],

            'pincode' => [
                'nullable',
                'string',
                'max:10',
            ],

            'gst_number' => [
                'nullable',
                'string',
                'size:15',
                'regex:/^[0-9]{2}[A-Za-z]{5}[0-9]{4}[A-Za-z][1-9A-Za-z]Z[0-9A-Za-z]$/',

                Rule::unique(
                    'customers',
                    'gst_number'
                )
                    ->where(
                        fn($query) =>
                        $query->where(
                            'company_id',
                            $companyId
                        )
                    )
                    ->ignore(
                        $customerId
                    ),
            ],

            'pan_number' => [
                'nullable',
                'string',
                'size:10',
                'regex:/^[A-Za-z]{5}[0-9]{4}[A-Za-z]$/',
            ],

            'credit_limit' => [
                'nullable',
                'numeric',
                'min:0',
            ],

            'credit_days' => [
                'nullable',
                'integer',
                'min:0',
                'max:3650',
            ],

            'opening_balance' => [
                'nullable',
                'numeric',
                'min:0',
            ],

            'balance_type' => [
                'required',
                Rule::in([
                    'Dr',
                    'Cr',
                ]),
            ],

            'status' => [
                'required',
                'boolean',
            ],

            'remarks' => [
                'nullable',
                'string',
                'max:2000',
            ],
        ];
    }

    /**
     * Create a regular customer, link it to the branch and post the
     * opening balance. Caller must run findDuplicate() first.
     *
     * @param array $validated normalizeCustomerData(validated rules()).
     */
    public function create(
        array $validated,
        int $companyId,
        int $storeId,
        ?int $userId
    ): Customer {
        $customerLedgerService = $this->customerLedgerService;

        return DB::transaction(function () use (
            $validated,
            $companyId,
            $storeId,
            $userId,
            $customerLedgerService
        ): Customer {
            $customer =
                Customer::create([

                    'company_id' =>
                    $companyId,

                    'customer_code' =>
                    $this->generateCustomerCode(
                        $companyId
                    ),

                    'customer_name' =>
                    trim(
                        $validated['customer_name']
                    ),

                    'customer_type' =>
                    'regular',

                    'is_system_customer' =>
                    false,

                    'contact_person' =>
                    $validated['contact_person']
                        ?? null,

                    'mobile' =>
                    $validated['mobile']
                        ?? null,

                    'phone' =>
                    $validated['phone']
                        ?? null,

                    'email' =>
                    $validated['email']
                        ?? null,

                    'billing_address' =>
                    $validated['billing_address']
                        ?? null,

                    'shipping_address' =>
                    $validated['shipping_address']
                        ?? null,

                    'city' =>
                    $validated['city']
                        ?? null,

                    'state' =>
                    $validated['state']
                        ?? null,

                    'country' =>
                    $validated['country']
                        ?? 'India',

                    'pincode' =>
                    $validated['pincode']
                        ?? null,

                    'gst_number' =>
                    $validated['gst_number']
                        ?? null,

                    'pan_number' =>
                    $validated['pan_number']
                        ?? null,

                    'credit_limit' =>
                    $validated['credit_limit']
                        ?? 0,

                    'credit_days' =>
                    $validated['credit_days']
                        ?? 0,

                    'opening_balance' =>
                    $validated['opening_balance']
                        ?? 0,

                    'balance_type' =>
                    $validated['balance_type']
                        ?? 'Dr',

                    'status' =>
                    (bool) (
                        $validated['status']
                        ?? true
                    ),

                    'remarks' =>
                    $validated['remarks']
                        ?? null,
                ]);


            $customer
                ->stores()
                ->syncWithoutDetaching([
                    $storeId,
                ]);

            $customerLedgerService->ensureOpeningBalance(
                $customer,
                $companyId,
                $storeId,
                $userId
            );


            return $customer;
        });
    }

    /**
     * Update a regular customer and keep the opening balance entry in sync.
     * Caller must check findDuplicate(..., ignoreCustomerId) first.
     */
    public function update(
        Customer $customer,
        array $validated,
        int $companyId,
        int $storeId,
        ?int $userId
    ): Customer {
        if ($customer->is_system_customer) {
            throw ValidationException::withMessages([
                'customer' => 'System customers cannot be modified.',
            ]);
        }

        DB::transaction(function () use ($customer, $validated, $companyId, $storeId, $userId) {
        $customer->update([

            'customer_name' =>
            trim(
                $validated['customer_name']
            ),

            'contact_person' =>
            $validated['contact_person']
                ?? null,

            'mobile' =>
            $validated['mobile']
                ?? null,

            'phone' =>
            $validated['phone']
                ?? null,

            'email' =>
            $validated['email']
                ?? null,

            'billing_address' =>
            $validated['billing_address']
                ?? null,

            'shipping_address' =>
            $validated['shipping_address']
                ?? null,

            'city' =>
            $validated['city']
                ?? null,

            'state' =>
            $validated['state']
                ?? null,

            'country' =>
            $validated['country']
                ?? 'India',

            'pincode' =>
            $validated['pincode']
                ?? null,

            'gst_number' =>
            $validated['gst_number']
                ?? null,

            'pan_number' =>
            $validated['pan_number']
                ?? null,

            'credit_limit' =>
            $validated['credit_limit']
                ?? 0,

            'credit_days' =>
            $validated['credit_days']
                ?? 0,

            'opening_balance' =>
            $validated['opening_balance']
                ?? 0,

            'balance_type' =>
            $validated['balance_type']
                ?? 'Dr',

            'status' =>
            (bool) (
                $validated['status']
                ?? true
            ),

            'remarks' =>
            $validated['remarks']
                ?? null,
        ]);

        $this->customerLedgerService->ensureOpeningBalance(
            $customer->refresh(),
            $companyId,
            $storeId,
            $userId
        );
        });

        return $customer->refresh();
    }

    /**
     * Add an existing company customer to another branch.
     */
    public function attachToBranch(
        Customer $customer,
        int $companyId,
        int $storeId
    ): Customer {
        abort_unless((int) $customer->company_id === $companyId, 404);

        if (!$customer->status) {
            throw ValidationException::withMessages([
                'customer' => 'Inactive customers cannot be added to this branch.',
            ]);
        }

        $customer->stores()->syncWithoutDetaching([$storeId]);

        return $customer;
    }

    /*
    |--------------------------------------------------------------------------
    | Normalize Customer Data
    |--------------------------------------------------------------------------
    */

    public function normalizeCustomerData(
        array $data
    ): array {

        $data['customer_name'] =
            trim(
                $data['customer_name']
            );

        foreach (
            [
                'contact_person',
                'phone',
                'billing_address',
                'shipping_address',
                'city',
                'state',
                'pincode',
                'remarks',
            ] as $field
        ) {

            $data[$field] =
                !empty($data[$field])
                ? trim($data[$field])
                : null;
        }

        $data['mobile'] =
            !empty($data['mobile'])
            ? preg_replace(
                '/\s+/',
                '',
                trim($data['mobile'])
            )
            : null;

        $data['email'] =
            !empty($data['email'])
            ? strtolower(
                trim($data['email'])
            )
            : null;

        $data['gst_number'] =
            !empty($data['gst_number'])
            ? strtoupper(
                trim($data['gst_number'])
            )
            : null;

        $data['pan_number'] =
            !empty($data['pan_number'])
            ? strtoupper(
                trim($data['pan_number'])
            )
            : null;

        $data['country'] =
            !empty($data['country'])
            ? trim($data['country'])
            : 'India';

        return $data;
    }

    /*
    |--------------------------------------------------------------------------
    | Duplicate Detection
    |--------------------------------------------------------------------------
    */

    public function findDuplicate(
        int $companyId,
        ?string $gstNumber = null,
        ?string $mobile = null,
        ?string $email = null,
        ?int $ignoreCustomerId = null
    ): ?Customer {

        $gstNumber =
            $gstNumber
            ? strtoupper(
                trim(
                    $gstNumber
                )
            )
            : null;


        $mobile =
            $mobile
            ? trim(
                $mobile
            )
            : null;


        $email =
            $email
            ? strtolower(
                trim(
                    $email
                )
            )
            : null;


        if (
            !$gstNumber &&
            !$mobile &&
            !$email
        ) {

            return null;
        }


        return Customer::query()

            ->where(
                'company_id',
                $companyId
            )

            ->when(
                $ignoreCustomerId,
                fn($query) =>
                $query->whereKeyNot(
                    $ignoreCustomerId
                )
            )

            ->where(
                function (
                    $query
                ) use (
                    $gstNumber,
                    $mobile,
                    $email
                ) {

                    if (
                        $gstNumber
                    ) {

                        $query->orWhere(
                            'gst_number',
                            $gstNumber
                        );
                    }


                    if (
                        $mobile
                    ) {

                        $query->orWhere(
                            'mobile',
                            $mobile
                        );
                    }


                    if (
                        $email
                    ) {

                        $query->orWhere(
                            'email',
                            $email
                        );
                    }
                }
            )

            ->first();
    }

    /*
    |--------------------------------------------------------------------------
    | Customer Code
    |--------------------------------------------------------------------------
    */

    public function generateCustomerCode(
        int $companyId
    ): string {

        $lastCustomer =
            Customer::query()

            ->where(
                'company_id',
                $companyId
            )

            ->where(
                'customer_code',
                'like',
                'CUS%'
            )

            ->orderByDesc(
                'id'
            )

            ->first();


        $nextNumber = 1;


        if (
            $lastCustomer &&
            preg_match(
                '/^CUS(\d+)$/',
                $lastCustomer->customer_code,
                $matches
            )
        ) {

            $nextNumber =
                ((int) $matches[1]) + 1;
        }


        return 'CUS'
            .
            str_pad(
                (string) $nextNumber,
                6,
                '0',
                STR_PAD_LEFT
            );
    }
}
