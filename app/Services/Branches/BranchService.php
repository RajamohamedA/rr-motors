<?php

namespace App\Services\Branches;

use App\Models\Company;
use App\Models\Store;
use App\Models\User;
use App\Notifications\BranchApprovalRequested;
use App\Services\UnitProvisioningService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;

/**
 * Branch (store) creation and editing shared by the web Branches screen
 * and the mobile API. New branches created by a Company Admin stay
 * inactive until a Super Admin approves them.
 */
class BranchService
{
    public function __construct(
        private readonly UnitProvisioningService $unitProvisioningService
    ) {}

    public function rules(
        int $companyId,
        ?int $ignoreStoreId = null
    ): array {
        return [
            'store_name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('stores', 'store_name')
                    ->where(fn($query) => $query->where('company_id', $companyId))
                    ->ignore($ignoreStoreId),
            ],
            'contact_person' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string', 'max:1000'],
            'city' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'country' => ['nullable', 'string', 'max:100'],
            'pincode' => ['nullable', 'string', 'max:20'],
        ];
    }

    /**
     * Create the branch with the next branch number/code, provision
     * default units and ask Super Admins for approval.
     */
    public function create(
        array $validated,
        Company $company,
        User $user
    ): Store {
        $store = DB::transaction(function () use (
            $validated,
            $company,
            $user
        ) {

            /*
            |--------------------------------------------------------------------------
            | Lock Company
            |--------------------------------------------------------------------------
            |
            | Both Super Admin and Business Portal use this same concept.
            |
            | Locking the company row serializes branch-number generation
            | for this company.
            |
            */

            $lockedCompany =
                Company::query()
                ->where(
                    'id',
                    $company->id
                )
                ->lockForUpdate()
                ->firstOrFail();


            /*
            |--------------------------------------------------------------------------
            | Re-check Company Status
            |--------------------------------------------------------------------------
            */

            if (
                !(bool) $lockedCompany->status
            ) {

                abort(
                    409,
                    'Company is inactive.'
                );
            }


            /*
            |--------------------------------------------------------------------------
            | Ensure Company Code Exists
            |--------------------------------------------------------------------------
            */

            if (
                empty($lockedCompany->company_code)
            ) {

                $lockedCompany->company_code =
                    Company::generateCompanyCode(
                        $lockedCompany->company_name
                    );


                $lockedCompany->save();
            }


            /*
            |--------------------------------------------------------------------------
            | Last Branch Number For This Company
            |--------------------------------------------------------------------------
            */

            $lastBranchNumber =
                Store::query()

                ->where(
                    'company_id',
                    $lockedCompany->id
                )

                ->max(
                    'branch_number'
                )

                ?? 0;


            /*
            |--------------------------------------------------------------------------
            | Next Branch Number
            |--------------------------------------------------------------------------
            */

            $nextBranchNumber =
                ((int) $lastBranchNumber)
                + 1;


            /*
            |--------------------------------------------------------------------------
            | Company-Based Branch Code
            |--------------------------------------------------------------------------
            |
            | Example:
            |
            | Company code:
            | RAJA
            |
            | Branches:
            |
            | RAJA-B001
            | RAJA-B002
            | RAJA-B003
            |
            */

            $storeCode =
                strtoupper(
                    $lockedCompany->company_code
                )

                . '-B'

                . str_pad(
                    $nextBranchNumber,
                    3,
                    '0',
                    STR_PAD_LEFT
                );


            /*
            |--------------------------------------------------------------------------
            | Safety Duplicate Check
            |--------------------------------------------------------------------------
            */

            if (
                Store::query()
                ->where(
                    'company_id',
                    $lockedCompany->id
                )
                ->where(
                    'store_code',
                    $storeCode
                )
                ->exists()
            ) {

                abort(
                    409,
                    'Unable to generate a unique branch code. Please try again.'
                );
            }


            /*
            |--------------------------------------------------------------------------
            | Create Pending Branch
            |--------------------------------------------------------------------------
            */

            $store = Store::create([

                ...$validated,

                'company_id' =>
                $lockedCompany->id,

                'branch_number' =>
                $nextBranchNumber,

                'store_code' =>
                $storeCode,

                /*
                |--------------------------------------------------------------------------
                | Company Admin Cannot Activate Branch
                |--------------------------------------------------------------------------
                */

                'status' =>
                (bool) $user->is_super_user,
            ]);

            // Keep branch and default units in the same transaction.
            $this->unitProvisioningService->provision($store);

            return $store;
        });

        if (
            !(bool) $user->is_super_user
        ) {
            $this->notifySuperAdmins(
                $company,
                $store
            );
        }

        return $store;
    }

    /*
    |--------------------------------------------------------------------------
    | Notify Super Admins
    |--------------------------------------------------------------------------
    */

    public function notifySuperAdmins(
        Company $company,
        Store $store
    ): void {

        /*
        |--------------------------------------------------------------------------
        | Active Super Admins
        |--------------------------------------------------------------------------
        */

        $superAdmins =
            User::query()
            ->where(
                'is_super_user',
                true
            )
            ->where(
                'status',
                true
            )
            ->get();


        if (
            $superAdmins->isEmpty()
        ) {

            return;
        }


        /*
        |--------------------------------------------------------------------------
        | Send Approval Request
        |--------------------------------------------------------------------------
        */

        Notification::send(
            $superAdmins,
            new BranchApprovalRequested(
                $company,
                $store
            )
        );
    }
}
