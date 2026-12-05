<?php

use App\Foundation\Tenancy\TenantContext;
use App\Modules\SettingsUnits\Application\ImportUnits;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\IdentityFixture;
use Tests\Support\UnitSettingsFixture as Units;

it('accounts for all three streams and preserves identities and exact content on replay', function (): void {
    $identity = IdentityFixture::create();
    $tables = [];
    foreach (range(1, 52) as $id) {
        $tables['plenty_unit'][] = Units::unit($id, sprintf('ZZ%02d', $id));
        $tables['plenty_unit_lang'][] = [$id, 'en', "Synthetic unit $id"];
        $tables['plenty_unit_lang'][] = [$id, 'de', "Synthetische Einheit $id"];
    }
    foreach (range(1, 13) as $id) {
        $tables['plenty_unit_combination'][] = [7000 + $id, $id, $id.'.5000'];
    }

    $counts = ['plenty_unit' => 52, 'plenty_unit_lang' => 104, 'plenty_unit_combination' => 13];
    expect(Units::import($identity, $tables))->toBe($counts);
    $this->assertDatabaseCount('units', 52);
    $this->assertDatabaseCount('unit_names', 104);
    $this->assertDatabaseCount('unit_combinations', 13);

    $accepted = DB::table('import_outcomes')->orderBy('id')->get()->toArray();
    expect($accepted)->toHaveCount(169)
        ->and(DB::table('import_outcomes')->whereNotNull('target_id')->count())->toBe(169);
    $unit = DB::table('units')->where('source_id', '1')->sole();
    expect(json_decode($unit->retained_positions, true, flags: JSON_THROW_ON_ERROR))->toBe([
        1 => 1,
        2 => 899,
        4 => 'fixture-decimal-hint',
        5 => '2020-03-01 01:02:03',
        6 => '2021-04-02 04:05:06',
    ]);
    $this->assertDatabaseHas('unit_names', ['unit_id' => $unit->id, 'language' => 'en', 'name' => 'Synthetic unit 1']);
    $combination = DB::table('unit_combinations')->where('unit_id', $unit->id)->sole();
    expect($combination->content)->toBe('1.5000')
        ->and(json_decode($combination->retained_positions, true, flags: JSON_THROW_ON_ERROR))->toBe([1 => 7001, 2 => 1, 3 => '1.5000']);

    expect(Units::import($identity, $tables))->toBe($counts);
    $this->assertDatabaseCount('import_outcomes', 169);
    expect(Units::import($identity, array_map(array_reverse(...), $tables), 'units-b'))->toBe($counts);
    $this->assertDatabaseCount('units', 52);
    $this->assertDatabaseCount('unit_names', 104);
    $this->assertDatabaseCount('unit_combinations', 13);
    $this->assertDatabaseCount('import_outcomes', 338);
    expect(DB::table('import_outcomes')->whereNotNull('replayed_key_hash')->count())->toBe(169)
        ->and(DB::table('import_outcomes')->whereNotNull('target_id')->orderBy('id')->get()->toArray())->toEqual($accepted);
    $this->assertDatabaseHas('units', ['id' => $unit->id, 'source_id' => '1']);
    $this->assertDatabaseHas('unit_combinations', ['id' => $combination->id, 'unit_id' => $unit->id, 'content' => '1.5000']);
    $this->assertDatabaseCount('reference_outbox', 0);
});

