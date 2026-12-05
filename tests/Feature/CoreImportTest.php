<?php

namespace Tests\Feature;

use App\Foundation\Audit\AuditLog;
use App\Foundation\Tenancy\TenantContext;
use App\Modules\Import\Application\ImportRows;
use App\Modules\Import\Application\SequentialRows;
use App\Modules\Import\Domain\RowLayout;
use App\Modules\Import\Models\ImportCheckpoint;
use App\Modules\Reference\Domain\EntryStatus;
use App\Modules\Reference\Models\Entry;
use Closure;
use Generator;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\IdentityFixture;
use Tests\TestCase;
use UnexpectedValueException;

final class CoreImportTest extends TestCase
{
    // Use real row commits so the lost-acknowledgment case observes durable state.
    use DatabaseMigrations;

    private const ROWS = [
        ['A', 'alpha'],
        ['unknown', 'future', 'column'],
        ['B', 'bravo'],
    ];

    public static function interruptions(): array
    {
        return [
            'before quarantining' => ['before', 2],
            'after quarantining' => ['after', 2],
            'before accepted commit' => ['before', 3],
            'after accepted commit' => ['after', 3],
        ];
    }

    #[DataProvider('interruptions')]
    public function test_restart_matches_an_uninterrupted_import_in_another_tenant(string $window, int $cut): void
    {
        $baseline = IdentityFixture::create();
        $retry = IdentityFixture::create();
        $this->assertSame(3, $this->import($baseline, self::ROWS));
        $expected = $this->state($baseline);
        $this->assertSame([
            'entries' => ['A/alpha', 'B/bravo'],
            'audit' => ['A/alpha', 'B/bravo'],
            'outbox' => [],
            'accepted' => [hash('sha256', 'A'), hash('sha256', 'B')],
            'quarantine' => [2 => 'unknown_shape'],
            'position' => 3,
        ], $expected);

        $armed = $window === 'before';
        ImportCheckpoint::updated(function (ImportCheckpoint $checkpoint) use (&$armed, $cut): void {
            if ($armed && $checkpoint->position === $cut) {
                $armed = false;
                throw new RuntimeException('Synthetic interruption');
            }
        });

        $stream = function () use ($window, $cut): Generator {
            foreach (self::ROWS as $index => $row) {
                // Source iterator keys have no identity or position semantics.
                yield 90 => $row;

                $this->assertSame(0, DB::transactionLevel());
                if ($window === 'after' && $index + 1 === $cut) {
                    throw new RuntimeException('Synthetic interruption');
                }
            }
        };

        try {
            $this->import($retry, $stream());
            $this->fail('The simulated interruption must reach the caller.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Synthetic interruption', $exception->getMessage());
        }

        $committed = $window === 'before' ? $cut - 1 : $cut;
        $partial = $this->state($retry);
        $this->assertSame($committed, $partial['position']);
        $this->assertSame($committed === 3 ? $expected['entries'] : ['A/alpha'], $partial['entries']);
        $this->assertSame($partial['entries'], $partial['audit']);
        $this->assertSame([], $partial['outbox']);
        $this->assertSame($committed >= 2 ? $expected['quarantine'] : [], $partial['quarantine']);
        $this->assertSame($committed === 3 ? $expected['accepted'] : [hash('sha256', 'A')], $partial['accepted']);

        $this->assertSame(3, $this->import($retry, self::ROWS));
        $mappings = DB::table('import_outcomes')->where('tenant_id', $retry->tenant->id)->whereNotNull('key_hash')->orderBy('key_hash');
        $targets = $mappings->pluck('target_id', 'key_hash')->all();
        $this->assertDatabaseHas('reference_entries', ['tenant_id' => $retry->tenant->id, 'name' => 'B/bravo', 'id' => $targets[hash('sha256', 'B')]]);
        $this->assertSame(3, $this->import($retry, self::ROWS));
        $this->assertSame($targets, $mappings->pluck('target_id', 'key_hash')->all());
        $this->assertSame($expected, $this->state($retry));
        $this->assertSame($expected, $this->state($baseline));
    }

