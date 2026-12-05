<?php

use App\Modules\Import\Models\ImportCheckpoint;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\IdentityFixture;
use Tests\Support\TenantSettingsFixture;

it('maps each verified layout and preserves positional provenance and target identities on replay', function (): void {
    $tenant = IdentityFixture::create();
    $rows = TenantSettingsFixture::rows();
    $counts = array_map('count', $rows);
    expect(TenantSettingsFixture::import($tenant, $rows))->toBe($counts);

    $stores = DB::table('stores')->orderBy('source_id')->get();
    $warehouse = DB::table('warehouses')->sole();
    $locations = DB::table('accounting_locations')->orderBy('source_id')->get();
    $targets = DB::table('import_outcomes')->orderBy('id')->pluck('target_id')->all();

    expect($stores)->toHaveCount(2)
        ->and($stores->pluck('id')->unique())->toHaveCount(2)
        ->and($stores->pluck('type')->all())->toBe(['fixture-type', 'fixture-type'])
        ->and($stores->pluck('name')->all())->toBe(['Twin shop', 'Twin shop'])
        ->and($stores->pluck('store_identifier')->map(fn ($id) => (int) $id)->all())->toBe([301, 302])
        ->and(json_decode($stores[0]->retained_positions, true, flags: JSON_THROW_ON_ERROR))->toBe([
            5 => 'retained shop value',
            6 => 43,
        ]);
    expect($warehouse->tenant_id)->toBe($tenant->tenant->id)
        ->and($warehouse->source_installation)->toBe('fixture-installation-a')
        ->and((int) $warehouse->source_id)->toBe(71)
        ->and($warehouse->name)->toBe('Fixture depot')
        ->and((int) $warehouse->type_id)->toBe(7)
        ->and((int) $warehouse->storage_location_type)->toBe(13)
        ->and((int) $warehouse->storage_location_zone)->toBe(14)
        ->and((int) $warehouse->logistics_type)->toBe(21);
    $retained = json_decode($warehouse->retained_positions, true, flags: JSON_THROW_ON_ERROR);
    $retainedPositions = array_values(array_diff(range(1, 27), [1, 2, 7, 13, 14, 21]));
    expect(array_keys($retained))->toEqualCanonicalizing($retainedPositions)
        ->and($retained[3])->toBe('retained warehouse value');
    expect($locations->pluck('source_id')->map(fn ($id) => (int) $id)->all())->toBe([71, 72])
        ->and($locations->pluck('country_source_id')->map(fn ($id) => (int) $id)->all())->toBe([51, 52])
        ->and($locations->pluck('name')->all())->toBe(['Fixture ledger A', 'Fixture ledger B'])
        ->and($locations->pluck('store_id')->all())->toBe($stores->pluck('id')->all())
        ->and($targets)->toBe([...$stores->pluck('id')->all(), $warehouse->id, ...$locations->pluck('id')->all()]);

    $reordered = array_map('array_reverse', $rows);
    expect(TenantSettingsFixture::import($tenant, $reordered, 'reordered'))->toBe($counts)
        ->and(TenantSettingsFixture::import($tenant, $reordered, 'reordered'))->toBe($counts)
        ->and(DB::table('import_outcomes')->whereNotNull('target_id')->orderBy('id')->pluck('target_id')->all())->toBe($targets)
        ->and(DB::table('import_outcomes')->whereNotNull('reason')->count())->toBe(0);
    $this->assertDatabaseCount('stores', 2);
    $this->assertDatabaseCount('warehouses', 1);
    $this->assertDatabaseCount('accounting_locations', 2);
    $this->assertDatabaseCount('import_checkpoints', 6);
    $this->assertDatabaseCount('reference_outbox', 0);
});

