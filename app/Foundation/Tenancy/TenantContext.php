<?php

namespace App\Foundation\Tenancy;

use Closure;
use LogicException;

final class TenantContext
{
    private ?string $tenantId = null;

    public function id(): string
    {
        return $this->tenantId ?? throw new LogicException('A tenant context is required.');
    }

    /** @template T
     * @param  Closure(): T  $callback
     * @return T
     */
    public function run(string $tenantId, Closure $callback): mixed
    {
        $previous = $this->tenantId;

        if ($previous !== null && $previous !== $tenantId) {
            throw new LogicException('The active tenant cannot be changed within a use case.');
        }

        $this->tenantId = $tenantId;
        try {
            return $callback();
        } finally {
            $this->tenantId = $previous;
        }
    }
}
