<?php

declare(strict_types=1);

namespace App\Domains\Audit\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * V3.2 Transactional Audit Outbox Service.
 * - Successful financial postings write audit_logs + audit_outbox in the SAME transaction.
 * - Failed/rejected attempts write security_events + audit_outbox in a SEPARATE independent transaction.
 */
final class AuditOutboxService
{
    /**
     * Must be called inside the active financial DB::transaction().
     */
    public function recordAuditInTransaction(
        int $tenantId,
        int $organisationId,
        ?int $userId,
        ?int $delegationId,
        string $eventType,
        string $auditableType,
        int $auditableId,
        ?array $oldValues,
        ?array $newValues,
        string $ipAddress = '127.0.0.1'
    ): int {
        $eventUuid = (string) Str::uuid();
        $previousHash = (string) (DB::table('audit_logs')
            ->where('organisation_id', $organisationId)
            ->orderByDesc('id')
            ->value('record_hash') ?? str_repeat('0', 64));

        $payload = [
            'event_uuid' => $eventUuid,
            'tenant_id' => $tenantId,
            'organisation_id' => $organisationId,
            'user_id' => $userId,
            'delegation_id' => $delegationId,
            'event_type' => $eventType,
            'auditable_type' => $auditableType,
            'auditable_id' => $auditableId,
            'new_values' => $newValues,
        ];

        $recordHash = hash('sha256', $previousHash.'|'.json_encode($payload));

        $auditId = DB::table('audit_logs')->insertGetId([
            'event_uuid' => $eventUuid,
            'tenant_id' => $tenantId,
            'organisation_id' => $organisationId,
            'user_id' => $userId,
            'delegation_id' => $delegationId,
            'event_type' => $eventType,
            'auditable_type' => $auditableType,
            'auditable_id' => $auditableId,
            'old_values' => $oldValues !== null ? json_encode($oldValues) : null,
            'new_values' => $newValues !== null ? json_encode($newValues) : null,
            'ip_address' => $ipAddress,
            'previous_hash' => $previousHash,
            'record_hash' => $recordHash,
            'created_at' => now(),
        ]);

        DB::table('audit_outbox')->insert([
            'event_uuid' => $eventUuid,
            'tenant_id' => $tenantId,
            'organisation_id' => $organisationId,
            'source_table' => 'audit_logs',
            'source_record_id' => $auditId,
            'payload' => json_encode($payload),
            'attempts' => 0,
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $auditId;
    }

    /**
     * Executed AFTER a failed financial transaction rolls back (separate independent TX).
     */
    public function recordSecurityEventIndependently(
        int $tenantId,
        int $organisationId,
        ?int $userId,
        string $eventType,
        string $severity,
        array $details,
        string $ipAddress = '127.0.0.1'
    ): int {
        return DB::transaction(function () use ($tenantId, $organisationId, $userId, $eventType, $severity, $details, $ipAddress): int {
            $eventUuid = (string) Str::uuid();
            $secId = DB::table('security_events')->insertGetId([
                'event_uuid' => $eventUuid,
                'tenant_id' => $tenantId,
                'organisation_id' => $organisationId,
                'user_id' => $userId,
                'event_type' => $eventType,
                'severity' => $severity,
                'details' => json_encode($details),
                'ip_address' => $ipAddress,
                'created_at' => now(),
            ]);

            DB::table('audit_outbox')->insert([
                'event_uuid' => $eventUuid,
                'tenant_id' => $tenantId,
                'organisation_id' => $organisationId,
                'source_table' => 'security_events',
                'source_record_id' => $secId,
                'payload' => json_encode(['event_type' => $eventType, 'details' => $details]),
                'attempts' => 0,
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return $secId;
        });
    }
}
