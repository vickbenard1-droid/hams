<?php

declare(strict_types=1);

namespace App\Domains\Billing\Controllers;

use App\Domains\Billing\Services\PaymentWebhookService;
use App\Domains\Billing\Services\SystemMailerService;
use App\Domains\Tenancy\Context\TenantContextManager;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

final class BillingController extends Controller
{
    public function plans(): JsonResponse
    {
        return response()->json([
            'data' => DB::table('subscription_plans')->where('is_active', true)->orderBy('price')->get(),
        ]);
    }

    public function getPaymentSettings(Request $request, PaymentWebhookService $svc): JsonResponse
    {
        if (! $request->user()?->is_super_admin) {
            return response()->json(['error' => ['code' => 'SUPER_ADMIN_ONLY', 'message' => 'Super Administrator access required.']], 403);
        }

        return response()->json([
            'data' => [
                'paystack_public_key' => $svc->getSetting('paystack_public_key', (string) env('PAYSTACK_PUBLIC_KEY', '')),
                'paystack_secret_configured' => $svc->getSetting('paystack_secret_key', (string) env('PAYSTACK_SECRET_KEY', '')) !== '',
                'stripe_public_key' => $svc->getSetting('stripe_public_key', (string) env('STRIPE_PUBLIC_KEY', '')),
                'stripe_secret_configured' => $svc->getSetting('stripe_secret_key', (string) env('STRIPE_SECRET_KEY', '')) !== '',
                'stripe_webhook_configured' => $svc->getSetting('stripe_webhook_secret', (string) env('STRIPE_WEBHOOK_SECRET', '')) !== '',
            ],
        ]);
    }

    public function savePaymentSettings(Request $request): JsonResponse
    {
        if (! $request->user()?->is_super_admin) {
            return response()->json(['error' => ['code' => 'SUPER_ADMIN_ONLY', 'message' => 'Super Administrator access required.']], 403);
        }

        $v = $request->validate([
            'paystack_public_key' => ['nullable', 'string', 'max:255'],
            'paystack_secret_key' => ['nullable', 'string', 'max:255'],
            'stripe_public_key' => ['nullable', 'string', 'max:255'],
            'stripe_secret_key' => ['nullable', 'string', 'max:255'],
            'stripe_webhook_secret' => ['nullable', 'string', 'max:255'],
        ]);

        $map = [
            'paystack_public_key' => false,
            'paystack_secret_key' => true,
            'stripe_public_key' => false,
            'stripe_secret_key' => true,
            'stripe_webhook_secret' => true,
        ];

        foreach ($map as $key => $encrypt) {
            if (! empty($v[$key])) {
                DB::table('system_settings')->updateOrInsert(
                    ['setting_key' => $key],
                    [
                        'setting_value' => $encrypt ? Crypt::encryptString($v[$key]) : $v[$key],
                        'is_encrypted' => $encrypt,
                        'updated_at' => now(),
                        'created_at' => now(),
                    ]
                );
            }
        }

        return response()->json(['status' => 'saved']);
    }

