<?php

declare(strict_types=1);

namespace App\Domains\Billing\Services;

use Illuminate\Support\Facades\DB;

final class PaymentWebhookService
{
    public function verifyPaystackSignature(string $rawBody, ?string $signature): bool
    {
        $secret = (string) config('services.paystack.secret_key', env('PAYSTACK_SECRET_KEY', ''));
        if ($secret === '' || empty($signature)) {
            return false;
        }

        return hash_equals(hash_hmac('sha512', $rawBody, $secret), $signature);
    }

    public function verifyStripeSignature(string $rawBody, ?string $sigHeader): bool
    {
        $secret = (string) config('services.stripe.webhook_secret', env('STRIPE_WEBHOOK_SECRET', ''));
        if ($secret === '' || empty($sigHeader)) {
            return false;
        }

        // Parse t=timestamp,v1=signature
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

    /**
     * Idempotently activates or renews a tenant subscription from a verified webhook event.
     */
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

        $id = DB::table('subscriptions')->insertGetId([
            'tenant_id' => $tenantId,
            'plan_id' => $plan->id,
            'status' => 'active',
            'current_period_start' => now(),
            'current_period_end' => $plan->billing_cycle === 'annual' ? now()->addYear() : now()->addMonth(),
            'gateway' => $gateway,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table('subscriptions')->find($id);
    }
}
