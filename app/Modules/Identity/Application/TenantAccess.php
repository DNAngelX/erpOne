<?php

namespace App\Modules\Identity\Application;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class TenantAccess
{
    public static function allows(int $userId, string $tenantId, ?string $permission = null): bool
    {
        $membership = self::membership($userId, $tenantId);

        if ($permission !== null) {
            $membership->join('role_permissions', 'role_permissions.role_id', '=', 'memberships.role_id')
                ->where('role_permissions.permission', $permission);
        }

        return $membership->exists();
    }

    private static function membership(int $userId, string $tenantId): Builder
    {
        return DB::table('memberships')
            ->join('tenants', 'tenants.id', '=', 'memberships.tenant_id')
            ->where('tenants.active', true)
            ->where('memberships.tenant_id', $tenantId)
            ->where('memberships.user_id', $userId);
    }
}
