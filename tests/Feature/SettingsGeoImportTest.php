<?php

use App\Foundation\Tenancy\TenantContext;
use App\Modules\Import\Application\SequentialRows;
use App\Modules\Import\Models\ImportCheckpoint;
use App\Modules\SettingsGeo\Application\ImportGeography;
use Illuminate\Support\Facades\DB;
use Tests\Support\IdentityFixture;

function geoSnapshot(): array
{
    return [
        'plenty_shipping_country' => [
            [701, 'Fixture Coast', null, 2, 4, 'XC', 'XCT', 'de', 'retained-country', null, null],
            [702, 'Fixture Inland', 5, 0, 4, 'XC', 'XCT', 'de', 'retained-inland', null, 1],
        ],
        'plenty_currency' => [
            ['XTS', '&#9733;', '★', 4, 5],
            ['XEU', '&#164;', '¤', 0, 1],
        ],
        'plenty_shipping_country_name' => [
            [10, 701, 'de', 'Küstenland'],
            [11, 999, 'de', 'Unresolved country name'],
        ],
        'plenty_shipping_country_state' => [
            [12, 701, null, 'Fixture North', 'North'],
            [13, 701, 'R', 'Fixture East', 'East'],
            [14, 701, 'R', 'Fixture West', 'West'],
            [15, 999, 'R', 'Unresolved state', 'Unresolved'],
        ],
        'plenty_currency_name' => [
            [16, 'XTS', 'de', 'Testwährung'],
            [17, 'XZZ', 'de', 'Unresolved currency name'],
        ],
        'plenty_currency_country_relation' => [
            [18, 'XTS', 701],
            [19, 'XTS', 999],
            [20, 'XZZ', 701],
        ],
        'plenty_regional_language' => [
            ['test', 'unknown', 'opaque', 7],
        ],
    ];
}

function importGeo(IdentityFixture $fixture, array $rows, string $snapshot, string $source = 'fixture-source'): array
{
    $readers = array_map(fn (array $table): SequentialRows => new SequentialRows($table), $rows);

    return app(TenantContext::class)->run($fixture->tenant->id, fn () => app(ImportGeography::class)->execute($source, $snapshot, $readers));
}

