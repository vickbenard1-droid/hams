<?php

declare(strict_types=1);

namespace App\Domains\Billing\Controllers;

use App\Domains\Billing\Services\PaymentWebhookService;
use App\Domains\Tenancy\Context\TenantContextManager;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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

    public function checkout(Request $request, TenantContextManager $ctxMgr): JsonResponse
    {
        $ctx = $ctxMgr->require();
        $v = $request->validate([
            'plan_code' => ['required', 'string'],
            'gateway' => ['required', 'in:paystack,stripe'],
        ]);

        $plan = DB::table('subscription_plans')->where('code', $v['plan_code'])->firstOrFail();
        $user = $request->user();

        if ($v['gateway'] === 'paystack') {
            $secret = (string) env('PAYSTACK_SECRET_KEY', '');
            if ($secret === '') {
                return response()->json([
                    'error' => ['code' => 'PAYSTACK_KEY_NOT_CONFIGURED', 'message' => 'Set PAYSTACK_SECRET_KEY in .env to initialize live Paystack checkout.'],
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

        $stripeSecret = (string) env('STRIPE_SECRET_KEY', '');
        if ($stripeSecret === '') {
            return response()->json([
                'error' => ['code' => 'STRIPE_KEY_NOT_CONFIGURED', 'message' => 'Set STRIPE_SECRET_KEY in .env to initialize live Stripe checkout.'],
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
