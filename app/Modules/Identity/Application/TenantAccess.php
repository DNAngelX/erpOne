<?php

namespace App\Modules\Identity\Application;

use App\Foundation\Identity\TenantAuthorization;
use App\Modules\Identity\Domain\RolePermission;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

final class TenantAccess implements TenantAuthorization
{
    public function permits(int $actorId, string $tenantId, ?string $permission = null): bool
    {
        return self::allows($actorId, $tenantId, $permission);
    }

    public static function allows(int $userId, string $tenantId, ?string $permission = null): bool
    {
        $membership = self::membership($userId, $tenantId);

        if ($permission === null) {
            return $membership->exists();
        }

        $grants = $membership
            ->leftJoin('roles', function (JoinClause $join): void {
                $join->on('roles.id', '=', 'memberships.role_id')
                    ->on('roles.tenant_id', '=', 'memberships.tenant_id');
            })
            ->leftJoin('role_permissions', function (JoinClause $join) use ($permission): void {
                $join->on('role_permissions.role_id', '=', 'roles.id')
                    ->where('role_permissions.permission', '=', $permission);
            })
            ->limit(2)
            ->pluck('role_permissions.permission');

        return RolePermission::allows($grants->all());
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
