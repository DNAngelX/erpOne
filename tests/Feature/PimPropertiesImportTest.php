<?php

use App\Foundation\Import\HistoricalSnapshotProgress;
use App\Foundation\Tenancy\TenantContext;
use App\Modules\PimProperties\Application\ImportProperties;
use App\Modules\PimProperties\Application\ReadRetainedPropertyField;
use App\Modules\PimProperties\Application\ValidatePropertySelection;
use App\Modules\PimProperties\Domain\PropertySelectionOption;
use App\Modules\PimProperties\Domain\PropertyType;
use App\Modules\PimProperties\Models\RetainedPropertyRow;
use Illuminate\Support\Facades\DB;
use Tests\Support\IdentityFixture;

function importProperties(IdentityFixture $identity, array $tables, string $snapshot = 'properties-a', ?array $assignments = null): array
{
    $installation = 'fixture-properties';
    $readers = array_map(fn (array $rows): callable => fn (int $offset): iterable => array_slice($rows, $offset), $tables);

    return app(TenantContext::class)->run($identity->tenant->id, fn (): array => app(ImportProperties::class)->execute(
        $installation,
        $snapshot,
        $assignments ?? [$installation => [$identity->tenant->id]],
        $readers,
    ));
}

it('rejects an incompatible selection and exposes a retained legacy field with tenant-scoped provenance', function (): void {
    $identity = IdentityFixture::create();
    $other = IdentityFixture::create();
    $table = 'plenty_property';
    $rows = [[$table], [51, 'legacy type', 'fixture field', 7, null, null]];
    expect(importProperties($identity, [$table => $rows]))->toBe([$table => 2]);

    $target = DB::table('retained_property_rows')->sole();
    app(TenantContext::class)->run($identity->tenant->id, function () use ($target, $table): void {
        expect(fn () => app(ValidatePropertySelection::class)->execute(
            'finish', PropertyType::Scalar, new PropertySelectionOption('blue', 'finish'),
        ))->toThrow(InvalidArgumentException::class, 'This property type does not accept a selection.');

        $read = app(ReadRetainedPropertyField::class);
        expect($read->execute($target->id, 3))->toBe([
            'value' => 'fixture field',
            'source_table' => $table,
            'disposition' => 'archive-v1-project-explicit-parity',
            'installation' => 'fixture-properties',
            'snapshot' => 'properties-a',
            'row_position' => 2,
            'field_position' => 3,
        ])->and($read->execute($target->id, 5)['value'])->toBeNull()
            ->and($read->execute($target->id, 7))->toBeNull();
    });

    expect(app(TenantContext::class)->run(
        $other->tenant->id,
        fn (): ?array => app(ReadRetainedPropertyField::class)->execute($target->id, 3),
    ))->toBeNull();
    $this->assertDatabaseHas('import_outcomes', ['reason' => 'unknown_shape', 'position' => 1]);
    $this->assertDatabaseHas('import_outcomes', ['target_id' => $target->id, 'position' => 2]);
});

