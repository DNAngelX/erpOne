<?php

use App\Foundation\Finance\PaymentMethodIdentity;
use App\Foundation\Tenancy\TenantContext;
use App\Modules\FinanceMethods\Application\ImportPaymentMethods;
use App\Modules\FinanceMethods\Application\PaymentMethodCatalog;
use App\Modules\FinanceMethods\Models\PaymentMethodRecord;
use App\Modules\Import\Models\ImportCheckpoint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\Support\IdentityFixture;
use Tests\Support\PaymentMethodsFixture as Payments;

beforeEach(function (): void {
    Payments::configureEncryptionKey();
});

it('accounts for and retains all nine table dispositions with stable provenance on replay', function (): void {
    Http::fake();
    $identity = IdentityFixture::create();
    $tables = Payments::subset();
    $counts = array_map('count', $tables);
    expect(Payments::import($identity, $tables))->toBe($counts);
    $this->assertDatabaseCount('import_checkpoints', 9);
    $this->assertDatabaseCount('import_outcomes', 11);
    $this->assertDatabaseCount('payment_method_records', 11);
    $state = fn (string $table): array => DB::table($table)->orderBy('id')->get()->all();
    $checkpoints = $state('import_checkpoints');
    $ledger = $state('import_outcomes');
    $records = $state('payment_method_records');

    app(TenantContext::class)->run($identity->tenant->id, function () use ($tables, $identity): void {
        foreach ($tables as $table => $inputs) {
            $checkpoint = DB::table('import_checkpoints')->where([
                'tenant_id' => $identity->tenant->id,
                'source_hash' => hash('sha256', serialize(['finance-a', $table])),
                'snapshot_hash' => hash('sha256', 'snapshot-a'),
            ])->sole();
            expect((int) $checkpoint->position)->toBe(count($inputs));
            foreach ($inputs as $index => $input) {
                $position = $index + 1;
                $key = isset($input['source_key']) ? 'historical:PM-07' : 'occurrence:'.hash('sha256', 'snapshot-a').':'.$position;
                $outcome = DB::table('import_outcomes')->where('checkpoint_id', $checkpoint->id)->where('position', $position)->sole();
                expect($outcome->key_hash)->toBe(hash('sha256', $key))->and($outcome->reason)->toBeNull();
                $record = PaymentMethodRecord::query()->findOrFail($outcome->target_id);
                expect($record->source_table)->toBe($table)
                    ->and($record->source_installation)->toBe('finance-a')
                    ->and($record->source_key_hash)->toBe($outcome->key_hash)
                    ->and($record->historical_id)->toBe($input['source_key'] ?? null)
                    ->and($record->disposition)->toBe(match ($table) {
                        'plenty_pay_method' => $position === 1 ? 'mapped' : 'retained_unmapped',
                        'plenty_preset_payment_methods' => 'stage_payment_preset_rules_pending_semantic_mapping',
                        default => 'stage_until_mapped',
                    })
                    ->and(json_decode($record->retained_positions, true, flags: JSON_THROW_ON_ERROR))->toBe($input['positions'] ?? $input)
                    ->and($record->getRawOriginal('retained_positions'))->not->toContain('synthetic-private-marker');
            }
        }
        $catalog = app(PaymentMethodCatalog::class);
        $page = $catalog->page(1, 25);
        expect($page->total())->toBe(1)
            ->and($catalog->resolve('finance-a', 'PM-07'))->toBe($page->items()[0]->id)
            ->and($catalog->resolve('finance-b', 'PM-07'))->toBeNull()
            ->and($catalog->resolve('finance-a', 'pm-07'))->toBeNull()
            ->and($catalog->resolve('finance-a', '42'))->toBeNull();
    });

    expect(Payments::import($identity, $tables))->toBe($counts)
        ->and($state('import_checkpoints'))->toEqual($checkpoints)
        ->and($state('import_outcomes'))->toEqual($ledger)
        ->and($state('payment_method_records'))->toEqual($records);
    $this->assertDatabaseCount('reference_outbox', 0);
    Http::assertNothingSent();
});

it('preserves the verified key and checkpoint for a malformed payment method on replay', function (): void {
    $identity = IdentityFixture::create();
    $tables = ['plenty_pay_method' => [['source_key' => 'PM-07', 'positions' => [1, 'a', 'b', 'c']]]];
    expect(Payments::import($identity, $tables)['plenty_pay_method'])->toBe(1);

    $outcome = DB::table('import_outcomes')->sole();
    $checkpoint = DB::table('import_checkpoints')->where([
        'tenant_id' => $identity->tenant->id,
        'source_hash' => hash('sha256', serialize(['finance-a', 'plenty_pay_method'])),
        'snapshot_hash' => hash('sha256', 'snapshot-a'),
    ])->sole();
    expect($outcome->checkpoint_id)->toBe($checkpoint->id)
        ->and((int) $checkpoint->position)->toBe(1)
        ->and((int) $outcome->position)->toBe(1)
        ->and($outcome->reason)->toBe('unknown_shape')
        ->and($outcome->rejected_key_hash)->toBe(hash('sha256', 'historical:PM-07'))
        ->and($outcome->target_id)->toBeNull();
    $this->assertDatabaseCount('payment_method_records', 0);

    expect(Payments::import($identity, $tables)['plenty_pay_method'])->toBe(1)
        ->and(DB::table('import_outcomes')->sole())->toEqual($outcome)
        ->and(DB::table('import_checkpoints')->where('id', $checkpoint->id)->sole())->toEqual($checkpoint);
    $this->assertDatabaseCount('payment_method_records', 0);
});

