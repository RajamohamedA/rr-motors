<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Middleware\ApiBranchContext;
use App\Models\Store;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthController extends ApiController
{
    /**
     * POST /auth/login  { login: email|mobile, password, device_name }
     * Returns a bearer token for this device.
     */
    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'login' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
            'device_name' => ['required', 'string', 'max:100'],
        ]);

        $login = trim($validated['login']);
        $throttleKey = Str::transliterate(Str::lower($login)) . '|' . $request->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            throw ValidationException::withMessages([
                'login' => trans('auth.throttle', [
                    'seconds' => RateLimiter::availableIn($throttleKey),
                    'minutes' => ceil(RateLimiter::availableIn($throttleKey) / 60),
                ]),
            ]);
        }

        $user = User::query()
            ->where(
                str_contains($login, '@') ? 'email' : 'mobile',
                str_contains($login, '@') ? Str::lower($login) : preg_replace('/\s+/', '', $login)
            )
            ->first();

        if (
            !$user
            || !Hash::check($validated['password'], $user->password)
            || !(bool) $user->status
        ) {
            RateLimiter::hit($throttleKey);

            throw ValidationException::withMessages([
                'login' => 'Invalid credentials or your account has been deactivated.',
            ]);
        }

        RateLimiter::clear($throttleKey);

        // Validates company + rejects platform super admins.
        $company = ApiBranchContext::companyFor($user);

        $token = $user->createToken($validated['device_name'])->plainTextToken;

        return $this->ok([
            'token' => $token,
            'token_type' => 'Bearer',
            'user' => $this->userPayload($user),
            'company' => $this->companyPayload($company),
            'branches' => $this->branchesPayload($user),
        ], 'Logged in successfully.');
    }

    /** POST /auth/logout — revoke the token used for this request. */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return $this->ok(null, 'Logged out.');
    }

    /** GET /me — profile, permissions, company and branches. */
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        $company = ApiBranchContext::companyFor($user);

        return $this->ok([
            'user' => $this->userPayload($user),
            'company' => $this->companyPayload($company),
            'branches' => $this->branchesPayload($user),
        ]);
    }

    private function userPayload(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'mobile' => $user->mobile,
            'is_company_admin' => ApiBranchContext::isCompanyAdmin($user),
            'roles' => $user->getRoleNames()->values(),
            'permissions' => $user->getAllPermissions()->pluck('name')->sort()->values(),
        ];
    }

    private function companyPayload($company): array
    {
        return [
            'id' => $company->id,
            'name' => $company->company_name,
            'code' => $company->company_code,
            'gst_number' => $company->gst_number,
            'phone' => $company->phone,
            'email' => $company->email,
            'city' => $company->city,
            'state' => $company->state,
        ];
    }

    private function branchesPayload(User $user): array
    {
        $company = ApiBranchContext::companyFor($user);

        return ApiBranchContext::accessibleBranches($user, $company)
            ->orderBy('branch_number')
            ->get()
            ->map(fn(Store $store) => [
                'id' => $store->id,
                'code' => $store->store_code,
                'name' => $store->store_name,
                'city' => $store->city,
                'is_default' => (int) $store->id === (int) $user->store_id,
            ])
            ->values()
            ->all();
    }
}
