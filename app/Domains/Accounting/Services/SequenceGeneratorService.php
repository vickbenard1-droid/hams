<?php

declare(strict_types=1);

namespace App\Domains\Accounting\Services;

use Illuminate\Support\Facades\DB;

final class SequenceGeneratorService
{
    public function nextNumber(
        int $tenantId,
        int $organisationId,
        string $sequenceType,
        string $prefix,
        int $fiscalYear = 0,
        int $branchId = 0,
        int $padding = 6
    ): string {
        $row = DB::table('document_sequences')
            ->where('organisation_id', $organisationId)
            ->where('branch_id', $branchId)
            ->where('sequence_type', $sequenceType)
            ->where('fiscal_year', $fiscalYear)
            ->lockForUpdate()
            ->first();

        if ($row === null) {
            DB::table('document_sequences')->insert([
                'tenant_id' => $tenantId,
                'organisation_id' => $organisationId,
                'branch_id' => $branchId,
                'sequence_type' => $sequenceType,
                'prefix' => $prefix,
                'fiscal_year' => $fiscalYear,
                'is_legally_gapless' => false,
                'next_number' => 2,
                'padding' => $padding,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $current = 1;
        } else {
            $current = (int) $row->next_number;
            DB::table('document_sequences')
                ->where('id', $row->id)
                ->update(['next_number' => $current + 1, 'updated_at' => now()]);
        }

        $yearPart = $fiscalYear > 0 ? "-{$fiscalYear}" : '';

        return sprintf('%s%s-%0'.$padding.'d', $prefix, $yearPart, $current);
    }
}
