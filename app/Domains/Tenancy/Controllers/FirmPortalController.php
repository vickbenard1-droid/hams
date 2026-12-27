<?php

declare(strict_types=1);

namespace App\Domains\Tenancy\Controllers;

use App\Domains\Tenancy\Context\TenantContextManager;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class FirmPortalController extends Controller
{
    public function overview(Request $request): JsonResponse
    {
        $user = $request->user();

        $firms = DB::table('accounting_firms as af')
            ->join('firm_staff as fs', 'fs.firm_id', '=', 'af.id')
            ->where('fs.user_id', $user->id)
            ->where('fs.is_active', true)
            ->select('af.*', 'fs.firm_role')
            ->get();

        $firmIds = $firms->pluck('id')->all();

        $staff = empty($firmIds)
            ? collect()
            : DB::table('firm_staff as fs')
                ->join('users as u', 'u.id', '=', 'fs.user_id')
                ->join('accounting_firms as af', 'af.id', '=', 'fs.firm_id')
                ->whereIn('fs.firm_id', $firmIds)
                ->select('fs.id', 'fs.firm_id', 'af.firm_name', 'u.name', 'u.email', 'fs.firm_role', 'fs.is_active')
                ->get();

        $outgoing = empty($firmIds)
            ? collect()
            : DB::table('client_delegations as cd')
                ->join('firm_engagements as fe', 'fe.id', '=', 'cd.engagement_id')
                ->leftJoin('organisations as o', 'o.uuid', '=', 'cd.client_organisation_uuid')
                ->whereIn('cd.firm_id', $firmIds)
                ->select('cd.*', 'fe.engagement_number', 'fe.scope_summary', 'o.legal_name as client_name')
                ->orderByDesc('cd.id')
                ->get();

        $myOrgUuids = DB::table('organisation_users as ou')
            ->join('organisations as o', 'o.id', '=', 'ou.organisation_id')
            ->where('ou.user_id', $user->id)
            ->where('ou.status', 'active')
            ->select('o.id', 'o.uuid', 'o.legal_name')
            ->get();

        $incoming = $myOrgUuids->isEmpty()
            ? collect()
            : DB::table('client_delegations as cd')
                ->join('accounting_firms as af', 'af.id', '=', 'cd.firm_id')
                ->join('firm_engagements as fe', 'fe.id', '=', 'cd.engagement_id')
                ->join('organisations as o', 'o.uuid', '=', 'cd.client_organisation_uuid')
                ->whereIn('cd.client_organisation_uuid', $myOrgUuids->pluck('uuid')->all())
                ->select('cd.*', 'af.firm_name', 'fe.engagement_number', 'fe.scope_summary', 'o.legal_name as client_name')
                ->orderByDesc('cd.id')
                ->get();

        return response()->json([
            'data' => [
                'firms' => $firms,
                'staff' => $staff,
                'outgoing_delegations' => $outgoing,
                'incoming_delegations' => $incoming,
                'my_organisations' => $myOrgUuids,
            ],
        ]);
    }

    public function registerFirm(Request $request, TenantContextManager $ctxMgr): JsonResponse
    {
        $ctx = $ctxMgr->require();
        $user = $request->user();

        $validated = $request->validate([
            'firm_name' => ['required', 'string', 'max:255'],
            'license_number' => ['nullable', 'string', 'max:100'],
            'country_code' => ['sometimes', 'string', 'size:2'],
        ]);

        $firmId = DB::table('accounting_firms')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $ctx->tenantId,
            'firm_name' => trim($validated['firm_name']),
            'license_number' => $validated['license_number'] ?? null,
            'country_code' => strtoupper($validated['country_code'] ?? 'NG'),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('firm_staff')->insert([
            'firm_id' => $firmId,
            'user_id' => $user->id,
            'firm_role' => 'owner',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'message' => "Accounting firm '{$validated['firm_name']}' registered successfully.",
            'data' => DB::table('accounting_firms')->find($firmId),
        ], 201);
    }

    public function inviteStaff(Request $request, int $firm): JsonResponse
    {
        $actor = $request->user();
        $isFirmAdmin = DB::table('firm_staff')
            ->where('firm_id', $firm)
            ->where('user_id', $actor->id)
            ->whereIn('firm_role', ['owner', 'admin', 'partner'])
            ->where('is_active', true)
            ->exists();

        abort_unless($isFirmAdmin || $actor->is_super_admin, 403, 'Firm Owner/Admin/Partner privileges required.');

        $validated = $request->validate([
            'email' => ['required', 'email'],
            'firm_role' => ['required', 'string', 'in:admin,partner,manager,associate,auditor'],
        ]);

        $targetUser = DB::table('users')->where('email', strtolower(trim($validated['email'])))->first();
        if (!$targetUser) {
            return response()->json(['message' => 'No registered HAMS user found with that email. Ask them to register first.'], 404);
        }

        DB::table('firm_staff')->updateOrInsert(
            ['firm_id' => $firm, 'user_id' => $targetUser->id],
            [
                'firm_role' => $validated['firm_role'],
                'is_active' => true,
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );

        return response()->json([
            'message' => "{$targetUser->name} added to firm as {$validated['firm_role']}.",
        ], 201);
    }

    public function requestDelegation(Request $request, int $firm): JsonResponse
    {
        $actor = $request->user();
        $isStaff = DB::table('firm_staff')
            ->where('firm_id', $firm)
            ->where('user_id', $actor->id)
            ->where('is_active', true)
            ->exists();

        abort_unless($isStaff || $actor->is_super_admin, 403, 'You must be an active member of this accounting firm.');

        $validated = $request->validate([
            'client_organisation_uuid' => ['required', 'uuid'],
            'scope_summary' => ['required', 'string', 'max:500'],
            'expires_days' => ['sometimes', 'integer', 'min:1', 'max:730'],
            'can_post_journals' => ['sometimes', 'boolean'],
            'can_approve_payments' => ['sometimes', 'boolean'],
        ]);

        $clientOrg = DB::table('organisations')->where('uuid', $validated['client_organisation_uuid'])->first();
        if (!$clientOrg) {
            return response()->json(['message' => 'Client organisation UUID not found.'], 404);
        }

        $engNumber = 'ENG-' . now()->format('Ymd') . '-' . random_int(1000, 9999);
        $expiresAt = now()->addDays((int) ($validated['expires_days'] ?? 90));

        $engagementId = DB::table('firm_engagements')->insertGetId([
            'firm_id' => $firm,
            'client_tenant_id' => $clientOrg->tenant_id,
            'client_organisation_uuid' => $clientOrg->uuid,
            'engagement_number' => $engNumber,
            'scope_summary' => trim($validated['scope_summary']),
            'start_date' => now()->toDateString(),
            'end_date' => $expiresAt->toDateString(),
            'status' => 'draft',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $delegationId = DB::table('client_delegations')->insertGetId([
            'firm_id' => $firm,
            'engagement_id' => $engagementId,
            'client_tenant_id' => $clientOrg->tenant_id,
            'client_organisation_uuid' => $clientOrg->uuid,
            'consented_by_user_id' => $actor->id,
            'consented_at' => now(),
            'consent_ip' => $request->ip() ?? '127.0.0.1',
            'permitted_modules' => json_encode(['accounting', 'reports', 'receivables', 'payables', 'banking']),
            'can_post_journals' => (bool) ($validated['can_post_journals'] ?? true),
            'can_approve_payments' => (bool) ($validated['can_approve_payments'] ?? false),
            'expires_at' => $expiresAt,
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'message' => "Delegation request ({$engNumber}) sent to {$clientOrg->legal_name}. Waiting for client approval.",
            'data' => DB::table('client_delegations')->find($delegationId),
        ], 201);
    }

    public function respondDelegation(Request $request, int $delegation): JsonResponse
    {
        $user = $request->user();
        $del = DB::table('client_delegations')->where('id', $delegation)->first();
        if (!$del) {
            return response()->json(['message' => 'Delegation not found.'], 404);
        }

        $org = DB::table('organisations')->where('uuid', $del->client_organisation_uuid)->first();
        $isClientOwner = $org && DB::table('organisation_users')
            ->where('organisation_id', $org->id)
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->exists();

        abort_unless($isClientOwner || $user->is_super_admin, 403, 'Only an authorised member of the client organisation can approve or revoke this delegation.');

        $validated = $request->validate([
            'action' => ['required', 'string', 'in:approve,revoke'],
        ]);

        if ($validated['action'] === 'approve') {
            DB::table('client_delegations')->where('id', $delegation)->update([
                'status' => 'active',
                'consented_by_user_id' => $user->id,
                'consented_at' => now(),
                'consent_ip' => $request->ip() ?? '127.0.0.1',
                'revoked_at' => null,
                'revoked_by_user_id' => null,
                'updated_at' => now(),
            ]);
            DB::table('firm_engagements')->where('id', $del->engagement_id)->update([
                'status' => 'active',
                'updated_at' => now(),
            ]);

            $firmStaff = DB::table('firm_staff')->where('firm_id', $del->firm_id)->where('is_active', true)->get();
            foreach ($firmStaff as $st) {
                DB::table('client_staff_assignments')->updateOrInsert(
                    ['delegation_id' => $delegation, 'firm_staff_id' => $st->id],
                    [
                        'assigned_role_name' => $st->firm_role,
                        'expires_at' => $del->expires_at,
                        'is_active' => true,
                        'updated_at' => now(),
                        'created_at' => now(),
                    ]
                );
            }

            return response()->json(['message' => 'Client delegation approved! The accounting firm now has controlled access.']);
        }

        DB::table('client_delegations')->where('id', $delegation)->update([
            'status' => 'revoked',
            'revoked_at' => now(),
            'revoked_by_user_id' => $user->id,
            'updated_at' => now(),
        ]);
        DB::table('firm_engagements')->where('id', $del->engagement_id)->update([
            'status' => 'terminated',
            'updated_at' => now(),
        ]);

        return response()->json(['message' => 'Client delegation revoked immediately. Firm access has been cut off.']);
    }
}