    public function test_a_reader_with_an_older_checkpoint_can_finish_after_another_reader(): void
    {
        $fixture = IdentityFixture::create();
        $overlap = function () use ($fixture): Generator {
            yield self::ROWS[0];
            $reader = function (int $committed): iterable {
                $this->assertSame(1, $committed);

                return array_slice(self::ROWS, $committed);
            };
            $this->assertSame(3, $this->import($fixture, $reader));
            yield self::ROWS[1];
            yield self::ROWS[2];
        };

        $this->assertSame(3, $this->import($fixture, $overlap()));
        $state = $this->state($fixture);
        $this->assertSame(['A/alpha', 'B/bravo'], $state['entries']);
        $this->assertSame($state['entries'], $state['audit']);
        $this->assertSame([], $state['outbox']);
        $this->assertSame([2 => 'unknown_shape'], $state['quarantine']);
    }

    public function test_a_changed_row_in_a_reordered_snapshot_commits_one_conflict_with_its_checkpoint(): void
    {
        $fixture = IdentityFixture::create();
        $this->import($fixture, [['B', 'bravo'], ['A', 'alpha']]);
        $accepted = DB::table('import_outcomes')->where('key_hash', hash('sha256', 'B'))->sole();
        $later = [['A', 'alpha'], ['B', 'changed'], ['C', 'charlie'], ['', 'missing']];

        $armed = true;
        ImportCheckpoint::updated(function (ImportCheckpoint $checkpoint) use (&$armed): void {
            if ($armed && $checkpoint->position === 2) {
                $armed = false;
                throw new RuntimeException('Interrupt conflict commit');
            }
        });
        try {
            $this->import($fixture, $later, snapshot: 'two');
            $this->fail('The conflict transaction must be interrupted.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Interrupt conflict commit', $exception->getMessage());
        }

        $checkpoint = DB::table('import_checkpoints')->where('snapshot_hash', hash('sha256', 'two'))->sole();
        $this->assertSame(1, (int) $checkpoint->position);
        $this->assertDatabaseCount('import_outcomes', 2);

        $this->assertSame(4, $this->import($fixture, $later, snapshot: 'two'));
        $this->assertSame(4, $this->import($fixture, $later, snapshot: 'two'));
        $conflict = DB::table('import_outcomes')->where('reason', 'changed_row')->sole();
        $this->assertSame($accepted->key_hash, $conflict->conflicting_key_hash);
        $this->assertSame($checkpoint->id, $conflict->checkpoint_id);
        $this->assertSame(2, (int) $conflict->position);
        $this->assertNotNull($conflict->fingerprint);
        $this->assertNotSame($accepted->fingerprint, $conflict->fingerprint);
        $this->assertEquals($accepted, DB::table('import_outcomes')->where('id', $accepted->id)->sole());
        $this->assertDatabaseHas('reference_entries', ['id' => $accepted->target_id, 'name' => 'B/bravo']);
        $this->assertSame(['A/alpha', 'B/bravo', 'C/charlie'], DB::table('reference_entries')->orderBy('name')->pluck('name')->all());
        $this->assertDatabaseCount('audit_log', 3);
        $this->assertDatabaseCount('reference_outbox', 0);
        $this->assertDatabaseCount('import_outcomes', 5);
        $this->assertDatabaseHas('import_outcomes', ['reason' => 'missing_key', 'position' => 4]);
    }

    public function test_keys_are_independent_across_source_systems_and_tables(): void
    {
        $fixture = IdentityFixture::create();
        $this->import($fixture, [['A', 'first'], ['A', 'first'], ['A', 'changed']]);
        $this->import($fixture, [['A', 'other system']], sourceSystem: 'other');
        $this->import($fixture, [['A', 'other table']], table: 'other');

        $this->assertSame(['A/first', 'A/other system', 'A/other table'], DB::table('reference_entries')->orderBy('name')->pluck('name')->all());
        $this->assertDatabaseCount('import_checkpoints', 3);
        $this->assertDatabaseCount('import_outcomes', 4);
        $this->assertDatabaseHas('import_outcomes', ['reason' => 'changed_row', 'position' => 3]);
    }

