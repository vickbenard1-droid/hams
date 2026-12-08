<?php

declare(strict_types=1);

namespace App\Domains\Consolidation\Services;

use App\Domains\Accounting\Services\FinancialReportingService;
use App\Domains\Tenancy\Context\ExecutionContext;
use Illuminate\Support\Facades\DB;

final class ConsolidationService
{
    public function __construct(
        private readonly FinancialReportingService $reportingService,
    ) {}

    /**
     * Captures immutable SHA-256 Trial Balance snapshots for all entities in a group
     * without mutating any subsidiary statutory ledger.
     *
     * @return array<string, mixed>
     */
    public function executeConsolidationRun(ExecutionContext $ctx, int $groupId, string $periodEndDate): array
    {
        $orgId = (int) $ctx->organisationId;

        return DB::transaction(function () use ($ctx, $orgId, $groupId, $periodEndDate): array {
            $group = DB::table('consolidation_groups')->where('organisation_id', $orgId)->where('id', $groupId)->firstOrFail();
            $entities = DB::table('consolidation_entities')->where('group_id', $groupId)->get();

            $nextVersion = ((int) DB::table('consolidation_runs')
                ->where('group_id', $groupId)
                ->where('period_end_date', $periodEndDate)
                ->max('run_version')) + 1;

            $runId = DB::table('consolidation_runs')->insertGetId([
                'tenant_id' => $ctx->tenantId,
                'organisation_id' => $orgId,
                'group_id' => $groupId,
                'run_version' => $nextVersion,
                'period_end_date' => $periodEndDate,
                'presentation_currency' => $group->presentation_currency,
                'status' => 'finalised',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $snapshots = [];
            foreach ($entities as $entity) {
                $tb = $this->reportingService->trialBalance((int) $entity->entity_organisation_id);
                $json = json_encode($tb);
                $sha256 = hash('sha256', (string) $json);

                DB::table('consolidation_snapshots')->insert([
                    'tenant_id' => $ctx->tenantId,
                    'organisation_id' => $orgId,
                    'consolidation_run_id' => $runId,
                    'entity_organisation_uuid' => $entity->entity_organisation_uuid,
                    'source_tb_sha256' => $sha256,
                    'ownership_percentage' => $entity->ownership_percentage,
                    'nci_percentage' => $entity->nci_percentage,
                    'tb_payload_json' => $json,
                    'extracted_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $snapshots[] = [
                    'entity_uuid' => $entity->entity_organisation_uuid,
                    'method' => $entity->accounting_method,
                    'ownership_pct' => (string) $entity->ownership_percentage,
                    'nci_pct' => (string) $entity->nci_percentage,
                    'source_tb_sha256' => $sha256,
                ];
            }

            return [
                'consolidation_run_id' => $runId,
                'run_version' => $nextVersion,
                'snapshots' => $snapshots,
            ];
        });
    }
}
