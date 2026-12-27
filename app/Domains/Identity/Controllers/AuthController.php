<?php

declare(strict_types=1);

namespace App\Domains\Identity\Controllers;

use App\Domains\Billing\Services\SystemMailerService;
use App\Domains\Tenancy\Context\TenantContextManager;
use App\Domains\Tenancy\Models\Tenant;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

final class AuthController extends Controller
{
    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', Password::min(12)],
            'tenant_name' => ['nullable', 'string', 'max:200'],
        ]);

        $mode = config('hams.deployment_mode', 'standalone');
        if ($mode === 'standalone') {
            $tenant = Tenant::query()->where('mode', 'standalone')->firstOrFail();
        } else {
            $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $validated['tenant_name'] ?? $validated['name'])).'-'.random_int(1000, 9999);
            $tenant = Tenant::query()->create([
                'slug' => $slug,
                'name' => $validated['tenant_name'] ?? $validated['name'],
                'mode' => 'saas',
                'status' => 'active',
                'db_tier' => 'shared',
                'db_connection_key' => 'shared',
            ]);
        }

        $user = User::query()->create([
            'primary_tenant_id' => $tenant->id,
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => $validated['password'],
            'is_active' => true,
        ]);

        $token = $user->createToken('hams-api')->plainTextToken;

        $mailer = app(SystemMailerService::class);
        $mailer->sendWelcomeEmail($user->email, $user->name);
        if (!$user->is_super_admin) {
            $mailer->sendSubscriptionEncouragementEmail($user->email, $user->name);
        }

        return response()->json([
            'user' => $user,
            'tenant' => $tenant,
            'token' => $token,
            'has_active_subscription' => $this->hasActiveSubscription($user),
        ], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::query()->where('email', $validated['email'])->first();

        if ($user === null) {
            return response()->json([
                'error' => ['code' => 'INVALID_CREDENTIALS', 'message' => 'Invalid email or password.'],
            ], 401);
        }

        if (! $user->is_active) {
            return response()->json([
                'error' => ['code' => 'ACCOUNT_DISABLED', 'message' => 'Account is disabled.'],
            ], 403);
        }

        if ($user->locked_until !== null && $user->locked_until->isFuture()) {
            return response()->json([
                'error' => ['code' => 'ACCOUNT_LOCKED', 'message' => 'Account temporarily locked due to failed login attempts.'],
            ], 423);
        }

        if (! Hash::check($validated['password'], $user->password)) {
            $attempts = $user->failed_login_attempts + 1;
            $user->forceFill([
                'failed_login_attempts' => $attempts,
                'locked_until' => $attempts >= 5 ? now()->addMinutes(15) : null,
            ])->save();

            return response()->json([
                'error' => ['code' => 'INVALID_CREDENTIALS', 'message' => 'Invalid email or password.'],
            ], 401);
        }

        $user->forceFill([
            'failed_login_attempts' => 0,
            'locked_until' => null,
            'last_login_at' => now(),
        ])->save();

        $token = $user->createToken('hams-api')->plainTextToken;

        return response()->json([
            'user' => $user,
            'token' => $token,
            'has_active_subscription' => $this->hasActiveSubscription($user),
            'subscription_plan_code' => $this->getActivePlanCode($user),
        ]);
    }

    public function me(Request $request, TenantContextManager $contextManager): JsonResponse
    {
        $ctx = $contextManager->require();
        $user = $request->user();

        return response()->json([
            'user' => $user,
            'has_active_subscription' => $this->hasActiveSubscription($user),
            'subscription_plan_code' => $this->getActivePlanCode($user),
            'context' => [
                'tenant_id' => $ctx->tenantId,
                'organisation_id' => $ctx->organisationId,
                'db_connection_key' => $ctx->dbConnectionKey,
                'is_standalone' => $ctx->isStandalone,
            ],
        ]);
    }

    private function hasActiveSubscription(?User $user): bool
    {
        if ($user === null) {
            return false;
        }
        if ($user->is_super_admin || config('hams.deployment_mode', 'standalone') !== 'saas') {
            return true;
        }

        return DB::table('subscriptions')
            ->where('tenant_id', $user->primary_tenant_id)
            ->whereIn('status', ['active', 'trialing'])
            ->exists();
    }

    private function getActivePlanCode(?User $user): ?string
    {
        if ($user === null || $user->is_super_admin) {
            return null;
        }

        $code = DB::table('subscriptions as s')
            ->join('subscription_plans as sp', 'sp.id', '=', 's.plan_id')
            ->where('s.tenant_id', $user->primary_tenant_id)
            ->whereIn('s.status', ['active', 'trialing'])
            ->value('sp.code');

        return $code !== null ? strtolower((string) $code) : null;
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()?->currentAccessToken()?->delete();

        return response()->json(['status' => 'logged_out']);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
        ]);

        $user = User::query()->where('email', strtolower(trim($validated['email'])))->first();
        if ($user !== null) {
            $plainToken = Str::random(48);
            DB::table('password_reset_tokens')->updateOrInsert(
                ['email' => $user->email],
                [
                    'token' => Hash::make($plainToken),
                    'created_at' => now(),
                ]
            );

            app(SystemMailerService::class)->sendPasswordResetEmail($user->email, $user->name, $plainToken);
        }

        return response()->json([
            'message' => 'If an account exists with that email, a password reset link has been sent.',
        ]);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'token' => ['required', 'string'],
            'password' => ['required', 'string', Password::min(12), 'confirmed'],
        ]);

        $email = strtolower(trim($validated['email']));
        $record = DB::table('password_reset_tokens')->where('email', $email)->first();

        if (
            $record === null
            || !Hash::check($validated['token'], (string) $record->token)
            || now()->diffInMinutes($record->created_at, true) > 60
        ) {
            return response()->json([
                'error' => ['code' => 'INVALID_RESET_TOKEN', 'message' => 'This password reset link or token is invalid or has expired.'],
            ], 422);
        }

        $user = User::query()->where('email', $email)->first();
        if ($user === null) {
            return response()->json([
                'error' => ['code' => 'USER_NOT_FOUND', 'message' => 'Account not found.'],
            ], 404);
        }

        $user->forceFill([
            'password' => $validated['password'],
            'failed_login_attempts' => 0,
            'locked_until' => null,
        ])->save();

        $user->tokens()->delete();
        DB::table('password_reset_tokens')->where('email', $email)->delete();

        return response()->json([
            'message' => 'Your password has been reset successfully. You can now sign in with your new password.',
        ]);
    }
}