    public function getPlatformStats(Request $request): JsonResponse
    {
        abort_unless($request->user()?->is_super_admin, 403, 'Super Administrator privileges required.');

        $totalIndividuals = DB::table('users')->where('is_super_admin', false)->count();
        $totalOrganisations = DB::table('organisations')->count();

        $subscribedTenantIds = DB::table('subscriptions')
            ->whereIn('status', ['active', 'trialing'])
            ->distinct()
            ->pluck('tenant_id')
            ->all();

        $customerTenantIds = DB::table('users')
            ->where('is_super_admin', false)
            ->whereNotNull('primary_tenant_id')
            ->distinct()
            ->pluck('primary_tenant_id')
            ->all();

        $subscribedCount = count(array_intersect($customerTenantIds, $subscribedTenantIds));
        $unsubscribedCount = max(0, count($customerTenantIds) - $subscribedCount);

        $orgCountsByUser = DB::table('organisation_users')
            ->where('status', 'active')
            ->select('user_id', DB::raw('COUNT(DISTINCT organisation_id) as cnt'))
            ->groupBy('user_id')
            ->pluck('cnt', 'user_id')
            ->all();

        $recentUsers = DB::table('users')
            ->leftJoin('tenants', 'tenants.id', '=', 'users.primary_tenant_id')
            ->select('users.id', 'users.name', 'users.email', 'users.is_super_admin', 'users.primary_tenant_id', 'users.created_at', 'tenants.name as tenant_name')
            ->orderByDesc('users.id')
            ->limit(15)
            ->get()
            ->map(function ($u) use ($subscribedTenantIds, $orgCountsByUser) {
                $isSub = $u->is_super_admin || in_array($u->primary_tenant_id, $subscribedTenantIds, true);
                return [
                    'id' => $u->id,
                    'name' => $u->name,
                    'email' => $u->email,
                    'tenant_name' => $u->tenant_name ?? '—',
                    'organisations_count' => (int) ($orgCountsByUser[$u->id] ?? 0),
                    'status' => $u->is_super_admin ? 'super_admin' : ($isSub ? 'subscribed' : 'unsubscribed'),
                    'created_at' => $u->created_at,
                ];
            })
            ->all();

        $allOrgs = DB::table('organisations')
            ->select('id', 'tenant_id', 'legal_name')
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->all();

        return response()->json([
            'data' => [
                'total_individuals' => $totalIndividuals,
                'total_organisations' => $totalOrganisations,
                'subscribed_count' => $subscribedCount,
                'unsubscribed_count' => $unsubscribedCount,
                'recent_users' => $recentUsers,
                'organisations' => $allOrgs,
            ],
        ]);
    }