it('isolates identical keys across organisations and across installations within a tenant', function (): void {
    $first = IdentityFixture::create();
    $second = IdentityFixture::create();
    $rows = TenantSettingsFixture::rows();
    TenantSettingsFixture::import($first, $rows);
    TenantSettingsFixture::import($second, $rows, installation: 'fixture-installation-b');
    TenantSettingsFixture::import($first, $rows, installation: 'fixture-installation-c');

    foreach (['stores', 'warehouses', 'accounting_locations'] as $table) {
        expect(DB::table($table)->where('source_id', 71)->pluck('id')->unique())->toHaveCount(3);
    }

    $byId = DB::table('stores')->get()->keyBy('id');
    foreach (DB::table('accounting_locations')->get() as $location) {
        $store = $byId[$location->store_id];
        expect($store->tenant_id)->toBe($location->tenant_id)
            ->and($store->source_installation)->toBe($location->source_installation);
    }

    $location = DB::table('accounting_locations')->where('tenant_id', $first->tenant->id)
        ->where('source_installation', 'fixture-installation-a')->where('source_id', 71)->sole();
    foreach (['fixture-installation-b', 'fixture-installation-c'] as $otherInstallation) {
        $foreignStore = $byId->firstWhere('source_installation', $otherInstallation);
        expect(fn () => DB::transaction(fn () => DB::table('accounting_locations')->where('id', $location->id)
            ->update(['store_id' => $foreignStore->id])))->toThrow(QueryException::class);
    }
});

it('quarantines missing ambiguous and foreign installation assignments with row provenance', function (): void {
    $intake = IdentityFixture::create();
    $other = IdentityFixture::create();
    $rows = TenantSettingsFixture::rows();
    $counts = array_map('count', $rows);
    $source = 'fixture-installation-a';
    $scenarios = [
        'missing_assignment' => [],
        'ambiguous_assignment' => [$source => [$intake->tenant->id, $other->tenant->id]],
        'tenant_mismatch' => [$source => [$other->tenant->id]],
    ];

    foreach ($scenarios as $snapshot => $assignments) {
        expect(TenantSettingsFixture::import($intake, $rows, $snapshot, $source, $assignments))->toBe($counts)
            ->and(TenantSettingsFixture::import($intake, $rows, $snapshot, $source, $assignments))->toBe($counts);

        foreach ($counts as $table => $count) {
            $checkpoint = DB::table('import_checkpoints')->where([
                'tenant_id' => $intake->tenant->id,
                'source_hash' => hash('sha256', serialize([$source, $table])),
                'snapshot_hash' => hash('sha256', $snapshot),
            ])->sole();
            $outcomes = DB::table('import_outcomes')->where('checkpoint_id', $checkpoint->id)->orderBy('position')->get();
            expect((int) $checkpoint->position)->toBe($count)
                ->and($outcomes->pluck('reason')->all())->toBe(array_fill(0, $count, $snapshot))
                ->and($outcomes->pluck('position')->map(fn ($position) => (int) $position)->all())->toBe(range(1, $count))
                ->and($outcomes->pluck('target_id')->filter())->toBeEmpty();
        }
    }

    $this->assertDatabaseCount('stores', 0);
    $this->assertDatabaseCount('warehouses', 0);
    $this->assertDatabaseCount('accounting_locations', 0);
    $this->assertDatabaseCount('reference_outbox', 0);
});

it('quarantines changed rows and ambiguous or unresolved shop references before linking locations', function (): void {
    $tenant = IdentityFixture::create();
    $rows = TenantSettingsFixture::rows();
    $rows['plenty_webstore'][] = ['00071', 'fixture-type', 301, 'Conflicting shop', null, 43];
    $rows['plenty_webstore'][] = [73, 'wrong width'];
    $rows['plenty_storehouse'][] = array_replace($rows['plenty_storehouse'][0], [0 => 74, 6 => 'invalid type']);
    $rows['plenty_accounting_location'][] = [73, 52, 'Missing shop', 999];
    $counts = array_map('count', $rows);

    expect(TenantSettingsFixture::import($tenant, $rows))->toBe($counts)
        ->and(TenantSettingsFixture::import($tenant, $rows))->toBe($counts)
        ->and(DB::table('import_outcomes')->whereNotNull('reason')->orderBy('id')->pluck('reason')->all())
        ->toBe(['changed_row', 'unknown_shape', 'invalid_fields', 'ambiguous_shop', 'unresolved_shop'])
        ->and(DB::table('stores')->where('source_id', 71)->value('name'))->toBe('Twin shop')
        ->and((int) DB::table('accounting_locations')->sole()->source_id)->toBe(72);

    $original = TenantSettingsFixture::rows();
    $original['plenty_webstore'] = [];
    TenantSettingsFixture::import($tenant, $original, installation: 'fixture-installation-c');
    $other = IdentityFixture::create();
    TenantSettingsFixture::import($other, $original, installation: 'fixture-installation-b');

    $this->assertDatabaseCount('accounting_locations', 1);
    $this->assertDatabaseCount('reference_outbox', 0);
});