it('preserves accepted historical identities when a later snapshot reorders or changes a method', function (): void {
    Http::fake();
    $identity = IdentityFixture::create();
    [$a, $b] = [Payments::method('fixture-A'), Payments::method('fixture-B')];
    Payments::import($identity, ['plenty_pay_method' => [$a, $b]]);
    $ids = DB::table('payment_method_records')->orderBy('historical_id')->pluck('id')->all();
    $changed = $a;
    $changed['positions'][4] = 2;
    $later = ['plenty_pay_method' => [$b, $changed, [9], $a, ['source_key' => ' ', 'positions' => $a['positions']]]];
    for ($i = 0; $i < 2; $i++) {
        expect(Payments::import($identity, $later, 'snapshot-b')['plenty_pay_method'])->toBe(5);
        $this->assertDatabaseCount('import_outcomes', 7);
        $this->assertDatabaseHas('import_outcomes', ['position' => 2, 'reason' => 'changed_row', 'conflicting_key_hash' => hash('sha256', 'historical:fixture-A')]);
        $this->assertDatabaseHas('import_outcomes', ['position' => 3, 'reason' => 'unknown_shape']);
        $this->assertDatabaseHas('import_outcomes', ['position' => 5, 'reason' => 'unknown_shape']);
        expect(DB::table('import_outcomes')->whereNotNull('replayed_key_hash')->count())->toBe(2);
        $resolved = app(TenantContext::class)->run($identity->tenant->id, fn (): array => [
            app(PaymentMethodIdentity::class)->resolve('finance-a', 'fixture-A'),
            app(PaymentMethodIdentity::class)->resolve('finance-a', 'fixture-B'),
        ]);
        expect($resolved)->toBe($ids);
        $this->assertDatabaseCount('payment_method_records', 2);
    }
    Http::assertNothingSent();
    $this->assertDatabaseCount('reference_outbox', 0);
});

it('quarantines every recognized occurrence for missing, ambiguous or foreign assignments and freezes the assignment', function (): void {
    $identity = IdentityFixture::create();
    $other = IdentityFixture::create();
    $tables = Payments::subset();
    foreach ([
        'missing_assignment' => [],
        'ambiguous_assignment' => [$identity->tenant->id, $other->tenant->id],
        'tenant_mismatch' => [$other->tenant->id],
    ] as $reason => $assigned) {
        expect(Payments::import($identity, $tables, $reason, assignments: ['finance-a' => $assigned]))->toBe(array_map('count', $tables));
        expect(Payments::import($identity, $tables, $reason, assignments: ['finance-a' => array_reverse($assigned)]))->toBe(array_map('count', $tables));
        expect(DB::table('import_outcomes')->where('reason', $reason)->whereNull('target_id')->count())->toBe(11);
        $readers = array_fill_keys(array_keys($tables), fn () => throw new LogicException('Conflicting assignment opened a reader.'));
        expect(fn () => app(TenantContext::class)->run($identity->tenant->id, fn () => app(ImportPaymentMethods::class)
            ->execute('finance-a', $reason, ['finance-a' => [$identity->tenant->id]], $readers)))->toThrow(InvalidArgumentException::class, 'The payment snapshot assignment has changed. Reconcile under a new snapshot ID.');
    }
    $this->assertDatabaseCount('payment_method_records', 0);
    $this->assertDatabaseCount('import_outcomes', 33);
});

it('rolls back the interrupted payment write and resumes at its committed offset', function (): void {
    $identity = IdentityFixture::create();
    $rows = [Payments::method('first'), Payments::method('second')];
    $tables = ['plenty_pay_method' => $rows];
    $interrupt = true;
    Event::listen('eloquent.updated: '.ImportCheckpoint::class, function (ImportCheckpoint $checkpoint) use (&$interrupt): void {
        if ($interrupt && $checkpoint->position === 2) {
            throw new RuntimeException('Synthetic payment checkpoint interruption');
        }
    });
    expect(fn () => Payments::import($identity, $tables))->toThrow(RuntimeException::class, 'Synthetic payment checkpoint interruption');
    $this->assertDatabaseCount('payment_method_records', 1);
    $this->assertDatabaseCount('import_outcomes', 1);
    $this->assertDatabaseHas('import_checkpoints', ['position' => 1]);
    $first = DB::table('payment_method_records')->sole();
    $interrupt = false;
    $readers = Payments::readers($tables);
    $readers['plenty_pay_method'] = function (int $offset) use ($rows): array {
        expect($offset)->toBe(1);

        return array_slice($rows, $offset);
    };
    $counts = app(TenantContext::class)->run($identity->tenant->id, fn () => app(ImportPaymentMethods::class)
        ->execute('finance-a', 'snapshot-a', ['finance-a' => [$identity->tenant->id]], $readers));
    expect($counts['plenty_pay_method'])->toBe(2);
    $this->assertDatabaseHas('payment_method_records', ['id' => $first->id, 'historical_id' => 'first']);
    $this->assertDatabaseCount('payment_method_records', 2);
    $this->assertDatabaseCount('import_outcomes', 2);
});
