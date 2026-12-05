<?php

namespace App\Modules\Identity\Application;

use App\Foundation\Audit\AuditLog;
use App\Foundation\Tenancy\TenantContext;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class RevokeToken
{
    public function __construct(private readonly TenantContext $context, private readonly AuditLog $audit) {}

    public function execute(User $user): void
    {
        $current = $user->currentAccessToken();
        $ability = collect($current->abilities)->first(fn (string $ability) => str_starts_with($ability, 'tenant:'));
        $tenantId = substr((string) $ability, 7);

        DB::transaction(function () use ($user, $current, $tenantId): void {
            $removed = $user->tokens()->whereKey($current->getKey())->delete();
            if ($removed === 1 && Str::isUlid($tenantId)) {
                $this->context->run($tenantId, fn () => $this->audit->record($user->getKey(), 'identity.token.revoked', (string) $current->getKey()));
            }
        });
    }
}