it('rolls back an interrupted target and its outcome then resumes the same snapshot', function (): void {
    $tenant = IdentityFixture::create();
    $rows = TenantSettingsFixture::rows();
    $sourceHash = hash('sha256', serialize(['fixture-installation-a', 'plenty_accounting_location']));
    $interrupt = true;
    ImportCheckpoint::updated(function (ImportCheckpoint $checkpoint) use (&$interrupt, $sourceHash): void {
        if ($interrupt && $checkpoint->source_hash === $sourceHash && $checkpoint->position === 2) {
            $interrupt = false;
            throw new RuntimeException('Synthetic settings interruption');
        }
    });

    expect(fn () => TenantSettingsFixture::import($tenant, $rows))->toThrow(RuntimeException::class, 'Synthetic settings interruption');
    $this->assertDatabaseHas('import_checkpoints', ['source_hash' => $sourceHash, 'position' => 1]);
    $this->assertDatabaseMissing('import_outcomes', ['source_hash' => $sourceHash, 'position' => 2]);
    $this->assertDatabaseMissing('accounting_locations', ['source_id' => 72]);
    $priorTargets = DB::table('import_outcomes')->orderBy('id')->pluck('target_id')->all();

    expect(TenantSettingsFixture::import($tenant, $rows))->toBe(array_map('count', $rows))
        ->and(DB::table('import_outcomes')->orderBy('id')->limit(4)->pluck('target_id')->all())->toBe($priorTargets);
    $this->assertDatabaseCount('accounting_locations', 2);
    $this->assertDatabaseCount('import_outcomes', 5);
    $this->assertDatabaseCount('reference_outbox', 0);
});

it('quarantines references to an accepted shop with a rejected occurrence in a later snapshot', function (): void {
    $tenant = IdentityFixture::create();
    $original = TenantSettingsFixture::rows();
    $original['plenty_webstore'][0][0] = 0;
    $original['plenty_accounting_location'][0][3] = 0;
    TenantSettingsFixture::import($tenant, $original);

    $defaultShop = DB::table('stores')->where('source_id', 0)->sole();
    $this->assertDatabaseHas('accounting_locations', ['source_id' => 71, 'store_id' => $defaultShop->id]);
    $later = [
        'plenty_webstore' => [
            ['000', 'missing columns'],
            [0 => '000', 2 => 301, 3 => 'Missing middle position'],
            [72, 'fixture-type', 'invalid identifier', 'Twin shop', null, 44],
        ],
        'plenty_storehouse' => [],
        'plenty_accounting_location' => [[91, 51, 'Ambiguous default', 0], [92, 52, 'Ambiguous other', 72]],
    ];

    $counts = array_map('count', $later);
    expect(TenantSettingsFixture::import($tenant, $later, 'rejected-shops'))->toBe($counts)
        ->and(TenantSettingsFixture::import($tenant, $later, 'rejected-shops'))->toBe($counts)
        ->and(DB::table('import_outcomes')->whereNotNull('reason')->orderBy('id')->pluck('reason')->all())
        ->toBe(['unknown_shape', 'unknown_shape', 'invalid_fields', 'ambiguous_shop', 'ambiguous_shop']);
    $this->assertDatabaseHas('import_outcomes', ['reason' => 'unknown_shape', 'rejected_key_hash' => hash('sha256', '0')]);
    $this->assertDatabaseHas('import_outcomes', ['reason' => 'invalid_fields', 'rejected_key_hash' => hash('sha256', '72')]);
    $this->assertDatabaseCount('stores', 2);
    $this->assertDatabaseCount('accounting_locations', 2);
});

