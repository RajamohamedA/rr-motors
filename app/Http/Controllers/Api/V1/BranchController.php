<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Middleware\ApiBranchContext;
use App\Models\Company;
use App\Models\Store;
use App\Services\Api\BranchMetrics;
use App\Services\Branches\BranchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Company-level branch management. Does not need X-Branch-Id.
 *
 * Everyone sees the branches they can open. Company Admins also see
 * inactive / pending-approval branches and can create and edit branches.
 */
class BranchController extends ApiController
{
    public function __construct(
        private readonly BranchService $branches,
        private readonly BranchMetrics $metrics
    ) {}

    /** GET /branches */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $company = ApiBranchContext::companyFor($user);
        $isAdmin = ApiBranchContext::isCompanyAdmin($user);

        $query = $isAdmin
            ? Store::query()->where('company_id', $company->id)
            : ApiBranchContext::accessibleBranches($user, $company);

        $today = BranchMetrics::today();

        $branches = $query
            ->orderBy('branch_number')
            ->get()
            ->map(function (Store $store) use ($company, $today) {
                $row = $this->branchPayload($store);
                $row['today_sales'] = $store->status
                    ? $this->metrics->sales($company->id, $store->id, $today, $today)['total']
                    : 0.0;

                return $row;
            });

        return $this->ok($branches->values());
    }

    /** GET /branches/{id} — details plus today's and this month's figures. */
    public function show(Request $request, int $branch): JsonResponse
    {
        [$company, $store] = $this->findBranch($request, $branch);

        $today = BranchMetrics::today();
        $monthStart = Carbon::now(BranchMetrics::TIMEZONE)->startOfMonth()->toDateString();

        $data = $this->branchPayload($store, true);

        if ($store->status) {
            $data['figures'] = [
                'today' => $this->metrics->sales($company->id, $store->id, $today, $today),
                'this_month' => $this->metrics->sales($company->id, $store->id, $monthStart, $today),
                'expenses_this_month' => $this->metrics->expenses($company->id, $store->id, $monthStart, $today),
                'receivable' => $this->metrics->receivable($company->id, $store->id),
                'payable' => $this->metrics->payable($company->id, $store->id),
                'stock' => $this->metrics->stock($company->id, $store->id),
            ];
        }

        return $this->ok($data);
    }

    /** POST /branches — Company Admin. New branch waits for approval. */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $company = $this->companyForAdmin($request);

        $validated = $request->validate($this->branches->rules($company->id));

        $store = $this->branches->create($validated, $company, $user);

        return $this->created(
            $this->branchPayload($store->fresh(), true),
            "Branch {$store->store_code} created and is waiting for Super Admin approval."
        );
    }

    /** PUT /branches/{id} — Company Admin. */
    public function update(Request $request, int $branch): JsonResponse
    {
        $company = $this->companyForAdmin($request);

        $store = Store::query()
            ->where('company_id', $company->id)
            ->findOrFail($branch);

        $validated = $request->validate($this->branches->rules($company->id, $store->id));

        $store->update($validated);

        return $this->ok($this->branchPayload($store->fresh(), true), 'Branch details updated.');
    }

    private function companyForAdmin(Request $request): Company
    {
        $user = $request->user();
        $company = ApiBranchContext::companyFor($user);

        abort_unless(
            ApiBranchContext::isCompanyAdmin($user),
            403,
            'Only a Company Admin can manage branches.'
        );

        return $company;
    }

    /** @return array{0:Company,1:Store} */
    private function findBranch(Request $request, int $id): array
    {
        $user = $request->user();
        $company = ApiBranchContext::companyFor($user);

        $query = ApiBranchContext::isCompanyAdmin($user)
            ? Store::query()->where('company_id', $company->id)
            : ApiBranchContext::accessibleBranches($user, $company);

        return [$company, $query->findOrFail($id)];
    }

    private function branchPayload(Store $store, bool $detailed = false): array
    {
        $data = [
            'id' => $store->id,
            'code' => $store->store_code,
            'branch_number' => $store->branch_number,
            'name' => $store->store_name,
            'city' => $store->city,
            'state' => $store->state,
            'is_active' => (bool) $store->status,
            'status' => $store->status ? 'active' : 'inactive_or_pending_approval',
        ];

        if ($detailed) {
            $data += [
                'contact_person' => $store->contact_person,
                'phone' => $store->phone,
                'email' => $store->email,
                'address' => $store->address,
                'country' => $store->country,
                'pincode' => $store->pincode,
            ];
        }

        return $data;
    }
}