    public function activateManualSubscription(Request $request): JsonResponse
    {
        abort_unless($request->user()?->is_super_admin, 403, 'Super Administrator privileges required.');

        $validated = $request->validate([
            'target_type' => ['required', 'string', 'in:user,organisation'],
            'target_id' => ['required', 'integer'],
            'plan_id' => ['required', 'integer'],
            'payment_method' => ['required', 'string', 'in:cash,bank_transfer'],
            'reference' => ['nullable', 'string', 'max:120'],
            'duration_days' => ['nullable', 'integer', 'min:1', 'max:1825'],
        ]);

        if ($validated['target_type'] === 'user') {
            $user = DB::table('users')->where('id', $validated['target_id'])->first();
            if (!$user || !$user->primary_tenant_id) {
                return response()->json(['message' => 'Selected user or tenant not found.'], 404);
            }
            $tenantId = (int) $user->primary_tenant_id;
            $targetLabel = "{$user->name} ({$user->email})";

            // If this user shares the default standalone tenant with other users, isolate them into their own tenant
            $sharedTenantUsers = DB::table('users')
                ->where('primary_tenant_id', $tenantId)
                ->where('is_super_admin', false)
                ->count();
            if ($sharedTenantUsers > 1) {
                $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $user->name)) . '-' . $user->id . '-' . random_int(100, 999);
                $newTenantId = DB::table('tenants')->insertGetId([
                    'uuid' => (string) \Illuminate\Support\Str::uuid(),
                    'slug' => $slug,
                    'name' => $user->name,
                    'mode' => 'saas',
                    'status' => 'active',
                    'db_tier' => 'shared',
                    'db_connection_key' => 'shared',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                DB::table('users')->where('id', $user->id)->update(['primary_tenant_id' => $newTenantId, 'updated_at' => now()]);
                $userOrgIds = DB::table('organisation_users')->where('user_id', $user->id)->pluck('organisation_id')->all();
                if (!empty($userOrgIds)) {
                    DB::table('organisations')->whereIn('id', $userOrgIds)->update(['tenant_id' => $newTenantId, 'updated_at' => now()]);
                    DB::table('organisation_users')->where('user_id', $user->id)->update(['tenant_id' => $newTenantId, 'updated_at' => now()]);
                }
                $tenantId = $newTenantId;
            }
        } else {
            $org = DB::table('organisations')->where('id', $validated['target_id'])->first();
            if (!$org) {
                return response()->json(['message' => 'Selected organisation not found.'], 404);
            }
            $tenantId = (int) $org->tenant_id;
            $targetLabel = $org->legal_name;
        }

        $plan = DB::table('subscription_plans')->where('id', $validated['plan_id'])->first();
        if (!$plan) {
            return response()->json(['message' => 'Selected subscription plan not found.'], 404);
        }

        $days = $validated['duration_days'] ?? ($plan->billing_cycle === 'annual' ? 365 : 30);
        $now = now();
        $endsAt = now()->addDays((int) $days);

        $existingSub = DB::table('subscriptions')->where('tenant_id', $tenantId)->first();
        if ($existingSub) {
            DB::table('subscriptions')->where('id', $existingSub->id)->update([
                'plan_id' => $plan->id,
                'status' => 'active',
                'current_period_start' => $now,
                'current_period_end' => $endsAt,
                'updated_at' => $now,
            ]);
            $subId = (int) $existingSub->id;
        } else {
            $subId = DB::table('subscriptions')->insertGetId([
                'tenant_id' => $tenantId,
                'plan_id' => $plan->id,
                'status' => 'active',
                'current_period_start' => $now,
                'current_period_end' => $endsAt,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $ref = trim((string) ($validated['reference'] ?? ''));
        if ($ref === '') {
            $ref = 'MANUAL-' . strtoupper($validated['payment_method']) . '-' . $now->format('YmdHis');
        }

        // Send subscription confirmation email to the user(s) of this tenant
        $recipientUser = $validated['target_type'] === 'user'
            ? DB::table('users')->where('id', $validated['target_id'])->first()
            : DB::table('users')->where('primary_tenant_id', $tenantId)->where('is_super_admin', false)->first();

        if ($recipientUser && !empty($recipientUser->email)) {
            app(SystemMailerService::class)->sendSubscriptionActivatedEmail(
                toEmail: $recipientUser->email,
                userName: $recipientUser->name,
                planName: $plan->name,
                validUntil: $endsAt->toDateString(),
                paymentMethod: $validated['payment_method'],
                reference: $ref,
            );
        }

        return response()->json([
            'message' => "Subscription activated for {$targetLabel} via " . strtoupper(str_replace('_', ' ', $validated['payment_method'])) . " (Ref: {$ref}). Access granted until {$endsAt->toDateString()}.",
            'data' => [
                'subscription_id' => $subId,
                'tenant_id' => $tenantId,
                'plan_name' => $plan->name,
                'payment_method' => $validated['payment_method'],
                'reference' => $ref,
                'status' => 'active',
                'valid_until' => $endsAt->toDateString(),
            ],
        ]);
    }

    public function getSmtpSettings(Request $request): JsonResponse
    {
        abort_unless($request->user()?->is_super_admin, 403, 'Super Administrator privileges required.');

        $keys = ['smtp.host', 'smtp.port', 'smtp.username', 'smtp.password', 'smtp.encryption', 'smtp.from_address', 'smtp.from_name'];
        $rows = DB::table('system_settings')->whereIn('setting_key', $keys)->get()->keyBy('setting_key');

        return response()->json([
            'data' => [
                'smtp_host' => $rows->get('smtp.host')->setting_value ?? '',
                'smtp_port' => $rows->get('smtp.port')->setting_value ?? '587',
                'smtp_username' => $rows->get('smtp.username')->setting_value ?? '',
                'smtp_password_configured' => $rows->has('smtp.password') && !empty($rows->get('smtp.password')->setting_value),
                'smtp_encryption' => $rows->get('smtp.encryption')->setting_value ?? 'tls',
                'smtp_from_address' => $rows->get('smtp.from_address')->setting_value ?? '',
                'smtp_from_name' => $rows->get('smtp.from_name')->setting_value ?? 'HAMS Enterprise',
            ],
        ]);
    }

    public function saveSmtpSettings(Request $request): JsonResponse
    {
        abort_unless($request->user()?->is_super_admin, 403, 'Super Administrator privileges required.');

        $v = $request->validate([
            'smtp_host' => ['required', 'string', 'max:255'],
            'smtp_port' => ['required', 'string', 'max:10'],
            'smtp_username' => ['nullable', 'string', 'max:255'],
            'smtp_password' => ['nullable', 'string', 'max:255'],
            'smtp_encryption' => ['nullable', 'string', 'in:tls,ssl,none'],
            'smtp_from_address' => ['required', 'email', 'max:255'],
            'smtp_from_name' => ['nullable', 'string', 'max:120'],
        ]);

        $plainMap = [
            'smtp_host' => 'smtp.host',
            'smtp_port' => 'smtp.port',
            'smtp_username' => 'smtp.username',
            'smtp_encryption' => 'smtp.encryption',
            'smtp_from_address' => 'smtp.from_address',
            'smtp_from_name' => 'smtp.from_name',
        ];
        foreach ($plainMap as $field => $key) {
            if (array_key_exists($field, $v)) {
                DB::table('system_settings')->updateOrInsert(
                    ['setting_key' => $key],
                    ['setting_value' => (string) ($v[$field] ?? ''), 'is_encrypted' => false, 'updated_at' => now(), 'created_at' => now()]
                );
            }
        }

        if (!empty($v['smtp_password']) && trim((string) $v['smtp_password']) !== '') {
            DB::table('system_settings')->updateOrInsert(
                ['setting_key' => 'smtp.password'],
                ['setting_value' => Crypt::encryptString(trim((string) $v['smtp_password'])), 'is_encrypted' => true, 'updated_at' => now(), 'created_at' => now()]
            );
        }

        return response()->json(['message' => 'SMTP mail settings saved securely (password AES-256 encrypted).']);
    }

    public function setDeploymentMode(Request $request): JsonResponse
    {
        abort_unless($request->user()?->is_super_admin, 403, 'Super Administrator privileges required.');

        $validated = $request->validate([
            'mode' => ['required', 'string', 'in:saas,standalone'],
        ]);

        DB::table('system_settings')->updateOrInsert(
            ['setting_key' => 'platform.deployment_mode'],
            [
                'setting_value' => $validated['mode'],
                'is_encrypted' => false,
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );

        config(['hams.deployment_mode' => $validated['mode']]);

        return response()->json([
            'message' => 'Platform Operating Mode switched to ' . strtoupper($validated['mode']) . ' immediately.',
            'data' => ['mode' => $validated['mode']],
        ]);
    }

    public function updatePlan(Request $request, int $plan): JsonResponse
    {
        abort_unless($request->user()?->is_super_admin, 403, 'Super Administrator privileges required.');

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'price' => ['required', 'numeric', 'min:0'],
            'currency_code' => ['sometimes', 'string', 'size:3'],
            'billing_cycle' => ['sometimes', 'string', 'in:monthly,annual'],
            'trial_days' => ['sometimes', 'integer', 'min:0', 'max:365'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $update = [
            'price' => number_format((float) $validated['price'], 4, '.', ''),
            'updated_at' => now(),
        ];
        if (isset($validated['name'])) {
            $update['name'] = trim($validated['name']);
        }
        if (isset($validated['currency_code'])) {
            $update['currency_code'] = strtoupper($validated['currency_code']);
        }
        if (isset($validated['billing_cycle'])) {
            $update['billing_cycle'] = $validated['billing_cycle'];
        }
        if (isset($validated['trial_days'])) {
            $update['trial_days'] = (int) $validated['trial_days'];
        }
        if (isset($validated['is_active'])) {
            $update['is_active'] = (bool) $validated['is_active'];
        }

        $affected = DB::table('subscription_plans')->where('id', $plan)->update($update);
        if ($affected === 0) {
            return response()->json(['message' => 'Subscription plan not found.'], 404);
        }

        return response()->json([
            'message' => 'Subscription plan price updated.',
            'data' => DB::table('subscription_plans')->find($plan),
        ]);
    }

    public function checkout(Request $request, TenantContextManager $ctxMgr, PaymentWebhookService $svc): JsonResponse
    {
        $ctx = $ctxMgr->require();
        $v = $request->validate([
            'plan_code' => ['required', 'string'],
            'gateway' => ['required', 'in:paystack,stripe'],
        ]);

        $plan = DB::table('subscription_plans')->where('code', $v['plan_code'])->firstOrFail();
        $user = $request->user();

        if ($v['gateway'] === 'paystack') {
            $secret = $svc->getSetting('paystack_secret_key', (string) env('PAYSTACK_SECRET_KEY', ''));
            if ($secret === '') {
                return response()->json([
                    'error' => ['code' => 'PAYSTACK_KEY_NOT_CONFIGURED', 'message' => 'Configure Paystack Secret Key in Super Admin Console.'],
                ], 503);
            }

            $resp = Http::withToken($secret)->post('https://api.paystack.co/transaction/initialize', [
                'email' => $user->email,
                'amount' => (int) round((float) $plan->price * 100),
                'currency' => $plan->currency_code,
                'metadata' => ['tenant_id' => $ctx->tenantId, 'plan_code' => $plan->code],
            ]);

            return response()->json(['gateway' => 'paystack', 'data' => $resp->json()], $resp->status());
        }

        $stripeSecret = $svc->getSetting('stripe_secret_key', (string) env('STRIPE_SECRET_KEY', ''));
        if ($stripeSecret === '') {
            return response()->json([
                'error' => ['code' => 'STRIPE_KEY_NOT_CONFIGURED', 'message' => 'Configure Stripe Secret Key in Super Admin Console.'],
            ], 503);
        }

        return response()->json(['gateway' => 'stripe', 'status' => 'ready', 'plan' => $plan->code]);
    }

    public function paystackWebhook(Request $request, PaymentWebhookService $webhooks): JsonResponse
    {
        $rawBody = $request->getContent();
        if (! $webhooks->verifyPaystackSignature($rawBody, $request->header('x-paystack-signature'))) {
            return response()->json(['error' => ['code' => 'INVALID_WEBHOOK_SIGNATURE', 'message' => 'Invalid Paystack HMAC signature.']], 401);
        }

        $payload = json_decode($rawBody, true) ?? [];
        if (($payload['event'] ?? '') === 'charge.success') {
            $meta = $payload['data']['metadata'] ?? [];
            if (! empty($meta['tenant_id']) && ! empty($meta['plan_code'])) {
                $webhooks->activateSubscription((int) $meta['tenant_id'], (string) $meta['plan_code'], 'paystack');
            }
        }

        return response()->json(['received' => true]);
    }

    public function stripeWebhook(Request $request, PaymentWebhookService $webhooks): JsonResponse
    {
        $rawBody = $request->getContent();
        if (! $webhooks->verifyStripeSignature($rawBody, $request->header('Stripe-Signature'))) {
            return response()->json(['error' => ['code' => 'INVALID_WEBHOOK_SIGNATURE', 'message' => 'Invalid Stripe HMAC signature.']], 401);
        }

        $payload = json_decode($rawBody, true) ?? [];
        if (($payload['type'] ?? '') === 'checkout.session.completed') {
            $meta = $payload['data']['object']['metadata'] ?? [];
            if (! empty($meta['tenant_id']) && ! empty($meta['plan_code'])) {
                $webhooks->activateSubscription((int) $meta['tenant_id'], (string) $meta['plan_code'], 'stripe');
            }
        }

        return response()->json(['received' => true]);
    }
}