it('requires current snapshot evidence before linking locations to previously imported shops', function (): void {
    $tenant = IdentityFixture::create();
    $original = TenantSettingsFixture::rows();
    TenantSettingsFixture::import($tenant, $original);
    $later = [
        'plenty_webstore' => [$original['plenty_webstore'][1]],
        'plenty_storehouse' => [],
        'plenty_accounting_location' => [[91, 51, 'Omitted shop', 71], [92, 52, 'Repeated shop', 72]],
    ];

    $counts = array_map('count', $later);
    expect(TenantSettingsFixture::import($tenant, $later, 'partial-snapshot'))->toBe($counts)
        ->and(TenantSettingsFixture::import($tenant, $later, 'partial-snapshot'))->toBe($counts);
    $this->assertDatabaseHas('import_outcomes', ['reason' => 'unresolved_shop']);
    $this->assertDatabaseHas('import_outcomes', ['replayed_key_hash' => hash('sha256', '72')]);
    $this->assertDatabaseMissing('accounting_locations', ['source_id' => 91]);
    $this->assertDatabaseHas('accounting_locations', ['source_id' => 92]);
    $this->assertDatabaseCount('accounting_locations', 3);
});

it('preserves replay and change outcomes for accepted locations whose shop is omitted', function (): void {
    $tenant = IdentityFixture::create();
    $original = TenantSettingsFixture::rows();
    TenantSettingsFixture::import($tenant, $original);
    $locationIds = DB::table('accounting_locations')->orderBy('source_id')->pluck('id')->all();
    $later = [
        'plenty_webstore' => [$original['plenty_webstore'][1]],
        'plenty_storehouse' => [],
        'plenty_accounting_location' => array_reverse($original['plenty_accounting_location']),
    ];

    $counts = array_map('count', $later);
    expect(TenantSettingsFixture::import($tenant, $later, 'replayed-locations'))->toBe($counts);
    $this->assertDatabaseMissing('import_outcomes', ['reason' => 'unresolved_shop']);

    $later['plenty_accounting_location'][1][2] = 'Edited ledger A';
    expect(TenantSettingsFixture::import($tenant, $later, 'edited-location'))->toBe($counts)
        ->and(TenantSettingsFixture::import($tenant, $later, 'edited-location'))->toBe($counts)
        ->and(DB::table('accounting_locations')->orderBy('source_id')->pluck('id')->all())->toBe($locationIds);
    $this->assertDatabaseHas('accounting_locations', ['source_id' => 71, 'name' => 'Fixture ledger A']);
    $change = DB::table('import_outcomes')->whereNotNull('reason')->sole();
    expect($change->reason)->toBe('changed_row')
        ->and($change->conflicting_key_hash)->toBe(hash('sha256', '71'))
        ->and($change->fingerprint)->not->toBeNull();
});

it('quarantines an invalid shop key for both accepted and new locations', function (): void {
    $tenant = IdentityFixture::create();
    $original = TenantSettingsFixture::rows();
    TenantSettingsFixture::import($tenant, $original);
    $targets = DB::table('accounting_locations')->orderBy('source_id')->get()->all();
    $later = [
        'plenty_webstore' => $original['plenty_webstore'],
        'plenty_storehouse' => [],
        'plenty_accounting_location' => [
            [71, 51, 'Fixture ledger A', 'bad-shop-id'],
            [91, 51, 'New ledger', 'bad-shop-id'],
        ],
    ];

    $counts = array_map('count', $later);
    expect(TenantSettingsFixture::import($tenant, $later, 'invalid-references'))->toBe($counts)
        ->and(TenantSettingsFixture::import($tenant, $later, 'invalid-references'))->toBe($counts)
        ->and(DB::table('accounting_locations')->orderBy('source_id')->get()->all())->toEqual($targets);
    $this->assertDatabaseMissing('import_outcomes', ['reason' => 'changed_row']);
    $rejections = DB::table('import_outcomes')->where('reason', 'unresolved_shop')->orderBy('position')->get();
    expect($rejections->pluck('rejected_key_hash')->all())->toBe([hash('sha256', '71'), hash('sha256', '91')]);
    $this->assertDatabaseHas('import_checkpoints', [
        'source_table_hash' => hash('sha256', 'plenty_accounting_location'),
        'snapshot_hash' => hash('sha256', 'invalid-references'),
        'position' => 2,
    ]);
});
