<?php

declare(strict_types=1);

namespace App\Domains\Tenancy\Middleware;

use App\Domains\Tenancy\Context\ExecutionContext;
use App\Domains\Tenancy\Context\TenantContextManager;
use App\Domains\Tenancy\Models\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves and verifies tenant context.
 * X-Tenant-ID is treated strictly as an untrusted hint, never proof of authorisation.
 */
final class ResolveTenantContext
{
    public function __construct(
        private readonly TenantContextManager $contextManager
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $mode = config('hams.deployment_mode', 'standalone');
        $requestedTenantHeader = $request->header('X-Tenant-ID');

        if ($mode === 'standalone') {
            $tenant = Tenant::query()->where('mode', 'standalone')->first();
            if ($tenant === null) {
                return response()->json([
                    'error' => [
                        'code' => 'STANDALONE_TENANT_NOT_INITIALIZED',
                        'message' => 'Standalone tenant has not been seeded.',
                    ],
                ], 503);
            }

            if (! $tenant->isActive()) {
                return response()->json([
                    'error' => [
                        'code' => 'TENANT_SUSPENDED',
                        'message' => 'Tenant account is not active.',
                    ],
                ], 403);
            }

            if ($requestedTenantHeader !== null && (int) $requestedTenantHeader !== $tenant->id) {
                return response()->json([
                    'error' => [
                        'code' => 'CROSS_TENANT_FORBIDDEN',
                        'message' => 'Requested tenant does not match authorized context.',
                    ],
                ], 403);
            }

            $this->contextManager->set(new ExecutionContext(
                tenantId: $tenant->id,
                organisationId: $request->header('X-Organisation-ID') ? (int) $request->header('X-Organisation-ID') : null,
                actingUserId: $user?->id,
                dbConnectionKey: $tenant->db_connection_key,
                isStandalone: true,
            ));

            return $next($request);
        }

        // Multi-tenant SaaS mode: verify authenticated user owns/belongs to requested tenant
        $targetTenantId = $requestedTenantHeader !== null
            ? (int) $requestedTenantHeader
            : ($user?->primary_tenant_id);

        if ($targetTenantId === null) {
            return response()->json([
                'error' => [
                    'code' => 'TENANT_CONTEXT_REQUIRED',
                    'message' => 'A valid tenant context is required.',
                ],
            ], 400);
        }

        if ($user !== null && ! $user->is_super_admin && (int) $user->primary_tenant_id !== $targetTenantId) {
            return response()->json([
                'error' => [
                    'code' => 'CROSS_TENANT_FORBIDDEN',
                    'message' => 'User is not authorized for the requested tenant.',
                ],
            ], 403);
        }

        $tenant = Tenant::query()->find($targetTenantId);
        if ($tenant === null || ! $tenant->isActive()) {
            return response()->json([
                'error' => [
                    'code' => 'TENANT_SUSPENDED',
                    'message' => 'Tenant is inactive or does not exist.',
                ],
            ], 403);
        }

        $this->contextManager->set(new ExecutionContext(
            tenantId: $tenant->id,
            organisationId: $request->header('X-Organisation-ID') ? (int) $request->header('X-Organisation-ID') : null,
            actingUserId: $user?->id,
            dbConnectionKey: $tenant->db_connection_key,
            isStandalone: false,
        ));

        return $next($request);
    }
}