it('accounts for all 22 streams and preserves retained targets across repeats and reordered snapshots', function (): void {
    $identity = IdentityFixture::create();
    $tables = [];
    $dispositions = [];
    foreach ([
        'map-confirmed-fields-retain-unmapped' => ['plenty_property2' => 6, 'plenty_property2_group' => 4],
        'retain-source-pending-field-verification' => [
            'plenty_property2_group_name' => 7, 'plenty_property2_group_option' => 6, 'plenty_property2_name' => 7,
            'plenty_property2_option' => 6, 'plenty_property2_selection' => 5, 'plenty_property2_selection_name' => 7,
        ],
        'retain-mapping-raw-until-semantics-evidenced' => ['plenty_property2_mapping' => 5],
        'archive-v1-project-explicit-parity' => [
            'plenty_property' => 6, 'plenty_property_group' => 4, 'plenty_property_group_name' => 7,
            'plenty_property_group_option' => 6, 'plenty_property_name' => 7, 'plenty_property_option' => 5,
            'plenty_property_option_value' => 5, 'plenty_property_selection' => 5,
        ],
        'preserve-legacy-characteristics-separately' => [
            'plenty_character_group' => 6, 'plenty_character_group_name' => 4, 'plenty_character_item' => 17,
            'plenty_character_item_name' => 4, 'plenty_character_selection' => 5,
        ],
    ] as $disposition => $widths) {
        foreach ($widths as $table => $width) {
            $first = array_pad([1, 'fixture'], $width, null);
            $second = array_pad([1, 'second payload'], $width, null);
            $tables[$table] = [$first, $second, $first];
            $dispositions[$table] = $disposition;
        }
    }

    $counts = array_map(count(...), $tables);
    expect(importProperties($identity, $tables))->toBe($counts);
    $this->assertDatabaseCount('retained_property_rows', 44);
    $this->assertDatabaseCount('import_outcomes', 66);
    $targets = DB::table('retained_property_rows')->orderBy('id')->get()->all();

    expect(importProperties($identity, $tables))->toBe($counts);
    $this->assertDatabaseCount('import_outcomes', 66);
    $reordered = array_map(fn (array $rows): array => [$rows[1], $rows[0], $rows[2]], $tables);
    expect(importProperties($identity, $reordered, 'properties-b'))->toBe($counts);
    expect(importProperties($identity, $reordered, 'properties-b'))->toBe($counts);
    expect(DB::table('retained_property_rows')->orderBy('id')->get()->all())->toEqual($targets);
    expect(DB::table('import_outcomes')->whereNotNull('replayed_key_hash')->count())->toBe(88);
    $this->assertDatabaseCount('import_outcomes', 132);
    $this->assertDatabaseCount('reference_outbox', 0);

    app(TenantContext::class)->run($identity->tenant->id, function () use ($targets, $dispositions): void {
        $progress = app(HistoricalSnapshotProgress::class);
        $read = app(ReadRetainedPropertyField::class);
        foreach ($targets as $target) {
            $field = $read->execute($target->id, 2);
            expect($field['disposition'])->toBe($dispositions[$target->source_table])
                ->and($field['snapshot'])->toBe('properties-a');
        }
        foreach (array_keys($dispositions) as $table) {
            expect($progress->committedProgress('fixture-properties', $table, 'properties-b'))
                ->toBe(['has_checkpoint' => true, 'position' => 3, 'outcomes' => [['reason' => null, 'count' => 3]]]);
        }
    });
});

it('replays the original target when equivalent cells share a reference', function (): void {
    $identity = IdentityFixture::create();
    $table = 'plenty_property';
    $cell = 'fixture';

    expect(importProperties($identity, [$table => [[1, 'fixture', 'fixture', 0, null, null]]]))->toBe([$table => 1]);
    $target = DB::table('retained_property_rows')->sole();
    $accepted = DB::table('import_outcomes')->where('target_id', $target->id)->sole();

    expect(importProperties($identity, [$table => [[1, &$cell, &$cell, 0, null, null]]], 'properties-b'))->toBe([$table => 1]);

    $this->assertDatabaseCount('retained_property_rows', 1);
    $this->assertDatabaseCount('import_outcomes', 2);
    $this->assertDatabaseHas('import_outcomes', [
        'checkpoint_id' => DB::table('import_checkpoints')->where('snapshot_hash', hash('sha256', 'properties-b'))->sole()->id,
        'position' => 1,
        'replayed_key_hash' => $accepted->key_hash,
        'reason' => null,
    ]);
});

