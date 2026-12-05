<?php

namespace App\Modules\Identity\Application;

use App\Foundation\Audit\AuditLog;
use App\Foundation\Tenancy\TenantContext;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class RevokeMembershipRole
{
    public function __construct(private readonly TenantContext $context, private readonly AuditLog $audit) {}

    public function execute(int $actorId, int $memberId, string $roleId): bool
    {
        $tenantId = $this->context->id();

        return DB::transaction(function () use ($tenantId, $actorId, $memberId, $roleId): bool {
            abort_unless(TenantAccess::allows($actorId, $tenantId, 'identity.roles.revoke'), 403);

            $changed = DB::table('memberships')
                ->where('tenant_id', $tenantId)
                ->where('user_id', $memberId)
                ->where('role_id', $roleId)
                ->update(['role_id' => null]);

            if ($changed === 0) {
                return false;
            }

            Context::scope(
                fn () => $this->audit->record($actorId, 'identity.role.revoked', $memberId.':'.$roleId),
                ['request_id' => Context::get('request_id') ?? (string) Str::uuid()],
            );

            return true;
        });
    }
}
