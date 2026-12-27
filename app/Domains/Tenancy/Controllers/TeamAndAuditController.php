<?php

declare(strict_types=1);

namespace App\Domains\Tenancy\Controllers;

use App\Domains\Tenancy\Context\TenantContextManager;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class TeamAndAuditController extends Controller
{
    public function listTeam(int $organisation): JsonResponse
    {
        $members = DB::table('organisation_users as ou')
            ->join('users as u', 'u.id', '=', 'ou.user_id')
            ->join('roles as r', 'r.id', '=', 'ou.role_id')
            ->where('ou.organisation_id', $organisation)
            ->select('ou.id', 'u.name', 'u.email', 'r.name as role_name', 'ou.status', 'ou.created_at')
            ->orderByDesc('ou.id')
            ->get();

        $roles = DB::table('roles')->orderBy('name')->get(['id', 'name']);

        return response()->json([
            'data' => [
                'members' => $members,
                'roles' => $roles,
            ],
        ]);
    }

    public function addMember(Request $request, int $organisation, TenantContextManager $ctxMgr): JsonResponse
    {
        $ctx = $ctxMgr->require();
        $v = $request->validate([
            'email' => ['required', 'email'],
            'role_id' => ['required', 'integer'],
        ]);

        $targetUser = DB::table('users')->where('email', strtolower(trim($v['email'])))->first();
        if (!$targetUser) {
            return response()->json(['message' => 'No registered user found with that email. Ask them to register first.'], 404);
        }

        DB::table('organisation_users')->updateOrInsert(
            ['organisation_id' => $organisation, 'user_id' => $targetUser->id],
            [
                'tenant_id' => $ctx->tenantId,
                'role_id' => (int) $v['role_id'],
                'branch_id' => 0,
                'status' => 'active',
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );

        return response()->json(['message' => "{$targetUser->name} added to organisation team."], 201);
    }

    public function listAuditLogs(int $organisation): JsonResponse
    {
        $logs = DB::table('audit_logs')
            ->where('organisation_id', $organisation)
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        return response()->json(['data' => $logs]);
    }
}
