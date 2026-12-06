<?php

namespace Tests\Support;

use App\Foundation\Tenancy\TenantContext;
use App\Modules\PimAttributes\Application\ImportAttributes;

final class PimAttributesFixture
{
    public const INSTALLATION = 'fixture-attributes';

    /**
     * @param  array<string, list<mixed>>  $tables
     * @param  array<string, list<string>>|null  $assignments
     * @return array<string, int>
     */
    public static function import(IdentityFixture $identity, array $tables, string $snapshot = 'attributes-a', ?array $assignments = null, string $installation = self::INSTALLATION): array
    {
        $assignments ??= [$installation => [$identity->tenant->id]];

        return app(TenantContext::class)->run(
            $identity->tenant->id,
            fn (): array => app(ImportAttributes::class)->execute($installation, $snapshot, $assignments, self::readers($tables)),
        );
    }

    /**
     * @param  array<string, list<mixed>>  $tables
     * @return array<string, callable(int): iterable<mixed>>
     */
    public static function readers(array $tables): array
    {
        $tables += [
            'plenty_attribute2' => [],
            'plenty_attribute2_item_variation' => [],
            'plenty_attribute2_item_value' => [],
        ];

        return array_map(fn (array $rows): callable => fn (int $offset): iterable => array_slice($rows, $offset), $tables);
    }

    /** @return list<scalar|null> */
    public static function definition(int $id, int $position = 3): array
    {
        return [$id, 'Fixture '.$id, 120, $position, null, null, null, '  option a  ', '007', null, null, null, null, null, null, null, null, ' custom selection ', '', 'retained 20', 0.125];
    }
}
