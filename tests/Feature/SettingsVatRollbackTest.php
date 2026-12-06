<?php

namespace Tests\Feature;

use App\Foundation\Import\HistoricalRows;
use App\Foundation\Import\IncompleteRejectedKeyProvenance;
use App\Foundation\Settings\AccountingLocationIdentity;
use App\Foundation\Tenancy\TenantContext;
use App\Modules\Import\Application\SequentialRows;
use App\Modules\SettingsGeo\Domain\GeoSourceTable;
use App\Modules\SettingsTenant\Domain\IdentitySourceTable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\IdentityFixture;
use Tests\Support\TenantSettingsFixture;
use Tests\Support\VatSettingsFixture as Vat;
use Tests\TestCase;
use UnexpectedValueException;

final class SettingsVatRollbackTest extends TestCase
{
    use DatabaseMigrations;

    public function test_it_recovers_parent_rejections_committed_before_the_upgrade(): void
    {
        $identity = IdentityFixture::create(['settings.vat.read']);
        $parents = Vat::parents($identity);
        $migration = require app_path('Modules/Import/Database/Migrations/2026_01_01_000005_verify_import_rejected_keys.php');
        $migration->down();

        $countrySnapshot = 'prior-country-rejection';
        $locationSnapshot = 'prior-location-rejection';
        $countryRows = [[301], [null]];
        $locationRows = [[71]];
        $country = GeoSourceTable::Country;
        $location = IdentitySourceTable::AccountingLocation;

        // The baseline passed no partial-key extractor for these two tables.
        app(TenantContext::class)->run($identity->tenant->id, function () use ($country, $location, $countrySnapshot, $locationSnapshot, $countryRows, $locationRows): void {
            $snapshots = [
                [$country, $countrySnapshot, $countryRows, GeoSourceTable::cases()],
                [$location, $locationSnapshot, $locationRows, IdentitySourceTable::cases()],
            ];
            foreach ($snapshots as [$parent, $snapshot, $rejected, $tables]) {
                foreach ($tables as $table) {
                    $rows = $table === $parent ? $rejected : [];
                    $this->assertSame(count($rows), app(HistoricalRows::class)->execute(
                        Vat::INSTALLATION,
                        $table->value,
                        $snapshot,
                        new SequentialRows($rows),
                        $table->width(),
                        $table->sourceKey(...),
                        fn () => throw new UnexpectedValueException('The baseline must quarantine these rows.'),
                    ));
                }
            }
        });

        $rejections = DB::table('import_outcomes')->where('reason', 'unknown_shape')->orderBy('id');
        $this->assertSame([null, null, null], (clone $rejections)->pluck('rejected_key_hash')->all());
        $checkpoints = DB::table('import_checkpoints')->orderBy('id')->get(['id', 'position'])->all();
        $outcomes = DB::table('import_outcomes')->orderBy('id')->get(['id', 'target_id', 'reason'])->all();
        $migration->up();

        $importCountryChild = fn () => Vat::import($identity, [Vat::configuration(703)], [], [Vat::evidence(703)], $countrySnapshot);
        $importLocationChild = fn () => Vat::import($identity, [], [Vat::posting(803)], [], $locationSnapshot);
        expect($importCountryChild)->toThrow(IncompleteRejectedKeyProvenance::class, $country->value);
        expect($importLocationChild)->toThrow(IncompleteRejectedKeyProvenance::class, $location->value);
        $this->assertEquals($checkpoints, DB::table('import_checkpoints')->orderBy('id')->get(['id', 'position'])->all());
        $this->assertEquals($outcomes, DB::table('import_outcomes')->orderBy('id')->get(['id', 'target_id', 'reason'])->all());
        $this->assertDatabaseCount('vat_configurations', 0);
        $this->assertDatabaseCount('posting_accounts', 0);

        expect(fn () => Vat::countries($identity, [[301]], $countrySnapshot))->toThrow(UnexpectedValueException::class);
        $this->assertSame([null, null, null], (clone $rejections)->pluck('rejected_key_hash')->all());
        expect($importCountryChild)->toThrow(IncompleteRejectedKeyProvenance::class, $country->value);

        $locations = TenantSettingsFixture::rows();
        $locations[IdentitySourceTable::Store->value] = [];
        $locations[IdentitySourceTable::Warehouse->value] = [];
        $locations[$location->value] = $locationRows;
        TenantSettingsFixture::import($identity, $locations, $locationSnapshot, Vat::INSTALLATION, assignments: []);
        $this->assertSame([null, null, null], (clone $rejections)->pluck('rejected_key_hash')->all());
        expect($importLocationChild)->toThrow(IncompleteRejectedKeyProvenance::class, $location->value);

        $forwardOnly = static function () use ($countryRows): iterable {
            yield from $countryRows;
        };
        for ($replay = 0; $replay < 2; $replay++) {
            Vat::countries($identity, $forwardOnly(), $countrySnapshot);
            TenantSettingsFixture::import($identity, $locations, $locationSnapshot, Vat::INSTALLATION);
            $this->assertEquals($checkpoints, DB::table('import_checkpoints')->orderBy('id')->get(['id', 'position'])->all());
            $this->assertEquals($outcomes, DB::table('import_outcomes')->orderBy('id')->get(['id', 'target_id', 'reason'])->all());
            $this->assertSame([
                hash('sha256', GeoSourceTable::key(301)),
                null,
                hash('sha256', '71'),
            ], (clone $rejections)->pluck('rejected_key_hash')->all());
        }

        $this->assertSame([Vat::VAT => 1, Vat::POSTING => 0], $importCountryChild());
        $this->assertSame([Vat::VAT => 0, Vat::POSTING => 1], $importLocationChild());
        $this->assertDatabaseHas('import_outcomes', ['reason' => 'unresolved_country', 'rejected_key_hash' => hash('sha256', '703')]);
        $this->assertDatabaseHas('import_outcomes', ['reason' => 'unresolved_location', 'rejected_key_hash' => hash('sha256', '803')]);
        $this->assertDatabaseCount('vat_configurations', 0);
        $this->assertDatabaseCount('posting_accounts', 0);

        $this->assertSame([Vat::VAT => 1, Vat::POSTING => 1], Vat::import($identity, [Vat::configuration()], [Vat::posting()], [Vat::evidence()], 'clean-control'));
        $this->assertDatabaseHas('vat_configurations', ['source_id' => 701, 'country_id' => $parents['countries'][0], 'location_id' => $parents['locations'][71]]);
        $path = '/api/v1/tenants/'.$identity->tenant->id.'/settings/posting-accounts?location_id='.$parents['locations'][71];
        $this->getJson($path, $identity->headers())->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.source_id', 801);
    }

