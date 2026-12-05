<?php

namespace Tests\Support;

use App\Foundation\Tenancy\TenantContext;
use App\Modules\Identity\Application\ImportIdentityUsers;
use App\Modules\Identity\Domain\UserIdPosition;

final class IdentityUsersImportFixture
{
    public const TABLES = [
        'plenty_user' => [80, 'missing_key'],
        'oauth_access_tokens' => [9, 'excluded_authentication'],
        'oauth_refresh_tokens' => [4, 'excluded_authentication'],
        'oauth_clients' => [10, 'excluded_authentication'],
        'hydra_oauth_client' => [7, 'excluded_authentication'],
        'plenty_customer_external_access' => [5, 'excluded_authentication'],
        'plenty_user_discourse' => [4, 'excluded_authentication'],
        'plenty_user_copy_1412157172' => [68, 'source_history'],
        'plenty_login_monitor' => [6, 'source_history'],
        'plenty_authorized_users' => [8, 'private_source_only'],
    ];

    public static function readers(array $rows): array
    {
        $readers = [];
        foreach (array_keys(self::TABLES) as $table) {
            $readers[$table] = fn (int $offset): array => array_slice($rows[$table] ?? [], $offset);
        }

        return $readers;
    }

    public static function import(IdentityFixture $tenant, array $rows, string $snapshot, ?UserIdPosition $key = null, string $installation = 'fixture-source'): array
    {
        return app(TenantContext::class)->run($tenant->tenant->id, fn (): array => app(ImportIdentityUsers::class)
            ->execute($installation, $snapshot, self::readers($rows), $key));
    }
}
