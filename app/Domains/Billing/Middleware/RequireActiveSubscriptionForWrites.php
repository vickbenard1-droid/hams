<?php

declare(strict_types=1);

namespace App\Domains\Billing\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class RequireActiveSubscriptionForWrites
{
    public function handle(Request $request, Closure $next): Response
    {
        // Only enforce subscription gating in SaaS mode
        if (config('hams.deployment_mode', 'standalone') !== 'saas' || !config('hams.enforce_subscription_writes', true)) {
            return $next($request);
        }

        // Allow read-only viewing so unsubscribed users can inspect their dashboard & screens
        if (in_array(strtoupper($request->method()), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $next($request);
        }

        $user = $request->user();
        if ($user === null) {
            return $next($request);
        }

        // Super Administrators are always exempt
        if ($user->is_super_admin) {
            return $next($request);
        }

        $hasActiveSub = DB::table('subscriptions')
            ->where('tenant_id', $user->primary_tenant_id)
            ->whereIn('status', ['active', 'trialing'])
            ->exists();

        if (!$hasActiveSub) {
            return response()->json([
                'error' => [
                    'code' => 'SUBSCRIPTION_REQUIRED',
                    'message' => 'An active subscription is required to perform actions. You can explore the dashboard in read-only mode, or subscribe to unlock your workspace.',
                ],
            ], 402);
        }

        return $next($request);
    }
}