it('preserves geography identities, history and all seven table dispositions on replay', function (): void {
    $fixture = IdentityFixture::create();
    $rows = geoSnapshot();
    $records = DB::table('geo_import_records')->where('tenant_id', $fixture->tenant->id)->orderBy('id');
    $outcomes = DB::table('import_outcomes')->where('tenant_id', $fixture->tenant->id)->orderBy('id');

    expect(importGeo($fixture, $rows, 'first'))->toBe(array_map('count', $rows));
    $before = $records->get();
    $accepted = $outcomes->pluck('target_id', 'key_hash')->all();
    expect($before)->toHaveCount(16)->and($accepted)->toHaveCount(16);
    expect(array_map('intval', array_values($accepted)))->toEqualCanonicalizing($before->pluck('id')->map(fn ($id) => (int) $id)->all());

    // Both country rows keep distinct targets despite sharing both ISO codes.
    $countries = $before->where('source_table', 'plenty_shipping_country')->values();
    $country = $countries[0];
    expect($countries)->toHaveCount(2)->and($country->id)->not->toBe($countries[1]->id);
    foreach ($countries as $record) {
        expect($record->disposition)->toBe('mapped')
            ->and(json_decode($record->projection, true)['iso_code_2'])->toBe('XC')
            ->and(json_decode($record->projection, true)['iso_code_3'])->toBe('XCT');
    }
    expect(json_decode($country->retained_positions, true))->toBe([4 => 2, 9 => 'retained-country', 10 => null]);

    $currency = $before->firstWhere('source_table', 'plenty_currency');
    expect(json_decode($currency->projection, true))->toBe(['currency_code' => 'XTS', 'html_sign' => '&#9733;', 'unicode_sign' => '★'])
        ->and(json_decode($currency->retained_positions, true))->toBe([4 => 4, 5 => 5])
        ->and(json_decode($before->where('source_table', 'plenty_currency')->last()->projection, true)['currency_code'])->toBe('XEU');

    $countryName = $before->where('source_table', 'plenty_shipping_country_name')->firstWhere('disposition', 'mapped');
    expect($countryName->country_id)->toBe($country->id)
        ->and(json_decode($countryName->projection, true))->toBe(['country_source_id' => 701, 'language' => 'de', 'name' => 'Küstenland']);
    $currencyName = $before->where('source_table', 'plenty_currency_name')->firstWhere('disposition', 'mapped');
    expect($currencyName->currency_id)->toBe($currency->id)
        ->and(json_decode($currencyName->projection, true))->toBe(['currency_code' => 'XTS', 'language' => 'de', 'name' => 'Testwährung']);
    $relation = $before->where('source_table', 'plenty_currency_country_relation')->firstWhere('disposition', 'mapped');
    expect($relation->country_id)->toBe($country->id)->and($relation->currency_id)->toBe($currency->id);

    $states = $before->where('source_table', 'plenty_shipping_country_state')->where('disposition', 'unverified_key');
    expect($states)->toHaveCount(3)->and($states->pluck('country_id')->all())->toBe(array_fill(0, 3, $country->id))
        ->and($states->map(fn ($state) => json_decode($state->retained_positions, true)[3])->values()->all())->toBe([null, 'R', 'R']);
    $regional = $before->firstWhere('source_table', 'plenty_regional_language');
    expect($regional->disposition)->toBe('staged')->and(json_decode($regional->projection, true))->toBe([])
        ->and(json_decode($regional->retained_positions, true))->toBe([1 => 'test', 2 => 'unknown', 3 => 'opaque', 4 => 7]);

    $unresolved = $before->where('disposition', 'unresolved_parent')->values();
    expect($unresolved)->toHaveCount(5)
        ->and($unresolved->map(fn ($record) => json_decode($record->projection, true))->all())->toBe([
            ['country_source_id' => 999, 'language' => 'de', 'name' => 'Unresolved country name'],
            ['country_source_id' => 999],
            ['currency_code' => 'XZZ', 'language' => 'de', 'name' => 'Unresolved currency name'],
            ['currency_code' => 'XTS', 'country_source_id' => 999],
            ['currency_code' => 'XZZ', 'country_source_id' => 701],
        ]);
    expect($unresolved->pluck('country_id')->all())->toBe([null, null, null, null, $country->id])
        ->and($unresolved->pluck('currency_id')->all())->toBe([null, null, null, $currency->id, null]);

    expect(importGeo($fixture, array_map('array_reverse', $rows), 'second'))->toBe(array_map('count', $rows));
    expect($outcomes->pluck('target_id', 'key_hash')->all())->toBe($accepted);
    expect($records->get()->all())->toEqual($before->all());
    $this->assertDatabaseCount('import_checkpoints', 14);
    $this->assertDatabaseCount('reference_outbox', 0);
});