it('retains distinct floating-point bit patterns and reads them back verbatim', function (): void {
    $identity = IdentityFixture::create();
    $table = 'plenty_property';
    $patterns = ['properties-a' => '7ff8000000000001', 'properties-b' => '7ff8000000000002'];
    foreach ($patterns as $snapshot => $bits) {
        $value = unpack('E', hex2bin($bits))[1];
        expect(importProperties($identity, [$table => [[1, 'fixture', $value, 0, null, null]]], $snapshot))->toBe([$table => 1]);
    }

    $this->assertDatabaseCount('retained_property_rows', 2);
    $this->assertDatabaseCount('import_outcomes', 2);
    foreach ($patterns as $snapshot => $bits) {
        $target = DB::table('retained_property_rows')->where('snapshot', $snapshot)->sole();
        $this->assertDatabaseHas('import_outcomes', ['target_id' => $target->id, 'position' => 1, 'reason' => null]);

        $field = app(TenantContext::class)->run(
            $identity->tenant->id,
            fn (): ?array => app(ReadRetainedPropertyField::class)->execute($target->id, 3),
        );
        expect(bin2hex(pack('E', $field['value'])))->toBe($bits);
    }
});

it('binds distinct assignments per tenant and quarantines unapproved recognized rows', function (): void {
    $unapproved = IdentityFixture::create();
    $approved = IdentityFixture::create();
    $installation = 'fixture-properties';
    $table = 'plenty_property2_group';
    $tables = [$table => [[7, 4, null, null]]];
    $counts = [$table => 1];

    expect(importProperties($unapproved, $tables, assignments: []))->toBe($counts);
    expect(importProperties($approved, $tables, assignments: [$installation => [$approved->tenant->id, $approved->tenant->id]]))->toBe($counts);
    expect(importProperties($approved, $tables))->toBe($counts);
    expect(importProperties($unapproved, $tables, 'ambiguous', [$installation => [$approved->tenant->id, $unapproved->tenant->id]]))->toBe($counts);
    expect(importProperties($unapproved, $tables, 'mismatched', [$installation => [$approved->tenant->id]]))->toBe($counts);
    $this->assertDatabaseCount('retained_property_rows', 1);
    $this->assertDatabaseHas('retained_property_rows', ['tenant_id' => $approved->tenant->id]);
    $this->assertDatabaseCount('import_outcomes', 4);
    expect(DB::table('import_outcomes')->where('tenant_id', $unapproved->tenant->id)->orderBy('id')->pluck('reason')->all())
        ->toBe(['missing_assignment', 'ambiguous_assignment', 'tenant_mismatch']);

    expect(fn () => app(TenantContext::class)->run($unapproved->tenant->id, fn (): array => app(ImportProperties::class)->execute(
        $installation, 'properties-a', [$installation => [$unapproved->tenant->id]],
        [$table => fn () => throw new RuntimeException('Unexpected reader invocation.')],
    )))->toThrow(InvalidArgumentException::class, 'The tenant assignment changed');
    $this->assertDatabaseCount('import_outcomes', 4);
});

it('rolls back an interrupted retention and records its original position after retry', function (): void {
    $identity = IdentityFixture::create();
    $table = 'plenty_property2';
    $tables = [$table => [[1, 'first', null, 0, null, null], [2, 'second', null, 0, null, null]]];
    $interrupted = true;
    RetainedPropertyRow::created(function (RetainedPropertyRow $row) use (&$interrupted): void {
        if ($interrupted && $row->row_position === 2) {
            throw new RuntimeException('Synthetic interruption after retention.');
        }
    });

    expect(fn () => importProperties($identity, $tables))->toThrow(RuntimeException::class, 'Synthetic interruption');
    $first = DB::table('retained_property_rows')->sole();
    expect((int) DB::table('import_checkpoints')->sole()->position)->toBe(1);
    $this->assertDatabaseCount('import_outcomes', 1);

    $interrupted = false;
    expect(importProperties($identity, $tables))->toBe([$table => 2]);
    $this->assertDatabaseHas('retained_property_rows', ['id' => $first->id, 'row_position' => 1]);
    $this->assertDatabaseHas('retained_property_rows', ['source_table' => $table, 'row_position' => 2]);
    $this->assertDatabaseCount('retained_property_rows', 2);
    $this->assertDatabaseCount('import_outcomes', 2);
});
