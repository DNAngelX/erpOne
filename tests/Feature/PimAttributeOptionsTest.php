<?php

use App\Foundation\Import\HistoricalSnapshotProgress;
use App\Foundation\Import\IncompleteRejectedKeyProvenance;
use App\Foundation\Tenancy\TenantContext;
use App\Modules\PimAttributes\Application\CreateAttributeValue;
use App\Modules\PimAttributes\Application\ImportAttributes;
use App\Modules\PimAttributes\Application\RegisterVariantCombination;
use App\Modules\PimAttributes\Domain\DuplicateVariantCombination;
use App\Modules\PimAttributes\Models\AttributeDefinition;
use App\Modules\PimAttributes\Models\AttributeVariantCombination;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Tests\Support\IdentityFixture;
use Tests\Support\PimAttributesFixture as Attributes;

it('persists distinct same-label values and rejects a reordered combination in the same family', function (): void {
    $identity = IdentityFixture::create();
    Attributes::import($identity, ['plenty_attribute2' => [Attributes::definition(71), Attributes::definition(72)]]);

    app(TenantContext::class)->run($identity->tenant->id, function (): void {
        $color = AttributeDefinition::query()->where('source_id', '71')->sole();
        $size = AttributeDefinition::query()->where('source_id', '72')->sole();
        $values = app(CreateAttributeValue::class);
        $first = $values->execute($color->id, 20, [
            ['language' => 'de', 'name' => 'Blau'],
            ['language' => 'DE', 'name' => 'Exact language'],
        ]);
        $second = $values->execute($color->id, 10, [['language' => 'de', 'name' => 'Blau']]);
        $large = $values->execute($size->id, 0, [['language' => 'de', 'name' => 'Groß']]);

        $ordered = $color->values()->with('names')->get();
        expect($ordered->modelKeys())->toBe([$second->id, $first->id])
            ->and($ordered[0]->names->firstWhere('language', 'de')->name)->toBe('Blau')
            ->and($ordered[1]->names->firstWhere('language', 'de')->name)->toBe('Blau')
            ->and($ordered[1]->names->firstWhere('language', 'DE')->name)->toBe('Exact language');

        $register = app(RegisterVariantCombination::class);
        $original = $register->execute('shirt', [$first->id, $large->id]);
        expect(fn () => $register->execute('shirt', [$large->id, $first->id]))
            ->toThrow(DuplicateVariantCombination::class);
        expect(AttributeVariantCombination::query()->sole()->id)->toBe($original);

        expect(fn () => $register->execute('shirt', [$first->id, $second->id]))
            ->toThrow(InvalidArgumentException::class, 'only one value per attribute');
        expect(fn () => $register->execute('shirt', []))
            ->toThrow(InvalidArgumentException::class, 'at least one');
        expect(fn () => $values->execute($color->id, 0, [
            ['language' => 'de', 'name' => 'A'],
            ['language' => 'de', 'name' => 'B'],
        ]))->toThrow(InvalidArgumentException::class, 'one name per exact language');

        expect($register->execute('shirt', [$large->id, $second->id]))->not->toBe($original)
            ->and($register->execute('Shirt', [$large->id, $first->id]))->not->toBe($original);
        expect($color->values()->count())->toBe(2)
            ->and(AttributeVariantCombination::query()->count())->toBe(3);
    });
});

it('rejects foreign tenant definitions and values and allows independent combinations', function (): void {
    $firstTenant = IdentityFixture::create();
    $secondTenant = IdentityFixture::create();
    foreach ([$firstTenant, $secondTenant] as $identity) {
        Attributes::import($identity, ['plenty_attribute2' => [Attributes::definition(71)]]);
    }

    $context = app(TenantContext::class);
    [$definitionId, $valueId, $combinationId] = $context->run($firstTenant->tenant->id, function (): array {
        $definition = AttributeDefinition::query()->sole();
        $value = app(CreateAttributeValue::class)->execute($definition->id, 0, []);

        return [$definition->id, $value->id, app(RegisterVariantCombination::class)->execute('shirt', [$value->id])];
    });

    $context->run($secondTenant->tenant->id, function () use ($definitionId, $valueId, $combinationId): void {
        $values = app(CreateAttributeValue::class);
        $register = app(RegisterVariantCombination::class);
        expect(fn () => $values->execute($definitionId, 0, []))->toThrow(ModelNotFoundException::class);
        expect(fn () => $register->execute('shirt', [$valueId]))->toThrow(InvalidArgumentException::class, 'unavailable');
        expect(AttributeVariantCombination::query()->count())->toBe(0);
        $value = $values->execute(AttributeDefinition::query()->sole()->id, 0, []);

        expect($register->execute('shirt', [$value->id]))->not->toBe($combinationId);
    });
});

