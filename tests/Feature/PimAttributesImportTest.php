<?php

use App\Foundation\Import\HistoricalSnapshotProgress;
use App\Foundation\Tenancy\TenantContext;
use App\Modules\PimAttributes\Application\ImportAttributes;
use App\Modules\PimAttributes\Models\AttributeDefinition;
use Illuminate\Support\Facades\DB;
use Tests\Support\IdentityFixture;
use Tests\Support\PimAttributesFixture as Attributes;

it('reconciles every scoped table and preserves accepted targets on same and reordered snapshots', function (): void {
    $identity = IdentityFixture::create();
    $tables = [
        'plenty_attribute2' => [Attributes::definition(71), Attributes::definition(72)],
        'plenty_attribute2_lang' => [[71, 'en', 'Fixture name'], [71, 'de', 'Testname']],
        'plenty_attribute2_item_variation' => [[71, 91, 'legacy a', null, '2020-03-01 01:02:03', '1.50'], [72, 92, 'legacy b', null, '2020-03-01 01:02:03', '2.50']],
        'plenty_attribute2_item_value' => [[71, 91, 101, '1.25', 0], [72, 92, 102, '2.25', 0, 'unverified extra']],
    ];
    $counts = array_map(count(...), $tables);
    expect(Attributes::import($identity, $tables))->toBe($counts);
    $accepted = DB::table('import_outcomes')->whereNotNull('target_id')->orderBy('id')->get()->all();
    expect($accepted)->toHaveCount(4);

    $definition = DB::table('attribute_definitions')->where('source_id', '71')->sole();
    $retained = json_decode($definition->retained_positions, true, flags: JSON_THROW_ON_ERROR);
    expect(array_intersect_key($retained, array_flip([3, 20, 21])))->toBe([3 => 120, 20 => 'retained 20', 21 => 0.125]);
    expect($accepted[0]->key_hash)->toBe(hash('sha256', '71'))
        ->and($accepted[0]->target_id)->toBe($definition->id)
        ->and((int) $accepted[0]->position)->toBe(1);

    expect(Attributes::import($identity, $tables))->toBe($counts);
    $this->assertDatabaseCount('import_outcomes', 8);
    expect(Attributes::import($identity, array_map(array_reverse(...), $tables), 'attributes-b'))->toBe($counts);
    expect(Attributes::import($identity, array_map(array_reverse(...), $tables), 'attributes-b'))->toBe($counts);
    expect(DB::table('import_outcomes')->whereNotNull('target_id')->orderBy('id')->get()->all())->toEqual($accepted);
    expect(DB::table('import_outcomes')->whereNotNull('replayed_key_hash')->count())->toBe(4);
    $this->assertDatabaseCount('attribute_definitions', 2);
    $this->assertDatabaseCount('attribute_translations', 2);
    $this->assertDatabaseCount('import_outcomes', 16);
    $this->assertDatabaseCount('reference_outbox', 0);

    app(TenantContext::class)->run($identity->tenant->id, function (): void {
        $progress = app(HistoricalSnapshotProgress::class);
        foreach (['attributes-a', 'attributes-b'] as $snapshot) {
            $variation = $progress->committedProgress(Attributes::INSTALLATION, 'plenty_attribute2_item_variation', $snapshot);
            $itemValue = $progress->committedProgress(Attributes::INSTALLATION, 'plenty_attribute2_item_value', $snapshot);
            expect($variation)->toBe(['has_checkpoint' => true, 'position' => 2, 'outcomes' => [['reason' => 'source_only_unresolved', 'count' => 2]]]);
            expect($itemValue['position'])->toBe(2)
                ->and(array_column($itemValue['outcomes'], 'count', 'reason'))->toMatchArray(['source_only_unresolved' => 1, 'unknown_shape' => 1]);
        }
    });
});

