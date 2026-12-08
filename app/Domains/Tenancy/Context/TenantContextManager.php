<?php

declare(strict_types=1);

namespace App\Domains\Tenancy\Context;

use RuntimeException;

final class TenantContextManager
{
    private ?ExecutionContext $context = null;

    public function set(ExecutionContext $context): void
    {
        $this->context = $context;
    }

    public function get(): ?ExecutionContext
    {
        return $this->context;
    }

    public function require(): ExecutionContext
    {
        if ($this->context === null) {
            throw new RuntimeException('ExecutionContext is not initialized.');
        }

        return $this->context;
    }

    public function clear(): void
    {
        $this->context = null;
    }
}