it('reconciles all option streams with approved assignment, stable replay and translation conflicts', function (): void {
    $approved = IdentityFixture::create();
    $unapproved = IdentityFixture::create();
    $ambiguous = IdentityFixture::create();
    $source = Attributes::INSTALLATION;
    $snapshot = 'options-a';
    $definitionTable = 'plenty_attribute2';
    $translationTable = 'plenty_attribute2_lang';
    $valueTable = 'plenty_attribute2_value';
    $tables = [
        $translationTable => [[71, 'de', 'Synthetic definition']],
        $valueTable => [array_fill(0, 19, 'opaque'), ['unrecognized width']],
        'plenty_attribute2_value_lang' => [['opaque', 11, 'opaque']],
        'plenty_attribute2_value_market_name' => [array_fill(0, 6, 'opaque')],
        'plenty_attribute2_value_set' => [array_fill(0, 6, 'opaque')],
        'plenty_attribute2_value_set_id' => [array_fill(0, 4, 'opaque')],
    ];
    $retained = [
        $valueTable => 'pending_option_value_mapping',
        'plenty_attribute2_value_lang' => 'pending_option_label_mapping',
        'plenty_attribute2_value_market_name' => 'pending_option_market_mapping',
        'plenty_attribute2_value_set' => 'pending_option_membership',
        'plenty_attribute2_value_set_id' => 'retained_option_set_identity',
    ];
    $assignments = [$source => [$approved->tenant->id]];
    Attributes::import($approved, [$definitionTable => [Attributes::definition(71)]], $snapshot);

    $intake = function (IdentityFixture $identity, string $snapshot, array $rows, array $assignments) use ($source): array {
        $readers = array_map(fn (array $table): callable => fn (int $offset): array => array_slice($table, $offset), $rows);

        return app(TenantContext::class)->run(
            $identity->tenant->id,
            fn (): array => app(ImportAttributes::class)->executeOptions($source, $snapshot, $assignments, $readers),
        );
    };
    $counts = array_map(count(...), $tables);
    expect($intake($unapproved, $snapshot, $tables, []))->toBe($counts)
        ->and($intake($ambiguous, $snapshot, $tables, [$source => [$ambiguous->tenant->id, $approved->tenant->id]]))->toBe($counts)
        ->and($intake($approved, $snapshot, $tables, $assignments))->toBe($counts)
        ->and($intake($approved, $snapshot, $tables, $assignments))->toBe($counts)
        ->and($intake($unapproved, $snapshot, $tables, []))->toBe($counts);
    expect(fn () => $intake($unapproved, $snapshot, $tables, [$source => [$unapproved->tenant->id]]))
        ->toThrow(InvalidArgumentException::class, 'assignment changed');

    foreach ([[$approved, null], [$unapproved, 'missing_assignment'], [$ambiguous, 'ambiguous_assignment']] as [$identity, $rejection]) {
        app(TenantContext::class)->run($identity->tenant->id, function () use ($rejection, $source, $snapshot, $counts, $retained, $valueTable): void {
            $progress = app(HistoricalSnapshotProgress::class);
            foreach ($counts as $table => $count) {
                $tracked = $progress->committedProgress($source, $table, $snapshot);
                expect($tracked['has_checkpoint'])->toBeTrue()
                    ->and($tracked['position'])->toBe($count)
                    ->and(array_sum(array_column($tracked['outcomes'], 'count')))->toBe($count);

                $reason = $rejection ?? $retained[$table] ?? null;
                expect($tracked['outcomes'])->toContain(['reason' => $reason, 'count' => 1]);
                if ($table === $valueTable) {
                    expect($tracked['outcomes'])->toContain(['reason' => 'unknown_shape', 'count' => 1]);
                }
            }
        });
    }

    $translationId = app(TenantContext::class)->run($approved->tenant->id, fn (): string => AttributeDefinition::query()->sole()->names()->sole()->id);
    Attributes::import($approved, [], 'options-b');
    expect($intake($approved, 'options-b', [$translationTable => [[71, 'de', 'Changed synthetic name']]], $assignments))
        ->toBe([$translationTable => 1]);

    app(TenantContext::class)->run($approved->tenant->id, function () use ($source, $translationTable, $translationId): void {
        $translation = AttributeDefinition::query()->sole()->names()->sole();
        expect($translation->id)->toBe($translationId)->and($translation->name)->toBe('Synthetic definition');
        expect(app(HistoricalSnapshotProgress::class)->committedProgress($source, $translationTable, 'options-b')['outcomes'])
            ->toBe([['reason' => 'changed_row', 'count' => 1]]);
    });

    $this->assertDatabaseCount('import_outcomes', 23);
    $this->assertDatabaseCount('attribute_values', 0);
    $this->assertDatabaseCount('attribute_translations', 1);
    $this->assertDatabaseCount('reference_outbox', 0);
});

