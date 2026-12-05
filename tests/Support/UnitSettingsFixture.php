<?php

namespace Tests\Support;

use App\Foundation\Tenancy\TenantContext;
use App\Modules\SettingsUnits\Application\ImportUnits;

final class UnitSettingsFixture
{
    /** @param array<string, list<array>> $tables */
    public static function import(IdentityFixture $identity, array $tables, string $snapshot = 'units-a', string $installation = 'fixture-units'): array
    {
        $readers = self::readers($tables);

        return app(TenantContext::class)->run(
            $identity->tenant->id,
            fn (): array => app(ImportUnits::class)->execute($installation, $snapshot, $readers),
        );
    }

    /** @param array<string, list<array>> $tables */
    public static function readers(array $tables): array
    {
        $readers = [];
        foreach (['plenty_unit', 'plenty_unit_lang', 'plenty_unit_combination'] as $table) {
            $readers[$table] = fn (int $offset): iterable => array_slice($tables[$table] ?? [], $offset);
        }

        return $readers;
    }

    public static function unit(int $id, string $iso = 'ZZX'): array
    {
        return [$id, 900 - $id, $iso, 'fixture-decimal-hint', '2020-03-01 01:02:03', '2021-04-02 04:05:06'];
    }
}
