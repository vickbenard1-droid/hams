<?php

declare(strict_types=1);

namespace App\Domains\Tenancy\Controllers;

use App\Domains\Tenancy\Context\TenantContextManager;
use App\Domains\Tenancy\Models\Branch;
use App\Domains\Tenancy\Models\Organisation;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class OrganisationController extends Controller
{
    public function index(TenantContextManager $contextManager): JsonResponse
    {
        $ctx = $contextManager->require();
        $orgs = Organisation::query()->where('tenant_id', $ctx->tenantId)->get();

        return response()->json(['data' => $orgs]);
    }

    public function store(Request $request, TenantContextManager $contextManager): JsonResponse
    {
        $ctx = $contextManager->require();
        $validated = $request->validate([
            'legal_name' => ['required', 'string', 'max:255'],
            'functional_currency' => ['sometimes', 'string', 'size:3'],
            'country_code' => ['sometimes', 'string', 'size:2'],
        ]);

        $org = Organisation::query()->create([
            'tenant_id' => $ctx->tenantId,
            'legal_name' => $validated['legal_name'],
            'functional_currency' => $validated['functional_currency'] ?? 'NGN',
            'country_code' => $validated['country_code'] ?? 'NG',
        ]);

        $ownerRoleId = DB::table('roles')->where('name', 'business_owner')->value('id');
        if ($ownerRoleId !== null && $ctx->actingUserId !== null) {
            DB::table('organisation_users')->insert([
                'tenant_id' => $ctx->tenantId,
                'organisation_id' => $org->id,
                'user_id' => $ctx->actingUserId,
                'role_id' => $ownerRoleId,
                'branch_id' => 0,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return response()->json(['data' => $org], 201);
    }

    public function listBranches(): JsonResponse
    {
        // Automatically scoped by BelongsToOrganisation global scope
        return response()->json(['data' => Branch::query()->get()]);
    }

    public function storeBranch(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:30'],
            'name' => ['required', 'string', 'max:150'],
            'is_head_office' => ['sometimes', 'boolean'],
        ]);

        $branch = Branch::query()->create($validated);

        return response()->json(['data' => $branch], 201);
    }
}
