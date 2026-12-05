<?php

namespace Tests\Support;

use App\Foundation\Tenancy\TenantContext;
use App\Modules\Import\Application\SequentialRows;
use App\Modules\SettingsTenant\Application\ImportTenantSettings;

final class TenantSettingsFixture
{
    /** @return array<string, list<list<scalar|null>>> */
    public static function rows(): array
    {
        $warehouse = array_fill(0, 27, null);
        $warehouse[0] = 71;
        $warehouse[1] = 'Fixture depot';
        $warehouse[2] = 'retained warehouse value';
        $warehouse[6] = 7;
        $warehouse[12] = 13;
        $warehouse[13] = 14;
        $warehouse[20] = 21;

        return [
            'plenty_webstore' => [
                [71, 'fixture-type', 301, 'Twin shop', 'retained shop value', 43],
                [72, 'fixture-type', 302, 'Twin shop', null, 44],
            ],
            'plenty_storehouse' => [$warehouse],
            'plenty_accounting_location' => [
                [71, 51, 'Fixture ledger A', 71],
                [72, 52, 'Fixture ledger B', 72],
            ],
        ];
    }

    /**
     * @param  array<string, iterable<mixed>>  $rows
     * @param  array<string, list<string>>|null  $assignments
     * @return array<string, int>
     */
    public static function import(
        IdentityFixture $identity,
        array $rows,
        string $snapshot = 'fixture-snapshot',
        string $installation = 'fixture-installation-a',
        ?array $assignments = null,
    ): array {
        $readers = array_map(fn (iterable $table): SequentialRows => new SequentialRows($table), $rows);
        $assignments ??= [$installation => [$identity->tenant->id]];

        return app(TenantContext::class)->run(
            $identity->tenant->id,
            fn () => app(ImportTenantSettings::class)->execute($installation, $snapshot, $assignments, $readers),
        );
    }
}
