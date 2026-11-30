<?php

namespace App\Http\Controllers\Business;

use App\Services\Branches\BranchService;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Store;
use App\Models\User;
use App\Notifications\BranchApprovalRequested;
use App\Support\AppResponse;
use App\Services\UnitProvisioningService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class BranchController extends Controller
{
    public function __construct(
        private readonly BranchService $branches
    ) {}

    /*
    |--------------------------------------------------------------------------
    | Index
    |--------------------------------------------------------------------------
    */

    public function index(
        Request $request
    ): Response {

        $user =
            $request->user();


        /*
        |--------------------------------------------------------------------------
        | Security
        |--------------------------------------------------------------------------
        */

        $this->ensureCompanyAdmin(
            $user
        );


        /*
        |--------------------------------------------------------------------------
        | Active Company
        |--------------------------------------------------------------------------
        */

        $company =
            $this->getActiveCompany(
                $user
            );


        /*
        |--------------------------------------------------------------------------
        | Branches
        |--------------------------------------------------------------------------
        */

        $branches =
            Store::query()

            ->where(
                'company_id',
                $company->id
            )

            ->when(
                $request->filled(
                    'search'
                ),
                function (
                    $query
                ) use (
                    $request
                ) {

                    $search =
                        trim(
                            $request
                                ->string(
                                    'search'
                                )
                                ->toString()
                        );


                    $query->where(
                        function (
                            $q
                        ) use (
                            $search
                        ) {

                            $q->where(
                                'store_name',
                                'like',
                                "%{$search}%"
                            )

                                ->orWhere(
                                    'store_code',
                                    'like',
                                    "%{$search}%"
                                )

                                ->orWhere(
                                    'city',
                                    'like',
                                    "%{$search}%"
                                )

                                ->orWhere(
                                    'phone',
                                    'like',
                                    "%{$search}%"
                                );
                        }
                    );
                }
            )

            ->orderBy(
                'branch_number'
            )

            ->paginate(
                12
            )

            ->withQueryString();


        /*
        |--------------------------------------------------------------------------
        | Summary
        |--------------------------------------------------------------------------
        */

        $summary = [

            'total' =>
            Store::query()
                ->where(
                    'company_id',
                    $company->id
                )
                ->count(),

            'active' =>
            Store::query()
                ->where(
                    'company_id',
                    $company->id
                )
                ->where(
                    'status',
                    true
                )
                ->count(),

            'pending' =>
            Store::query()
                ->where(
                    'company_id',
                    $company->id
                )
                ->where(
                    'status',
                    false
                )
                ->count(),
        ];


        /*
        |--------------------------------------------------------------------------
        | Response
        |--------------------------------------------------------------------------
        */

        return Inertia::render(
            'Business/Branches/Index',
            [

                'company' => [

                    'id' =>
                    $company->id,

                    'company_name' =>
                    $company->company_name,

                    'company_code' =>
                    $company->company_code,
                ],

                'branches' =>
                $branches,

                'summary' =>
                $summary,

                'filters' => [

                    'search' =>
                    $request->input(
                        'search',
                        ''
                    ),
                ],

                'activeStoreId' =>
                $request
                    ->session()
                    ->get(
                        'active_store_id'
                    ),
            ]
        );
    }


    /*
    |--------------------------------------------------------------------------
    | Create
    |--------------------------------------------------------------------------
    */

    public function create(
        Request $request
    ): Response {

        $user =
            $request->user();


        $this->ensureCompanyAdmin(
            $user
        );


        $company =
            $this->getActiveCompany(
                $user
            );


        return Inertia::render(
            'Business/Branches/Create',
            [

                'company' => [

                    'id' =>
                    $company->id,

                    'company_name' =>
                    $company->company_name,

                    'company_code' =>
                    $company->company_code,
                ],
            ]
        );
    }


    public function store(
        Request $request
    ): RedirectResponse {
        $user =
            $request->user();

        $this->ensureCompanyAdmin(
            $user
        );

        $company =
            $this->getActiveCompany(
                $user
            );

        $validated =
            $request->validate(
                $this->branches->rules(
                    $company->id
                )
            );

        $store =
            $this->branches->create(
                $validated,
                $company,
                $user
            );

        return AppResponse::successRoute(
            'business.branches.index',
            (bool) $user->is_super_user
                ? "Branch {$store->store_code} created and activated successfully."
                : "Branch {$store->store_code} created successfully and is waiting for Super Admin approval."
        );
    }


    /*
    |--------------------------------------------------------------------------
    | Show
    |--------------------------------------------------------------------------
    */

    public function show(
        Request $request,
        Store $store
    ): Response {

        $user =
            $request->user();


        $this->ensureCompanyAdmin(
            $user
        );


        $company =
            $this->getActiveCompany(
                $user
            );


        /*
        |--------------------------------------------------------------------------
        | Company Isolation
        |--------------------------------------------------------------------------
        */

        $this->ensureBranchBelongsToCompany(
            $store,
            $company
        );


        return Inertia::render(
            'Business/Branches/Show',
            [

                'company' =>
                $this->companyData(
                    $company
                ),

                'branch' =>
                $this->branchData(
                    $store,
                    $request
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
        Request $request,
        Store $store
    ): Response {

        $user =
            $request->user();


        $this->ensureCompanyAdmin(
            $user
        );


        $company =
            $this->getActiveCompany(
                $user
            );


        /*
        |--------------------------------------------------------------------------
        | Company Isolation
        |--------------------------------------------------------------------------
        */

        $this->ensureBranchBelongsToCompany(
            $store,
            $company
        );


        return Inertia::render(
            'Business/Branches/Edit',
            [

                'company' =>
                $this->companyData(
                    $company
                ),

                'branch' =>
                $this->branchData(
                    $store,
                    $request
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
        Store $store
    ): RedirectResponse {

        $user =
            $request->user();


        $this->ensureCompanyAdmin(
            $user
        );


        $company =
            $this->getActiveCompany(
                $user
            );


        /*
        |--------------------------------------------------------------------------
        | Company Isolation
        |--------------------------------------------------------------------------
        */

        $this->ensureBranchBelongsToCompany(
            $store,
            $company
        );


        /*
        |--------------------------------------------------------------------------
        | Validation
        |--------------------------------------------------------------------------
        |
        | Company Admin cannot update:
        |
        | company_id
        | branch_number
        | store_code
        | status
        |
        */

        $validated =
            $request->validate(
                $this->branches->rules(
                    $company->id,
                    $store->id
                )
            );


        /*
        |--------------------------------------------------------------------------
        | Update Allowed Fields Only
        |--------------------------------------------------------------------------
        */

        $store->update(
            $validated
        );


        /*
        |--------------------------------------------------------------------------
        | Response
        |--------------------------------------------------------------------------
        */

        return AppResponse::successRoute(
            'business.branches.index',
            'Branch details updated successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Get Active Company
    |--------------------------------------------------------------------------
    */

    private function getActiveCompany(
        User $user
    ): Company {

        if (
            (bool) $user->is_super_user
        ) {

            $companyId =
                (int) session(
                    'active_company_id'
                );


            if (
                !$companyId
            ) {

                abort(
                    403,
                    'No active company is selected.'
                );
            }


            $company =
                Company::query()

                ->whereKey(
                    $companyId
                )

                ->where(
                    'status',
                    true
                )

                ->first();


            if (
                !$company
            ) {

                abort(
                    403,
                    'The selected company is inactive or unavailable.'
                );
            }


            return $company;
        }


        if (
            !$user->company_id
        ) {

            abort(
                403,
                'No company is assigned to this account.'
            );
        }


        $company =
            Company::query()

            ->whereKey(
                $user->company_id
            )

            ->where(
                'status',
                true
            )

            ->first();


        if (
            !$company
        ) {

            abort(
                403,
                'Your company is inactive or unavailable.'
            );
        }


        return $company;
    }


    /*
    |--------------------------------------------------------------------------
    | Company Admin Security
    |--------------------------------------------------------------------------
    */

    private function ensureCompanyAdmin(
        ?User $user
    ): void {

        if (
            !$user
        ) {

            abort(
                401
            );
        }


        if (
            (bool) $user->is_super_user
        ) {

            $companyId =
                (int) session(
                    'active_company_id'
                );


            if (
                !$companyId
            ) {

                abort(
                    403,
                    'No active company is selected.'
                );
            }


            return;
        }


        if (
            !$user->hasRole(
                'Company Admin'
            )
        ) {

            abort(
                403,
                'Only Company Administrators can manage company branches.'
            );
        }
    }


    /*
    |--------------------------------------------------------------------------
    | Ensure Branch Belongs To Company
    |--------------------------------------------------------------------------
    */

    private function ensureBranchBelongsToCompany(
        Store $store,
        Company $company
    ): void {

        abort_unless(
            (int) $store->company_id ===
                (int) $company->id,
            404
        );
    }


    /*
    |--------------------------------------------------------------------------
    | Company Data
    |--------------------------------------------------------------------------
    */

    private function companyData(
        Company $company
    ): array {

        return [

            'id' =>
            $company->id,

            'company_name' =>
            $company->company_name,

            'company_code' =>
            $company->company_code,

            'status' =>
            (bool) $company->status,
        ];
    }


    /*
    |--------------------------------------------------------------------------
    | Branch Data
    |--------------------------------------------------------------------------
    */

    private function branchData(
        Store $store,
        Request $request
    ): array {

        return [

            'id' =>
            $store->id,

            'company_id' =>
            $store->company_id,

            'branch_number' =>
            $store->branch_number,

            'store_code' =>
            $store->store_code,

            'store_name' =>
            $store->store_name,

            'contact_person' =>
            $store->contact_person,

            'phone' =>
            $store->phone,

            'email' =>
            $store->email,

            'address' =>
            $store->address,

            'city' =>
            $store->city,

            'state' =>
            $store->state,

            'country' =>
            $store->country,

            'pincode' =>
            $store->pincode,

            'status' =>
            (bool) $store->status,

            'status_label' =>
            $store->status
                ? 'Active'
                : 'Pending Approval',

            'is_current' =>
            (int) $request
                ->session()
                ->get(
                    'active_store_id'
                )
                ===
                (int) $store->id,

            'created_at' =>
            $store->created_at
                ?->toISOString(),

            'updated_at' =>
            $store->updated_at
                ?->toISOString(),
        ];
    }
}