it('quarantines separately mistyped fields, unusable keys, changed definitions and unsafe translation links', function (): void {
    $identity = IdentityFixture::create();
    Attributes::import($identity, [
        'plenty_attribute2' => [Attributes::definition(71), Attributes::definition(72)],
        'plenty_attribute2_lang' => [[71, 'en', 'Original']],
    ]);
    $option = Attributes::definition(73);
    $option[7] = 77;
    $selection = Attributes::definition(74);
    $selection[17] = 77;
    $key = Attributes::definition(75);
    $key[0] = 'invalid';

    $tables = [
        'plenty_attribute2' => [Attributes::definition(71, 7), [72, 'incorrect width'], $option, $selection, $key, Attributes::definition(76)],
        'plenty_attribute2_lang' => [[71, 'en', 'Original'], [71, 'de', 'Conflicting parent'], [72, 'de', 'Rejected parent'], [99, 'en', 'Missing parent'], [76, 'en', 'Accepted']],
    ];
    expect(Attributes::import($identity, $tables, 'attributes-b'))->toBe([
        'plenty_attribute2' => 6,
        'plenty_attribute2_lang' => 5,
        'plenty_attribute2_item_variation' => 0,
        'plenty_attribute2_item_value' => 0,
    ]);

    expect(DB::table('import_outcomes')->whereNotNull('reason')->pluck('reason')->countBy()->sortKeys()->all())->toBe([
        'changed_row' => 1,
        'invalid_fields' => 2,
        'missing_key' => 1,
        'unknown_shape' => 1,
        'unresolved_attribute' => 3,
    ]);
    $this->assertDatabaseHas('import_outcomes', ['reason' => 'invalid_fields', 'position' => 3, 'rejected_key_hash' => hash('sha256', '73')]);
    $this->assertDatabaseHas('import_outcomes', ['reason' => 'invalid_fields', 'position' => 4, 'rejected_key_hash' => hash('sha256', '74')]);
    $this->assertDatabaseHas('import_outcomes', ['reason' => 'changed_row', 'position' => 1, 'conflicting_key_hash' => hash('sha256', '71')]);
    $this->assertDatabaseHas('attribute_definitions', ['source_id' => '71', 'position' => 3]);
    $this->assertDatabaseHas('attribute_definitions', ['source_id' => '76', 'amazon_attribute' => '  option a  ', 'type_of_selection_in_online_store' => ' custom selection ']);
    $this->assertDatabaseCount('attribute_translations', 2);
});

it('quarantines absent, ambiguous and mismatched assignments and binds the approved set before reading', function (): void {
    $identity = IdentityFixture::create();
    $other = IdentityFixture::create();
    $source = Attributes::INSTALLATION;
    $tables = [
        'plenty_attribute2' => [Attributes::definition(71)],
        'plenty_attribute2_lang' => [[71, 'en', 'Fixture name']],
        'plenty_attribute2_item_variation' => [[71, 91, 'legacy', null, '2020-03-01 01:02:03', 1]],
        'plenty_attribute2_item_value' => [[71, 91, 101, 1, 0]],
    ];

    expect(Attributes::import($identity, $tables, 'missing', []))->toBe(array_map(count(...), $tables));
    Attributes::import($identity, $tables, 'ambiguous', [$source => [$identity->tenant->id, $other->tenant->id]]);
    Attributes::import($identity, $tables, 'mismatched', [$source => [$other->tenant->id]]);
    expect(DB::table('import_outcomes')->pluck('reason')->countBy()->sortKeys()->all())->toBe([
        'ambiguous_assignment' => 4,
        'missing_assignment' => 4,
        'tenant_mismatch' => 4,
    ]);
    $this->assertDatabaseCount('attribute_definitions', 0);
    $this->assertDatabaseCount('attribute_translations', 0);

    $readers = Attributes::readers($tables);
    $readers['plenty_attribute2'] = fn () => throw new RuntimeException('Unexpected reader invocation.');
    expect(fn () => app(TenantContext::class)->run(
        $identity->tenant->id,
        fn (): array => app(ImportAttributes::class)->execute($source, 'missing', [$source => [$identity->tenant->id]], $readers),
    ))->toThrow(InvalidArgumentException::class, 'The tenant assignment changed');
    $this->assertDatabaseCount('import_outcomes', 12);

    Attributes::import($identity, $tables, 'approved', [$source => [$identity->tenant->id, $identity->tenant->id]]);
    expect(Attributes::import($identity, $tables, 'approved'))->toBe(array_map(count(...), $tables));
    $this->assertDatabaseCount('attribute_definitions', 1);
    $this->assertDatabaseCount('attribute_translations', 1);
});

