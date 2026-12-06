<?php

namespace App\Foundation\Identity;

interface TenantAuthorization
{
    /** Check current tenant membership and, when provided, an explicit action grant. */
    public function permits(int $actorId, string $tenantId, ?string $permission = null): bool;
}
