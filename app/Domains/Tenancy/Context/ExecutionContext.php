<?php

declare(strict_types=1);

namespace App\Domains\Tenancy\Context;

/**
 * Immutable per-request / per-job execution context (V3.2).
 */
final readonly class ExecutionContext
{
    public function __construct(
        public int $tenantId,
        public ?int $organisationId,
        public ?int $actingUserId,
        public string $dbConnectionKey = 'shared',
        public ?int $delegationId = null,
        public bool $isStandalone = false,
    ) {}
}