it('binds assignments and commits outcomes independently for tenants importing the same snapshot', function (): void {
    $unassigned = IdentityFixture::create();
    $approved = IdentityFixture::create();
    $snapshot = 'attributes-a';
    $table = 'plenty_attribute2';
    $tables = [$table => [Attributes::definition(71)]];
    $counts = [$table => 1, 'plenty_attribute2_item_variation' => 0, 'plenty_attribute2_item_value' => 0];

    expect(Attributes::import($unassigned, $tables, $snapshot, []))->toBe($counts);
    expect(Attributes::import($approved, $tables, $snapshot))->toBe($counts);
    expect(Attributes::import($unassigned, $tables, $snapshot, []))->toBe($counts);
    expect(Attributes::import($approved, $tables, $snapshot))->toBe($counts);

    $definition = DB::table('attribute_definitions')->sole();
    expect($definition->tenant_id)->toBe($approved->tenant->id)
        ->and($definition->source_id)->toBe('71');

    foreach ([[$unassigned, 'missing_assignment', null], [$approved, null, $definition->id]] as [$identity, $reason, $target]) {
        $progress = app(TenantContext::class)->run(
            $identity->tenant->id,
            fn (): array => app(HistoricalSnapshotProgress::class)->committedProgress(Attributes::INSTALLATION, $table, $snapshot),
        );
        expect($progress)->toBe(['has_checkpoint' => true, 'position' => 1, 'outcomes' => [['reason' => $reason, 'count' => 1]]]);
        $this->assertDatabaseHas('import_outcomes', [
            'tenant_id' => $identity->tenant->id,
            'position' => 1,
            'reason' => $reason,
            'target_id' => $target,
        ]);
    }
    $this->assertDatabaseCount('import_outcomes', 2);
});

it('rolls back a failed target write with its occurrence and resumes before dependent translations', function (): void {
    $identity = IdentityFixture::create();
    $tables = [
        'plenty_attribute2' => [Attributes::definition(71), Attributes::definition(72)],
        'plenty_attribute2_lang' => [[72, 'en', 'Second']],
    ];
    $interrupted = true;
    AttributeDefinition::created(function (AttributeDefinition $attribute) use (&$interrupted): void {
        if ($interrupted && $attribute->source_id === '72') {
            throw new RuntimeException('Synthetic failure before the second checkpoint.');
        }
    });

    expect(fn () => Attributes::import($identity, $tables))->toThrow(RuntimeException::class, 'Synthetic failure');
    $first = DB::table('attribute_definitions')->sole();
    expect($first->source_id)->toBe('71');
    expect((int) DB::table('import_checkpoints')->sole()->position)->toBe(1);
    $this->assertDatabaseCount('import_outcomes', 1);
    $this->assertDatabaseCount('attribute_translations', 0);

    $interrupted = false;
    Attributes::import($identity, $tables);
    $this->assertDatabaseHas('attribute_definitions', ['id' => $first->id, 'source_id' => '71']);
    $this->assertDatabaseCount('import_outcomes', 3);
    $this->assertDatabaseCount('attribute_translations', 1);

    Attributes::import($identity, ['plenty_attribute2_lang' => [[72, 'de', 'Wrong installation']]], installation: 'unrelated-installation');
    $this->assertDatabaseHas('import_outcomes', ['reason' => 'unresolved_attribute', 'position' => 1]);
    $this->assertDatabaseCount('attribute_translations', 1);
});