    public function test_a_destination_write_without_a_target_id_rolls_back(): void
    {
        $fixture = IdentityFixture::create();
        $rows = [['A', 'alpha'], ['B', 'bravo']];
        try {
            app(TenantContext::class)->run($fixture->tenant->id, fn () => app(ImportRows::class)->execute(
                'synthetic', 'records', 'one', new SequentialRows($rows), new RowLayout(2, fn ($row) => $row[0]),
                function (string $key, array $row): ?string {
                    $entry = Entry::query()->create(['name' => $key.'/'.$row[1], 'status' => EntryStatus::Open]);

                    return $key === 'B' ? null : $entry->id;
                },
            ));
            $this->fail('A target ID is required to commit the mapping.');
        } catch (UnexpectedValueException $exception) {
            $this->assertStringContainsString('target ID', $exception->getMessage());
        }

        $this->assertDatabaseCount('reference_entries', 1);
        $this->assertDatabaseCount('import_outcomes', 1);
        $this->assertDatabaseHas('import_checkpoints', ['position' => 1]);
        $this->assertSame(2, $this->import($fixture, function (int $committed) use ($rows): array {
            $this->assertSame(1, $committed);

            return array_slice($rows, $committed);
        }));
        $this->assertDatabaseCount('reference_entries', 2);
    }

    public function test_import_requires_an_active_tenant_even_for_an_empty_stream(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('A tenant context is required.');
        app(ImportRows::class)->execute('synthetic', 'records', 'one', new SequentialRows([]), new RowLayout(1, fn ($row) => $row[0]), fn () => null);
    }

    private function import(IdentityFixture $fixture, iterable|Closure $rows, string $sourceSystem = 'synthetic', string $table = 'records', string $snapshot = 'one'): int
    {
        Context::add('request_id', (string) Str::uuid());
        $layout = new RowLayout(2, fn (array $row): ?string => is_string($row[0]) ? $row[0] : null);

        return app(TenantContext::class)->run($fixture->tenant->id, fn () => app(ImportRows::class)->execute(
            $sourceSystem,
            $table,
            $snapshot,
            $rows instanceof Closure ? $rows : new SequentialRows($rows),
            $layout,
            function (string $key, array $row) use ($fixture): string {
                $entry = Entry::query()->create(['name' => $key.'/'.$row[1], 'status' => EntryStatus::Open]);
                app(AuditLog::class)->record($fixture->user->id, 'synthetic.entry.imported', $entry->id);

                return $entry->id;
            },
        ));
    }

    private function state(IdentityFixture $fixture): array
    {
        $tenant = $fixture->tenant->id;
        $entries = DB::table('reference_entries')->where('tenant_id', $tenant)->orderBy('name')->pluck('name', 'id');
        $effects = function (string $table, string $reference) use ($tenant, $entries): array {
            return DB::table($table)->where('tenant_id', $tenant)->pluck($reference)
                ->map(fn (string $id): string => $entries[$id])->sort()->values()->all();
        };
        $outcomes = DB::table('import_outcomes')->where('tenant_id', $tenant)->orderBy('position');

        return [
            'entries' => $entries->values()->all(),
            'audit' => $effects('audit_log', 'subject_id'),
            'outbox' => $effects('reference_outbox', 'entry_id'),
            'accepted' => (clone $outcomes)->whereNotNull('key_hash')->pluck('key_hash')->all(),
            'quarantine' => (clone $outcomes)->whereNotNull('reason')->pluck('reason', 'position')->all(),
            'position' => (int) DB::table('import_checkpoints')->where('tenant_id', $tenant)->sole()->position,
        ];
    }
}
