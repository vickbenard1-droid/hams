<?php

declare(strict_types=1);

namespace App\Domains\Billing\Services;

use Illuminate\Support\Facades\DB;

/**
 * Dual-mode FeatureGate:
 * - standalone mode: unlimited local entitlements.
 * - saas mode: enforces active subscription & plan_features limits.
 */
final class FeatureGateService
{
    public function canUseFeature(int $tenantId, string $featureKey, int $currentUsage = 0): bool
    {
        if (config('hams.deployment_mode', 'standalone') === 'standalone') {
            return true;
        }

        $sub = DB::table('subscriptions')
            ->where('tenant_id', $tenantId)
            ->whereIn('status', ['trialing', 'active'])
            ->orderByDesc('id')
            ->first();

        if ($sub === null) {
            return false;
        }

        $feature = DB::table('plan_features')
            ->where('plan_id', $sub->plan_id)
            ->where('feature_key', $featureKey)
            ->first();

        if ($feature === null || ! $feature->is_enabled) {
            return false;
        }

        if ($feature->limit_value === null) {
            return true;
        }

        return $currentUsage < (int) $feature->limit_value;
    }
}