it('waits for the definition stream before reconciling an option translation', function (): void {
    $identity = IdentityFixture::create();
    $source = Attributes::INSTALLATION;
    $definitionTable = 'plenty_attribute2';
    $translationTable = 'plenty_attribute2_lang';
    $snapshot = 'options-b';
    Attributes::import($identity, [$definitionTable => [Attributes::definition(71, 3)]], 'options-a');

    app(TenantContext::class)->run($identity->tenant->id, function () use ($identity, $source, $definitionTable, $translationTable, $snapshot): void {
        $original = AttributeDefinition::query()->sole();
        $import = app(ImportAttributes::class);
        $progress = app(HistoricalSnapshotProgress::class);
        $assignments = [$source => [$identity->tenant->id]];
        $intake = fn (): array => $import->executeOptions(
            $source,
            $snapshot,
            $assignments,
            [$translationTable => fn (int $offset): array => array_slice([[71, 'de', 'Blue']], $offset)],
        );

        expect($intake)->toThrow(IncompleteRejectedKeyProvenance::class, $definitionTable);
        expect($progress->committedProgress($source, $translationTable, $snapshot))
            ->toBe(['has_checkpoint' => false, 'position' => 0, 'outcomes' => []]);
        expect($original->names()->count())->toBe(0);

        $import->execute($source, $snapshot, $assignments, Attributes::readers([$definitionTable => [Attributes::definition(71, 4)]]));
        expect($intake())->toBe([$translationTable => 1])
            ->and($intake())->toBe([$translationTable => 1])
            ->and($progress->committedProgress($source, $definitionTable, $snapshot))
            ->toBe(['has_checkpoint' => true, 'position' => 1, 'outcomes' => [['reason' => 'changed_row', 'count' => 1]]])
            ->and($progress->committedProgress($source, $translationTable, $snapshot))
            ->toBe(['has_checkpoint' => true, 'position' => 1, 'outcomes' => [['reason' => 'unresolved_attribute', 'count' => 1]]]);

        $definition = AttributeDefinition::query()->sole();
        expect($definition->id)->toBe($original->id)
            ->and($definition->position)->toBe(3)
            ->and($definition->names()->count())->toBe(0);
    });
});

it('seals an explicitly absent definition stream before accepting a translation', function (): void {
    $identity = IdentityFixture::create();
    $source = Attributes::INSTALLATION;
    $definitionTable = 'plenty_attribute2';
    $translationTable = 'plenty_attribute2_lang';
    $snapshot = 'options-without-definitions';
    Attributes::import($identity, [$definitionTable => [Attributes::definition(71, 3)]], 'options-a');

    app(TenantContext::class)->run($identity->tenant->id, function () use ($identity, $source, $definitionTable, $translationTable, $snapshot): void {
        $import = app(ImportAttributes::class);
        $progress = app(HistoricalSnapshotProgress::class);
        $assignments = [$source => [$identity->tenant->id]];
        $readers = [$translationTable => fn (int $offset): array => array_slice([[71, 'de', 'Blue']], $offset)];

        expect($import->executeOptions($source, $snapshot, $assignments, $readers, definitionStreamAbsent: true))
            ->toBe([$translationTable => 1])
            ->and($import->executeOptions($source, $snapshot, $assignments, $readers))
            ->toBe([$translationTable => 1]);
        $empty = ['has_checkpoint' => true, 'position' => 0, 'outcomes' => []];
        expect($progress->committedProgress($source, $definitionTable, $snapshot))->toBe($empty);

        expect(fn () => $import->execute($source, $snapshot, $assignments, Attributes::readers([$definitionTable => [Attributes::definition(71, 4)]])))
            ->toThrow(UnexpectedValueException::class, 'immutable parent stream has already completed');
        expect($progress->committedProgress($source, $definitionTable, $snapshot))->toBe($empty)
            ->and($progress->committedProgress($source, $translationTable, $snapshot))
            ->toBe(['has_checkpoint' => true, 'position' => 1, 'outcomes' => [['reason' => null, 'count' => 1]]]);

        $definition = AttributeDefinition::query()->sole();
        expect($definition->position)->toBe(3)
            ->and($definition->names()->sole()->name)->toBe('Blue');
    });
});
