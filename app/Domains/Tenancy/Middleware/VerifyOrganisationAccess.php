<?php

declare(strict_types=1);

namespace App\Domains\Tenancy\Middleware;

use App\Domains\Tenancy\Context\ExecutionContext;
use App\Domains\Tenancy\Context\TenantContextManager;
use App\Domains\Tenancy\Models\Organisation;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Verifies user membership in organisation_users OR an active, unexpired,
 * non-revoked cross-tenant client_delegation + client_staff_assignment.
 */
final class VerifyOrganisationAccess
{
    public function __construct(
        private readonly TenantContextManager $contextManager
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $orgId = (int) ($request->route('organisation') ?? $request->header('X-Organisation-ID'));

        if ($user === null || $orgId <= 0) {
            return response()->json([
                'error' => ['code' => 'ORGANISATION_CONTEXT_REQUIRED', 'message' => 'Valid organisation context required.'],
            ], 400);
        }

        $org = Organisation::query()->find($orgId);
        if ($org === null || ! $org->is_active) {
            return response()->json([
                'error' => ['code' => 'ORGANISATION_NOT_FOUND', 'message' => 'Organisation not found or inactive.'],
            ], 404);
        }

        // 1. Direct membership in organisation_users
        $directMember = DB::table('organisation_users')
            ->where('organisation_id', $org->id)
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->exists();

        if ($directMember) {
            $ctx = $this->contextManager->get();
            $this->contextManager->set(new ExecutionContext(
                tenantId: $org->tenant_id,
                organisationId: $org->id,
                actingUserId: $user->id,
                dbConnectionKey: $ctx?->dbConnectionKey ?? 'shared',
                delegationId: null,
                isStandalone: $ctx?->isStandalone ?? false,
            ));

            return $next($request);
        }

        // 2. Active, unexpired, non-revoked Cross-Tenant Firm Delegation
        $delegation = DB::table('client_delegations as cd')
            ->join('client_staff_assignments as csa', 'csa.delegation_id', '=', 'cd.id')
            ->join('firm_staff as fs', 'fs.id', '=', 'csa.firm_staff_id')
            ->where('cd.client_organisation_uuid', $org->uuid)
            ->where('cd.status', 'active')
            ->whereNull('cd.revoked_at')
            ->where('cd.expires_at', '>', now())
            ->where('csa.is_active', true)
            ->where('fs.user_id', $user->id)
            ->where('fs.is_active', true)
            ->select('cd.id as delegation_id', 'cd.firm_id')
            ->first();

        if ($delegation !== null) {
            DB::table('client_access_logs')->insert([
                'tenant_id' => $org->tenant_id,
                'organisation_id' => $org->id,
                'delegation_id' => $delegation->delegation_id,
                'firm_id' => $delegation->firm_id,
                'user_id' => $user->id,
                'action' => $request->method().' '.$request->path(),
                'ip_address' => $request->ip() ?? '127.0.0.1',
                'accessed_at' => now(),
            ]);

            $this->contextManager->set(new ExecutionContext(
                tenantId: $org->tenant_id,
                organisationId: $org->id,
                actingUserId: $user->id,
                dbConnectionKey: 'shared',
                delegationId: (int) $delegation->delegation_id,
                isStandalone: false,
            ));

            return $next($request);
        }

        return response()->json([
            'error' => ['code' => 'ORGANISATION_ACCESS_DENIED', 'message' => 'Not authorized to access this organisation.'],
        ], 403);
    }
}
