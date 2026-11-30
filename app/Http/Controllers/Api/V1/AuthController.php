<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Middleware\ApiBranchContext;
use App\Models\Store;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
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

    /** PUT /me  { name, email, mobile? } — edit own profile. */
    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            // Mobile is also a login id, so it must stay unique.
            'mobile' => ['nullable', 'string', 'max:30', Rule::unique('users', 'mobile')->ignore($user->id)],
        ]);
        $validated['name'] = trim($validated['name']);
        $validated['email'] = Str::lower(trim($validated['email']));
        $mobile = preg_replace('/\s+/', '', (string) ($validated['mobile'] ?? ''));
        $validated['mobile'] = $mobile !== '' ? $mobile : null;

        $old = $user->only(['name', 'email', 'mobile']);
        if ($user->email !== $validated['email']) {
            $user->forceFill(['email_verified_at' => null]);
        }
        $user->update($validated);
        $new = $user->only(['name', 'email', 'mobile']);

        $changed = array_keys(array_filter($new, fn($v, $k) => (string) $v !== (string) $old[$k], ARRAY_FILTER_USE_BOTH));
        if ($changed) {
            ActivityLogger::log(
                module: 'profile',
                action: 'updated',
                description: "Updated profile for {$user->name} (mobile app)",
                subject: $user,
                oldValues: array_intersect_key($old, array_flip($changed)),
                newValues: array_intersect_key($new, array_flip($changed)),
            );
        }

        return $this->ok(['user' => $this->userPayload($user->refresh())], 'Profile updated successfully.');
    }

    /**
     * PUT /me/password  { current_password, password, password_confirmation }
     * Signs out the user's other devices; this token stays valid.
     */
    public function updatePassword(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed', 'different:current_password'],
        ]);

        // Own limiter (5 wrong tries / minute); a route throttle would share
        // the counter with the group's general request limit.
        $throttleKey = 'api-password|' . $user->id;
        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            throw ValidationException::withMessages([
                'current_password' => trans('auth.throttle', [
                    'seconds' => RateLimiter::availableIn($throttleKey),
                    'minutes' => ceil(RateLimiter::availableIn($throttleKey) / 60),
                ]),
            ])->status(429);
        }

        if (!Hash::check($validated['current_password'], $user->password)) {
            RateLimiter::hit($throttleKey);

            throw ValidationException::withMessages([
                'current_password' => 'The current password is incorrect.',
            ]);
        }

        RateLimiter::clear($throttleKey);
        $user->update(['password' => Hash::make($validated['password'])]);
        $currentId = $user->currentAccessToken()?->id;
        $user->tokens()->when($currentId, fn($q) => $q->where('id', '!=', $currentId))->delete();

        ActivityLogger::log(
            module: 'profile',
            action: 'password-changed',
            description: "Changed password for {$user->name} (mobile app)",
            subject: $user,
            oldValues: ['password' => '********'],
            newValues: ['password' => 'Changed'],
        );

        return $this->ok(null, 'Password changed. Other devices have been signed out.');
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
