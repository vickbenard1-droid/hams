<?php

declare(strict_types=1);

namespace App\Domains\Billing\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Throwable;

final class PaymentWebhookService
{
    public function getSetting(string $key, string $envFallback = ''): string
    {
        $row = DB::table('system_settings')->where('setting_key', $key)->first();
        if ($row !== null && ! empty($row->setting_value)) {
            if ($row->is_encrypted) {
                try {
                    return Crypt::decryptString((string) $row->setting_value);
                } catch (Throwable) {
                    return $envFallback;
                }
            }

            return (string) $row->setting_value;
        }

        return $envFallback;
    }

    public function verifyPaystackSignature(string $rawBody, ?string $signature): bool
    {
        $secret = $this->getSetting(
            'paystack_secret_key',
            (string) config('services.paystack.secret_key', env('PAYSTACK_SECRET_KEY', ''))
        );
        if ($secret === '' || empty($signature)) {
            return false;
        }

        return hash_equals(hash_hmac('sha512', $rawBody, $secret), $signature);
    }

    public function verifyStripeSignature(string $rawBody, ?string $sigHeader): bool
    {
        $secret = $this->getSetting(
            'stripe_webhook_secret',
            (string) config('services.stripe.webhook_secret', env('STRIPE_WEBHOOK_SECRET', ''))
        );
        if ($secret === '' || empty($sigHeader)) {
            return false;
        }

        $parts = [];
        foreach (explode(',', $sigHeader) as $pair) {
            [$k, $v] = array_pad(explode('=', trim($pair), 2), 2, '');
            $parts[$k] = $v;
        }

        if (empty($parts['t']) || empty($parts['v1'])) {
            return false;
        }

        $expected = hash_hmac('sha256', "{$parts['t']}.{$rawBody}", $secret);

        return hash_equals($expected, $parts['v1']);
    }

    public function activateSubscription(int $tenantId, string $planCode, string $gateway): object
    {
        $plan = DB::table('subscription_plans')->where('code', $planCode)->firstOrFail();

        $existing = DB::table('subscriptions')
            ->where('tenant_id', $tenantId)
            ->where('plan_id', $plan->id)
            ->where('status', 'active')
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $endsAt = $plan->billing_cycle === 'annual' ? now()->addYear() : now()->addMonth();
        $id = DB::table('subscriptions')->insertGetId([
            'tenant_id' => $tenantId,
            'plan_id' => $plan->id,
            'status' => 'active',
            'current_period_start' => now(),
            'current_period_end' => $endsAt,
            'gateway' => $gateway,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $tenantUser = DB::table('users')
            ->where('primary_tenant_id', $tenantId)
            ->where('is_super_admin', false)
            ->first();
        if ($tenantUser && !empty($tenantUser->email)) {
            app(SystemMailerService::class)->sendSubscriptionActivatedEmail(
                toEmail: $tenantUser->email,
                userName: $tenantUser->name,
                planName: $plan->name,
                validUntil: $endsAt->toDateString(),
                paymentMethod: $gateway,
                reference: $reference,
            );
        }

        return DB::table('subscriptions')->find($id);
    }
}
