<?php

namespace App\Http\Middleware;

use App\Models\Company;
use App\Models\Store;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mobile API business context.
 *
 * The web app keeps the active company/branch in the session. Mobile apps
 * are stateless, so every request names its branch with the
 * `X-Branch-Id` header. This middleware applies the same access rules as
 * BusinessContextMiddleware:
 *
 *  - user must be active (platform Super Admins use the web panel)
 *  - the user's company must be active
 *  - the branch must belong to that company and be active
 *  - Company Admin may use every branch; other users only assigned ones
 *
 * The resolved IDs are exposed as request attributes `company_id`,
 * `store_id` and the Store model as `store`.
 */
class ApiBranchContext
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var User|null $user */
        $user = $request->user();

        abort_unless($user, 401, 'Unauthenticated.');

        $company = self::companyFor($user);

        $branchId = (int) ($request->header('X-Branch-Id')
            ?? $request->query('branch_id', 0));

        abort_if(
            $branchId <= 0,
            400,
            'Send the branch to work in with the X-Branch-Id header.'
        );

        $store = self::accessibleBranches($user, $company)
            ->whereKey($branchId)
            ->first();

        abort_unless(
            $store,
            403,
            'This branch is not available to your account.'
        );

        $request->attributes->set('company_id', (int) $company->id);
        $request->attributes->set('store_id', (int) $store->id);
        $request->attributes->set('company', $company);
        $request->attributes->set('store', $store);

        return $next($request);
    }

    /**
     * Validate the user and return their active company.
     */
    public static function companyFor(User $user): Company
    {
        abort_if(
            (bool) $user->is_super_user,
            403,
            'Platform Super Admin accounts must use the web admin panel.'
        );

        abort_unless(
            (bool) $user->status,
            403,
            'Your user account is currently inactive.'
        );

        $company = $user->company_id
            ? Company::query()->whereKey($user->company_id)->first()
            : null;

        abort_unless($company, 403, 'No company is assigned to this account.');
        abort_unless((bool) $company->status, 403, 'Your company is currently inactive.');

        return $company;
    }

    public static function isCompanyAdmin(User $user): bool
    {
        return $user->hasRole('Company Admin');
    }

    /**
     * Active branches this user may open.
     */
    public static function accessibleBranches(User $user, Company $company)
    {
        $query = Store::query()
            ->where('company_id', $company->id)
            ->where('status', true);

        if (!self::isCompanyAdmin($user)) {
            $query->whereIn(
                'id',
                $user->stores()
                    ->where('stores.company_id', $company->id)
                    ->pluck('stores.id')
            );
        }

        return $query;
    }
}