    public function test_it_recovers_parent_rejections_across_pages_atomically(): void
    {
        $identity = IdentityFixture::create();
        $snapshot = 'prior-paged-rejections';
        $country = GeoSourceTable::Country;
        $rows = [...array_fill(0, 257, [301]), [302]];
        app(TenantContext::class)->run($identity->tenant->id, fn () => app(HistoricalRows::class)->execute(
            Vat::INSTALLATION,
            $country->value,
            $snapshot,
            new SequentialRows($rows),
            $country->width(),
            $country->sourceKey(...),
            fn () => throw new UnexpectedValueException('The baseline must quarantine these rows.'),
        ));

        $ledger = DB::table('import_outcomes')->where('reason', 'unknown_shape');
        expect(fn () => Vat::countries($identity, array_slice($rows, 0, -1), $snapshot))->toThrow(UnexpectedValueException::class);
        $this->assertSame(258, (clone $ledger)->whereNull('rejected_key_hash')->count());

        DB::enableQueryLog();
        try {
            Vat::countries($identity, $rows, $snapshot);
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $pages = array_filter($queries, fn (array $query): bool => str_contains(strtolower($query['query']), 'limit 256'));
        $this->assertCount(2, $pages);
        $this->assertSame(257, (clone $ledger)->where('rejected_key_hash', hash('sha256', $country->key(301)))->count());
        $this->assertSame(1, (clone $ledger)->where('rejected_key_hash', hash('sha256', $country->key(302)))->count());
        $this->assertSame(258, $ledger->count());
        $this->assertDatabaseHas('import_checkpoints', ['snapshot_hash' => hash('sha256', $snapshot), 'position' => 258, 'parent_stream_completed' => true]);
    }

    public function test_it_waits_for_interrupted_parent_streams_before_linking_new_vat_rows(): void
    {
        $identity = IdentityFixture::create(['settings.vat.read']);
        $parents = Vat::parents($identity);
        $countrySnapshot = 'interrupted-country';
        $country = [301, 'Fixture Coast', null, 2, 4, 'XC', 'XCT', 'de', null, null, null];
        $locationSnapshot = 'interrupted-location';
        $locations = TenantSettingsFixture::rows();
        $location = $locations['plenty_accounting_location'][0];
        $interrupted = static function (array $row): iterable {
            yield $row;
            throw new RuntimeException('Parent reader was interrupted.');
        };

        expect(fn () => Vat::countries($identity, $interrupted($country), $countrySnapshot))
            ->toThrow(RuntimeException::class, 'Parent reader was interrupted.');
        $locations['plenty_accounting_location'] = $interrupted($location);
        expect(fn () => TenantSettingsFixture::import($identity, $locations, $locationSnapshot, Vat::INSTALLATION))
            ->toThrow(RuntimeException::class, 'Parent reader was interrupted.');

        $importVat = fn () => Vat::import($identity, [Vat::configuration(703)], [], [Vat::evidence(703)], $countrySnapshot);
        $importAccounts = fn () => Vat::import($identity, [], [Vat::posting(803)], [], $locationSnapshot);
        $importCheckpoints = DB::table('import_checkpoints')->whereIn('source_table_hash', [hash('sha256', Vat::VAT), hash('sha256', Vat::POSTING)]);
        expect($importVat)->toThrow(IncompleteRejectedKeyProvenance::class, 'plenty_shipping_country');
        expect($importAccounts)->toThrow(IncompleteRejectedKeyProvenance::class, 'plenty_accounting_location');
        $this->assertSame(0, $importCheckpoints->count());

        Vat::countries($identity, [$country, [301]], $countrySnapshot);
        $locations['plenty_accounting_location'] = [$location, [71]];
        TenantSettingsFixture::import($identity, $locations, $locationSnapshot, Vat::INSTALLATION);
        $this->assertSame([Vat::VAT => 1, Vat::POSTING => 0], $importVat());
        $this->assertSame([Vat::VAT => 0, Vat::POSTING => 1], $importAccounts());
        $this->assertDatabaseHas('import_outcomes', ['reason' => 'unresolved_country', 'rejected_key_hash' => hash('sha256', '703')]);
        $this->assertDatabaseHas('import_outcomes', ['reason' => 'unresolved_location', 'rejected_key_hash' => hash('sha256', '803')]);
        $this->assertDatabaseCount('vat_configurations', 0);
        $path = '/api/v1/tenants/'.$identity->tenant->id.'/settings/posting-accounts?location_id='.$parents['locations'][71];
        $this->getJson($path, $identity->headers())->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_it_can_reapply_a_snapshot_after_rolling_back_its_module(): void
    {
        $identity = IdentityFixture::create(['settings.vat.read']);
        Vat::parents($identity);
        $configuration = [Vat::configuration()];
        $accounts = [Vat::posting()];
        $evidence = [Vat::evidence()];

        Vat::import($identity, $configuration, $accounts, $evidence);
        $this->assertDatabaseCount('import_checkpoints', 14);
        $this->assertDatabaseCount('import_outcomes', 9);

        $migration = require app_path('Modules/SettingsVat/Database/Migrations/2026_01_01_000007_create_settings_vat_tables.php');
        $assignments = require app_path('Modules/SettingsVat/Database/Migrations/2026_01_01_000015_create_vat_snapshot_assignments.php');
        $assignments->down();
        $migration->down();
        $this->assertDatabaseCount('import_checkpoints', 12);
        $this->assertDatabaseCount('import_outcomes', 7);
        $this->assertDatabaseCount('accounting_locations', 2);
        $this->assertDatabaseCount('geo_import_records', 2);
        $this->assertDatabaseHas('role_permissions', ['role_id' => $identity->roleId, 'permission' => 'settings.vat.read']);
        $migration->up();
        $assignments->up();

        $this->assertSame([Vat::VAT => 1, Vat::POSTING => 1], Vat::import($identity, $configuration, $accounts, $evidence));
        $this->assertDatabaseCount('vat_snapshot_assignments', 1);
        $this->assertDatabaseCount('vat_configurations', 1);
        $this->assertDatabaseCount('posting_accounts', 1);
        $this->assertDatabaseCount('import_checkpoints', 14);
        $this->assertDatabaseCount('import_outcomes', 9);

        Vat::countries($identity, [[301]], 'invalid-country-before-full-rollback');
        $this->assertSame(1, DB::table('import_outcomes')->where('reason', 'unknown_shape')->whereNotNull('rejected_key_hash')->count());
    }

    public function test_it_reads_a_parent_started_on_another_connection_after_the_vat_transaction_began(): void
    {
        $connection = DB::getDefaultConnection();
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Requires two connections with MariaDB repeatable reads.');
        }
        DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        config(['database.connections.vat_parent_race' => config('database.connections.'.$connection)]);
        $identity = IdentityFixture::create(['settings.vat.read']);
        Vat::parents($identity);
        $snapshot = 'concurrent-country-import';
        $country = [301, 'Fixture Coast', null, 2, 4, 'XC', 'XCT', 'de', null, null, null];

        $vatReader = function (int $offset) use ($identity, $snapshot, $country): iterable {
            $this->assertSame(0, $offset);
            $this->assertGreaterThan(0, DB::transactionLevel());
            DB::usingConnection('vat_parent_race', function () use ($identity, $snapshot, $country): void {
                $this->assertSame(0, DB::transactionLevel());
                $parent = static function () use ($country): iterable {
                    yield $country;
                    throw new RuntimeException('Concurrent parent interrupted.');
                };
                expect(fn () => Vat::countries($identity, $parent(), $snapshot))->toThrow(RuntimeException::class, 'Concurrent parent interrupted.');
            });
            yield Vat::configuration();
        };
        try {
            expect(fn () => Vat::importReaders($identity, [Vat::VAT => $vatReader, Vat::POSTING => new SequentialRows([])], [Vat::evidence()], $snapshot))
                ->toThrow(IncompleteRejectedKeyProvenance::class, 'plenty_shipping_country');
        } finally {
            DB::purge('vat_parent_race');
        }
        $this->assertDatabaseMissing('import_checkpoints', ['snapshot_hash' => hash('sha256', $snapshot), 'source_table_hash' => hash('sha256', Vat::VAT)]);
        $this->assertDatabaseCount('vat_configurations', 0);

        Vat::countries($identity, [$country, [301]], $snapshot);
        $this->assertSame([Vat::VAT => 1, Vat::POSTING => 0], Vat::import($identity, [Vat::configuration()], [], [Vat::evidence()], $snapshot));
        $this->assertDatabaseHas('import_outcomes', ['reason' => 'unresolved_country', 'rejected_key_hash' => hash('sha256', '701')]);
        $this->assertDatabaseCount('vat_configurations', 0);
    }

    public function test_it_keeps_an_inherited_parent_stream_empty_after_a_vat_link(): void
    {
        $identity = IdentityFixture::create();
        Vat::parents($identity);
        $snapshot = 'inherited-parents';
        Vat::import($identity, [Vat::configuration()], [], [Vat::evidence()], $snapshot);
        expect(fn () => Vat::countries($identity, [[301]], $snapshot))
            ->toThrow(UnexpectedValueException::class, 'The immutable parent stream has already completed.');
        $this->assertDatabaseHas('import_checkpoints', [
            'snapshot_hash' => hash('sha256', $snapshot), 'source_table_hash' => hash('sha256', 'plenty_shipping_country'),
            'position' => 0, 'parent_stream_completed' => true,
        ]);
        $this->assertDatabaseCount('vat_configurations', 1);
    }

    public function test_it_leaves_parent_streams_available_when_the_child_is_quarantined(): void
    {
        $identity = IdentityFixture::create();
        Vat::parents($identity);
        $snapshot = 'unresolved-vat-before-country';
        Vat::import($identity, [Vat::configuration(country: 303)], [], [Vat::evidence(country: 303)], $snapshot);
        $this->assertDatabaseHas('import_outcomes', ['reason' => 'unresolved_country', 'rejected_key_hash' => hash('sha256', '701')]);
        $parent = ['snapshot_hash' => hash('sha256', $snapshot), 'source_table_hash' => hash('sha256', GeoSourceTable::Country->value)];
        $this->assertDatabaseMissing('import_checkpoints', $parent);

        Vat::countries($identity, [[303, 'Fixture Island', null, 2, 4, 'XZ', 'XZT', 'de', null, null, null]], $snapshot);
        $this->assertDatabaseHas('import_checkpoints', $parent + ['position' => 1, 'parent_stream_completed' => true]);
        $this->assertDatabaseCount('vat_configurations', 0);
    }

    public function test_it_refuses_an_unauthorized_append_to_a_sealed_location_stream(): void
    {
        $identity = IdentityFixture::create(['settings.vat.read']);
        $parents = Vat::parents($identity);
        $snapshot = 'posting-before-location-append';
        Vat::import($identity, [], [Vat::posting()], [], $snapshot);
        $checkpoint = [
            'snapshot_hash' => hash('sha256', $snapshot), 'source_table_hash' => hash('sha256', IdentitySourceTable::AccountingLocation->value),
            'position' => 0, 'parent_stream_completed' => true,
        ];
        $this->assertDatabaseHas('import_checkpoints', $checkpoint);
        $outcomes = DB::table('import_outcomes')->count();
        $locations = ['plenty_webstore' => [], 'plenty_storehouse' => [], 'plenty_accounting_location' => [[71, 51, 'Fixture ledger A', 71]]];

        expect(fn () => TenantSettingsFixture::import($identity, $locations, $snapshot, Vat::INSTALLATION, assignments: []))
            ->toThrow(UnexpectedValueException::class, 'The immutable parent stream has already completed.');
        $this->assertDatabaseHas('import_checkpoints', $checkpoint);
        $this->assertDatabaseCount('import_outcomes', $outcomes);
        $resolved = app(TenantContext::class)->run($identity->tenant->id,
            fn () => app(AccountingLocationIdentity::class)->resolve(Vat::INSTALLATION, $snapshot, 71));
        $this->assertSame($parents['locations'][71], $resolved);
        $path = '/api/v1/tenants/'.$identity->tenant->id.'/settings/posting-accounts?location_id='.$resolved;
        $this->getJson($path, $identity->headers())->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.source_id', 801);
    }

    public function test_it_checks_completion_without_scanning_parent_outcomes(): void
    {
        $identity = IdentityFixture::create();
        $table = GeoSourceTable::Country->value;
        $snapshot = 'large-completed-parent';
        $source = hash('sha256', serialize([Vat::INSTALLATION, $table]));
        $checkpoint = DB::table('import_checkpoints')->insertGetId([
            'tenant_id' => $identity->tenant->id, 'source_hash' => $source, 'source_table_hash' => hash('sha256', $table),
            'snapshot_hash' => hash('sha256', $snapshot), 'position' => 2000, 'parent_stream_completed' => true,
        ]);
        foreach (array_chunk(range(1, 2000), 100) as $positions) {
            DB::table('import_outcomes')->insert(array_map(fn (int $position): array => [
                'tenant_id' => $identity->tenant->id, 'source_hash' => $source, 'checkpoint_id' => $checkpoint,
                'position' => $position, 'key_hash' => hash('sha256', (string) $position), 'target_id' => (string) $position,
            ], $positions));
        }

        DB::enableQueryLog();
        try {
            app(TenantContext::class)->run($identity->tenant->id,
                fn () => app(HistoricalRows::class)->requireParentStreamReady(Vat::INSTALLATION, $table, $snapshot));
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertCount(1, $queries);
        $this->assertStringContainsString('import_checkpoints', $queries[0]['query']);
    }

    public function test_it_resolves_new_parents_committed_after_the_vat_transaction_began(): void
    {
        $connection = DB::getDefaultConnection();
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Requires two connections with MariaDB repeatable reads.');
        }
        DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        config(['database.connections.vat_parent_race' => config('database.connections.'.$connection)]);
        $identity = IdentityFixture::create(['settings.vat.read']);
        Vat::parents($identity);
        $snapshot = 'concurrent-new-parents';

        $vatReader = function (int $offset) use ($identity, $snapshot): iterable {
            $this->assertSame(0, $offset);
            $this->assertGreaterThan(0, DB::transactionLevel());
            DB::usingConnection('vat_parent_race', function () use ($identity, $snapshot): void {
                Vat::countries($identity, [[303, 'Fixture Island', null, 2, 4, 'XZ', 'XZT', 'de', null, null, null]], $snapshot);
                $rows = TenantSettingsFixture::rows();
                $rows['plenty_accounting_location'] = [[73, 51, 'New fixture ledger', 71]];
                TenantSettingsFixture::import($identity, $rows, $snapshot, Vat::INSTALLATION);
            });
            yield Vat::configuration(country: 303, location: 73);
        };
        try {
            $counts = Vat::importReaders($identity, [Vat::VAT => $vatReader, Vat::POSTING => new SequentialRows([Vat::posting(location: 73)])], [
                Vat::evidence(country: 303, location: 73),
            ], $snapshot);
            $this->assertSame([Vat::VAT => 1, Vat::POSTING => 1], $counts);
        } finally {
            DB::purge('vat_parent_race');
        }
        $country = DB::table('geo_import_records')->where('source_key', GeoSourceTable::key(303))->value('id');
        $location = DB::table('accounting_locations')->where('source_id', 73)->value('id');
        $this->assertDatabaseHas('vat_configurations', ['source_id' => 701, 'country_id' => $country, 'location_id' => $location]);
        $this->assertDatabaseHas('posting_accounts', ['source_id' => 801, 'location_id' => $location]);
    }
}