it('quarantines changed rows, malformed rows and unsafe parent links without modifying accepted data', function (): void {
    $identity = IdentityFixture::create();
    $initial = [
        'plenty_unit' => [Units::unit(7), Units::unit(8)],
        'plenty_unit_lang' => [[7, 'en', 'Original name']],
        'plenty_unit_combination' => [[70, 7, '2.500']],
    ];
    Units::import($identity, $initial);
    $changed = [
        'plenty_unit' => [Units::unit(7, 'ZZY'), [9, 'wrong width'], Units::unit(8)],
        'plenty_unit_lang' => [[7, 'en', 'Changed name'], [7, 'de', 'Disputed unit'], [99, 'en', 'Orphan'], [8, '', 'Missing language']],
        'plenty_unit_combination' => [[70, 7, '2.510'], [71, 8, 2.5], [72, 99, '4.500'], [73, 8, '9223372036854775808.0000000000000000001']],
    ];

    $counts = ['plenty_unit' => 3, 'plenty_unit_lang' => 4, 'plenty_unit_combination' => 4];
    expect(Units::import($identity, $changed, 'units-b'))->toBe($counts)
        ->and(Units::import($identity, $changed, 'units-b'))->toBe($counts);
    expect(DB::table('import_outcomes')->whereNotNull('reason')->pluck('reason')->countBy()->sortKeys()->all())->toBe([
        'changed_row' => 3,
        'invalid_fields' => 1,
        'missing_key' => 1,
        'unknown_shape' => 1,
        'unresolved_unit' => 3,
    ]);
    $this->assertDatabaseCount('import_outcomes', 15);
    $this->assertDatabaseCount('units', 2);
    $this->assertDatabaseCount('unit_names', 1);
    $this->assertDatabaseCount('unit_combinations', 2);
    $this->assertDatabaseHas('units', ['source_id' => '7', 'iso_code' => 'ZZX']);
    $this->assertDatabaseHas('unit_names', ['language' => 'en', 'name' => 'Original name']);
    $this->assertDatabaseHas('unit_combinations', ['content' => '2.500']);
    $target = DB::table('units')->where('source_id', '8')->sole();
    expect(DB::table('unit_combinations')->where('unit_id', $target->id)->sole()->content)
        ->toBe('9223372036854775808.0000000000000000001');
});

it('resumes an interrupted stream before starting its child streams and keeps links tenant and installation bound', function (): void {
    $identity = IdentityFixture::create();
    $other = IdentityFixture::create();
    $tables = [
        'plenty_unit' => [Units::unit(7), Units::unit(8)],
        'plenty_unit_lang' => [[8, 'en', 'Second unit']],
        'plenty_unit_combination' => [[70, 7, '2.500']],
    ];
    $readers = Units::readers($tables);
    $readers['plenty_unit'] = function (int $offset): iterable {
        expect($offset)->toBe(0);
        yield Units::unit(7);
        throw new RuntimeException('fixture reader interruption');
    };
    expect(fn () => app(TenantContext::class)->run(
        $identity->tenant->id,
        fn (): array => app(ImportUnits::class)->execute('fixture-units', 'units-a', $readers),
    ))->toThrow(RuntimeException::class, 'fixture reader interruption');
    $first = DB::table('units')->sole();
    $this->assertDatabaseCount('unit_names', 0);
    $this->assertDatabaseCount('unit_combinations', 0);

    expect(Units::import($identity, $tables))->toBe(['plenty_unit' => 2, 'plenty_unit_lang' => 1, 'plenty_unit_combination' => 1]);
    $this->assertDatabaseHas('units', ['id' => $first->id, 'source_id' => '7']);
    $otherInput = [
        'plenty_unit' => [Units::unit(7, 'ZZY')],
        'plenty_unit_lang' => [[7, 'en', 'Other tenant'], [8, 'en', 'Must stay unlinked']],
    ];
    Units::import($other, $otherInput);
    Units::import($identity, ['plenty_unit_combination' => [[71, 7, '8.400']]], installation: 'unrelated-installation');
    $otherUnit = DB::table('units')->where('tenant_id', $other->tenant->id)->sole();
    expect($otherUnit->id)->not->toBe($first->id);
    $this->assertDatabaseCount('unit_names', 2);
    $this->assertDatabaseCount('unit_combinations', 1);
    $this->assertDatabaseHas('unit_names', ['unit_id' => $otherUnit->id, 'name' => 'Other tenant']);
    expect(DB::table('import_outcomes')->where('reason', 'unresolved_unit')->count())->toBe(2);

    $name = DB::table('unit_names')->where('unit_id', $otherUnit->id)->sole();
    expect(fn () => DB::table('unit_names')->where('id', $name->id)->update(['unit_id' => $first->id]))
        ->toThrow(QueryException::class);
});