it('preserves staged identities and retained floats across PHP serialization settings', function (): void {
    $fixture = IdentityFixture::create();
    $rows = geoSnapshot();
    $value = 1.2345678901234567;
    $rows['plenty_shipping_country'][0][8] = $value;
    $rows['plenty_shipping_country_state'][0][3] = $value;
    $rows['plenty_regional_language'][0][1] = $value;
    $records = DB::table('geo_import_records')->where('tenant_id', $fixture->tenant->id)->orderBy('id');

    $previous = ini_get('serialize_precision');
    try {
        ini_set('serialize_precision', '3');
        expect(importGeo($fixture, $rows, 'low-precision'))->toBe(array_map('count', $rows));
        expect(ini_get('serialize_precision'))->toBe('3');
        $before = $records->get();

        ini_set('serialize_precision', '-1');
        foreach (['plenty_shipping_country_state', 'plenty_regional_language'] as $table) {
            $legacyKey = hash('sha256', json_encode($rows[$table][0], JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
            expect($before->firstWhere('source_table', $table)->source_key)->toBe($legacyKey);
        }

        expect(importGeo($fixture, array_map('array_reverse', $rows), 'round-trip-precision'))->toBe(array_map('count', $rows));
        expect($records->get()->all())->toEqual($before->all());
        foreach (['plenty_shipping_country' => 9, 'plenty_shipping_country_state' => 4, 'plenty_regional_language' => 2] as $table => $position) {
            $record = $before->firstWhere('source_table', $table);
            $retained = json_decode($record->retained_positions, true, flags: JSON_THROW_ON_ERROR);
            expect($retained[$position])->toBe($value);
        }

        $this->assertDatabaseCount('import_outcomes', 16);
        $this->assertDatabaseCount('reference_outbox', 0);
    } finally {
        ini_set('serialize_precision', $previous);
    }
});

it('quarantines malformed rows and changes to a previously accepted localization', function (): void {
    $fixture = IdentityFixture::create();
    $rows = geoSnapshot();
    importGeo($fixture, $rows, 'first');

    $rows['plenty_shipping_country_name'][0][3] = 'Changed translation';
    $rows['plenty_shipping_country_name'][] = [21, 701, 'fr'];
    $rows['plenty_shipping_country_name'][] = [22, 701, '', 'Missing language key'];
    $counts = importGeo($fixture, $rows, 'second');
    expect($counts['plenty_shipping_country_name'])->toBe(4);
    expect(importGeo($fixture, $rows, 'second'))->toBe($counts);
    expect(DB::table('import_outcomes')->where('tenant_id', $fixture->tenant->id)->whereNotNull('reason')->orderBy('position')
        ->pluck('reason')->all())->toBe(['changed_row', 'unknown_shape', 'missing_key']);
    $name = DB::table('geo_import_records')->where('source_table', 'plenty_shipping_country_name')->where('disposition', 'mapped')->sole();
    expect(json_decode($name->projection, true)['name'])->toBe('Küstenland');
    $this->assertDatabaseCount('geo_import_records', 16);
    $this->assertDatabaseCount('reference_outbox', 0);
});

it('resolves parents only within the active tenant and the current source system', function (): void {
    $first = IdentityFixture::create();
    $second = IdentityFixture::create();
    $rows = geoSnapshot();
    importGeo($first, $rows, 'first');

    $rows['plenty_shipping_country'] = [];
    $rows['plenty_currency'] = [];
    importGeo($second, $rows, 'first');
    importGeo($first, $rows, 'first', 'other-fixture-source');

    foreach ([[$second->tenant->id, 'fixture-source'], [$first->tenant->id, 'other-fixture-source']] as [$tenantId, $source]) {
        $records = DB::table('geo_import_records')->where('tenant_id', $tenantId)->where('source_system', $source)->get();
        expect($records)->toHaveCount(12)->and($records->where('disposition', 'unresolved_parent'))->toHaveCount(11)
            ->and($records->pluck('country_id')->filter())->toBeEmpty()
            ->and($records->pluck('currency_id')->filter())->toBeEmpty();
    }
});

it('rolls back a geography write when its checkpoint is interrupted and can resume', function (): void {
    $fixture = IdentityFixture::create();
    $rows = geoSnapshot();
    $table = 'plenty_shipping_country_name';
    $sourceHash = hash('sha256', serialize(['fixture-source', $table]));
    $armed = true;
    ImportCheckpoint::updated(function (ImportCheckpoint $checkpoint) use (&$armed, $sourceHash): void {
        if ($armed && $checkpoint->source_hash === $sourceHash) {
            $armed = false;
            throw new RuntimeException('Synthetic geography interruption');
        }
    });

    expect(fn () => importGeo($fixture, $rows, 'first'))->toThrow(RuntimeException::class, 'Synthetic geography interruption');
    $this->assertDatabaseMissing('geo_import_records', ['source_table' => $table]);
    $this->assertDatabaseHas('import_checkpoints', ['source_hash' => $sourceHash, 'position' => 0]);

    expect(importGeo($fixture, $rows, 'first'))->toBe(array_map('count', $rows));
    $this->assertDatabaseCount('geo_import_records', 16);
    $this->assertDatabaseCount('reference_outbox', 0);
});
