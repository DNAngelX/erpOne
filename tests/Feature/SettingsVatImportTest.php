<?php

use App\Modules\Import\Application\SequentialRows;
use Illuminate\Support\Facades\DB;
use Tests\Support\IdentityFixture;
use Tests\Support\TenantSettingsFixture;
use Tests\Support\VatSettingsFixture as Vat;

it('maps both VAT tables once and retains exact local source values across equivalent replays', function (): void {
    $identity = IdentityFixture::create();
    $parents = Vat::parents($identity);
    $ledger = DB::table('import_outcomes');
    $baseline = $ledger->count();
    $vat = Vat::configuration();
    $posting = Vat::posting();
    $provider = Vat::evidence();
    $counts = [Vat::VAT => 2, Vat::POSTING => 2];

    $previous = ini_get('serialize_precision');
    try {
        ini_set('serialize_precision', '3');
        expect(Vat::import($identity, [$vat, $vat], [$posting, $posting], [$provider]))->toBe($counts);
        expect(ini_get('serialize_precision'))->toBe('3');
        ini_set('serialize_precision', '-1');

        $config = DB::table('vat_configurations')->sole();
        $account = DB::table('posting_accounts')->sole();
        $retained = json_decode($config->retained_positions, true, flags: JSON_THROW_ON_ERROR);
        expect((int) $config->source_id)->toBe(701)
            ->and((int) $config->country_source_id)->toBe(301)
            ->and((int) $config->country_id)->toBe((int) $parents['countries'][0])
            ->and($config->location_id)->toBe($parents['locations'][71])
            ->and((int) $config->location_source_id)->toBe(71)
            ->and($config->margin_scheme)->toBe('fixture-margin')
            ->and($config->started_at)->toBe('2024-01-01')
            ->and($config->invalid_from)->toBe('2024-07-01')
            ->and($retained)->toHaveCount(26)
            ->and($retained[4])->toBe('1999-01-01')
            ->and($retained[6])->toBe(1.2345678901234567)
            ->and($account->account)->toBe('004200')
            ->and(json_decode($account->retained_positions, true, flags: JSON_THROW_ON_ERROR))->toBe([8 => null, 9 => 'retained 9', 10 => 'retained 10']);

        expect(Vat::import($identity, [$vat, $vat], [$posting, $posting], [$provider]))->toBe($counts)
            ->and($ledger->count())->toBe($baseline + 4)
            ->and($ledger->whereNotNull('replayed_key_hash')->count())->toBe(2);

        $provider['vatRates'] = array_reverse($provider['vatRates']);
        expect(Vat::import($identity, [$vat], [$posting], [$provider], 'equivalent-snapshot'))->toBe([Vat::VAT => 1, Vat::POSTING => 1])
            ->and(DB::table('vat_configurations')->sole())->toEqual($config)
            ->and(DB::table('posting_accounts')->sole())->toEqual($account);
    } finally {
        ini_set('serialize_precision', $previous);
    }
    $this->assertDatabaseCount('reference_outbox', 0);
    $this->assertDatabaseCount('audit_log', 0);
});

it('accounts for unresolved references and unverified evidence without making it effective', function (): void {
    $identity = IdentityFixture::create();
    Vat::parents($identity);

    $invalidRates = Vat::evidence(704);
    $invalidRates['vatRates'][] = $invalidRates['vatRates'][0];
    $invalidDate = Vat::evidence(705, start: '2024-02-30');
    $rows = [
        Vat::configuration(),
        Vat::configuration(702),
        Vat::configuration(703),
        Vat::configuration(704),
        Vat::configuration(705),
        Vat::configuration(706, country: 901),
        Vat::configuration(707, location: 91),
        [708, 301, 71],
    ];
    $provider = [Vat::evidence(702), Vat::evidence(702), Vat::evidence(703, country: 302), $invalidRates, $invalidDate, Vat::evidence(999)];
    $badAccount = Vat::posting(804);
    $badAccount[6] = 4200;
    $posting = [Vat::posting(), Vat::posting(802, 91), [803, 71], $badAccount];
    expect(Vat::import($identity, $rows, $posting, $provider))->toBe([Vat::VAT => 8, Vat::POSTING => 4]);

    $config = DB::table('vat_configurations')->orderBy('source_id')->get();
    expect($config->pluck('evidence_status')->all())->toBe(['missing', 'ambiguous', 'unmatched', 'invalid', 'invalid'])
        ->and($config->pluck('rates')->all())->toBe(array_fill(0, 5, null))
        ->and($config->pluck('started_at')->all())->toBe(array_fill(0, 5, null));
    $this->assertDatabaseCount('posting_accounts', 1);
    expect(DB::table('import_outcomes')->whereNotNull('reason')->pluck('reason')->all())
        ->toEqualCanonicalizing(['unresolved_country', 'unresolved_location', 'unknown_shape', 'unresolved_location', 'unknown_shape', 'invalid_fields']);
});

it('quarantines new rows when a malformed country or location disputes an existing parent', function (): void {
    $identity = IdentityFixture::create();
    Vat::parents($identity);

    Vat::countries($identity, [[301]], 'invalid-country');
    Vat::import($identity, [Vat::configuration(702)], [], [Vat::evidence(702)], 'invalid-country');

    $locations = TenantSettingsFixture::rows();
    $locations['plenty_accounting_location'] = [[71]];
    TenantSettingsFixture::import($identity, $locations, 'invalid-location', Vat::INSTALLATION);
    Vat::import($identity, [Vat::configuration(703)], [Vat::posting(802)], [Vat::evidence(703)], 'invalid-location');

    $this->assertDatabaseCount('vat_configurations', 0);
    $this->assertDatabaseCount('posting_accounts', 0);
    $this->assertDatabaseCount('geo_import_records', 2);
    $this->assertDatabaseCount('accounting_locations', 2);
    $ledger = DB::table('import_outcomes')->whereNotNull('reason');
    expect((clone $ledger)->where('reason', 'unknown_shape')->whereNotNull('rejected_key_hash')->count())->toBe(2)
        ->and($ledger->pluck('reason')->all())->toEqualCanonicalizing([
            'unknown_shape', 'unresolved_country', 'unknown_shape', 'unresolved_location', 'unresolved_location',
        ]);
});

it('accounts for a streamed quarantine and disputes the accepted account at the end of the stream', function (): void {
    $identity = IdentityFixture::create(['settings.vat.read']);
    $parents = Vat::parents($identity);
    Vat::import($identity, [], [Vat::posting()], []);
    $snapshot = 'streamed-posting-quarantine';
    $input = static function (int $offset): iterable {
        for ($position = $offset + 1; $position <= 1024; $position++) {
            yield [1000 + $position];
        }
        if ($offset <= 1024) {
            yield [801];
        }
    };

    $interrupted = static function (int $offset) use ($input): iterable {
        yield from $input($offset);
        throw new RuntimeException('Posting stream ended before commit.');
    };
    expect(fn () => Vat::importReaders($identity, [Vat::VAT => new SequentialRows([]), Vat::POSTING => $interrupted], [], $snapshot))
        ->toThrow(RuntimeException::class, 'Posting stream ended before commit.');
    $this->assertDatabaseMissing('import_checkpoints', ['snapshot_hash' => hash('sha256', $snapshot)]);
    $this->assertDatabaseHas('posting_accounts', ['source_id' => 801, 'disputed' => false]);

    expect(Vat::importReaders($identity, [Vat::VAT => new SequentialRows([]), Vat::POSTING => $input], [], $snapshot))
        ->toBe([Vat::VAT => 0, Vat::POSTING => 1025]);
    $this->assertDatabaseHas('import_checkpoints', [
        'snapshot_hash' => hash('sha256', $snapshot), 'source_table_hash' => hash('sha256', Vat::POSTING), 'position' => 1025,
    ]);
    expect(DB::table('import_outcomes')->where('reason', 'unknown_shape')->whereNotNull('rejected_key_hash')->count())->toBe(1025);
    $this->assertDatabaseCount('posting_accounts', 1);
    $this->assertDatabaseHas('posting_accounts', ['source_id' => 801, 'disputed' => true]);
    $path = '/api/v1/tenants/'.$identity->tenant->id.'/settings/posting-accounts?location_id='.$parents['locations'][71];
    $this->getJson($path, $identity->headers())->assertOk()->assertJsonCount(0, 'data');
});

it('requires authorized assignments and refuses cross-tenant and cross-installation links', function (): void {
    $owner = IdentityFixture::create();
    $other = IdentityFixture::create();
    $installation = Vat::INSTALLATION;
    Vat::parents($owner);
    Vat::parents($other, 'fixture-other-installation');
    $rows = [Vat::configuration()];
    $accounts = [Vat::posting()];
    $provider = [Vat::evidence()];

    Vat::import($owner, $rows, $accounts, $provider);
    Vat::import($other, $rows, $accounts, $provider, assignments: [$installation => [$other->tenant->id]]);
    Vat::import($owner, $rows, $accounts, $provider, installation: 'fixture-other-installation');
    Vat::import($owner, $rows, $accounts, $provider, 'missing-assignment', assignments: []);
    Vat::import($owner, $rows, $accounts, $provider, 'ambiguous-assignment', assignments: [$installation => [$owner->tenant->id, $other->tenant->id]]);
    Vat::import($other, $rows, $accounts, $provider, 'wrong-assignment', assignments: [$installation => [$owner->tenant->id]]);

    expect(DB::table('import_outcomes')->whereNotNull('reason')->pluck('reason')->all())->toEqualCanonicalizing([
        'unresolved_location', 'unresolved_location', 'unresolved_location', 'unresolved_location',
        'missing_assignment', 'missing_assignment', 'ambiguous_assignment', 'ambiguous_assignment', 'tenant_mismatch', 'tenant_mismatch',
    ]);
    $this->assertDatabaseHas('vat_configurations', ['tenant_id' => $owner->tenant->id, 'disputed' => false]);
    $this->assertDatabaseHas('posting_accounts', ['tenant_id' => $owner->tenant->id, 'disputed' => false]);

    Vat::import($other, $rows, $accounts, $provider, installation: 'fixture-other-installation');
    $this->assertDatabaseCount('vat_configurations', 2);
    $this->assertDatabaseCount('posting_accounts', 2);
    expect(DB::table('vat_configurations')->pluck('country_id')->unique())->toHaveCount(2)
        ->and(DB::table('vat_configurations')->pluck('location_id')->unique())->toHaveCount(2);
});

it('rejects changed assignments before replaying either committed VAT stream', function (): void {
    $owner = IdentityFixture::create();
    $other = IdentityFixture::create();
    Vat::parents($owner);
    $installation = Vat::INSTALLATION;
    $snapshot = 'bound-vat-snapshot';
    $vat = [Vat::configuration()];
    $posting = [Vat::posting()];
    $provider = [Vat::evidence()];
    $counts = [Vat::VAT => 1, Vat::POSTING => 1];
    $approved = [$installation => [$owner->tenant->id]];
    $state = fn (): array => array_map(
        fn (string $table): array => DB::table($table)->orderBy('id')->get()->all(),
        ['vat_configurations', 'posting_accounts', 'import_outcomes', 'import_checkpoints', 'vat_snapshot_assignments'],
    );

    expect(Vat::import($owner, $vat, $posting, $provider, $snapshot, assignments: $approved))->toBe($counts);
    $committed = $state();
    $unexpectedRead = static fn (): never => throw new RuntimeException('A changed assignment must be rejected before either reader opens.');

    foreach ([[], [$installation => [$owner->tenant->id, $other->tenant->id]], [$installation => [$other->tenant->id]]] as $changed) {
        expect(fn () => Vat::importReaders($owner, [
            Vat::VAT => $unexpectedRead,
            Vat::POSTING => $unexpectedRead,
        ], $provider, $snapshot, assignments: $changed))
            ->toThrow(InvalidArgumentException::class, 'The tenant assignment changed for this VAT snapshot')
            ->and($state())->toEqual($committed);
    }

    expect(Vat::import($owner, $vat, $posting, $provider, $snapshot, assignments: $approved))->toBe($counts)
        ->and($state())->toEqual($committed);
    expect(Vat::import($owner, $vat, $posting, $provider, $snapshot, assignments: [
        $installation => [$owner->tenant->id, $owner->tenant->id],
    ]))->toBe($counts)->and($state())->toEqual($committed);
});

it('verifies a legacy posting stream before binding an assignment to either VAT stream', function (): void {
    $owner = IdentityFixture::create();
    Vat::parents($owner);
    $snapshot = 'legacy-posting-snapshot';
    $posting = [Vat::posting()];
    $counts = [Vat::VAT => 0, Vat::POSTING => 1];
    expect(Vat::import($owner, [], $posting, [], $snapshot))->toBe($counts);
    $account = DB::table('posting_accounts')->sole();
    $checkpoints = DB::table('import_checkpoints')->orderBy('id')->get()->all();
    $outcomes = DB::table('import_outcomes')->orderBy('id')->get()->all();
    DB::table('vat_snapshot_assignments')->where('snapshot_hash', hash('sha256', $snapshot))->delete();

    expect(fn () => Vat::import($owner, [], $posting, [], $snapshot, assignments: []))
        ->toThrow(InvalidArgumentException::class, 'The tenant assignment cannot be verified against committed VAT progress');
    $this->assertDatabaseCount('vat_snapshot_assignments', 0);

    expect(Vat::import($owner, [], $posting, [], $snapshot))->toBe($counts)
        ->and(DB::table('posting_accounts')->sole())->toEqual($account)
        ->and(DB::table('import_checkpoints')->orderBy('id')->get()->all())->toEqual($checkpoints)
        ->and(DB::table('import_outcomes')->orderBy('id')->get()->all())->toEqual($outcomes);
    $this->assertDatabaseCount('vat_snapshot_assignments', 1);
});

it('requires reconciliation when legacy VAT outcomes do not identify the original assignment', function (): void {
    $owner = IdentityFixture::create();
    $other = IdentityFixture::create();
    $ambiguous = [Vat::INSTALLATION => [$owner->tenant->id, $other->tenant->id]];
    $cases = [
        'legacy-shape-only' => [[[801]], null],
        'legacy-ambiguous' => [[Vat::posting()], $ambiguous],
    ];
    foreach ($cases as $snapshot => [$posting, $assignments]) {
        expect(Vat::import($owner, [], $posting, [], $snapshot, assignments: $assignments))
            ->toBe([Vat::VAT => 0, Vat::POSTING => 1]);
        DB::table('vat_snapshot_assignments')->where('snapshot_hash', hash('sha256', $snapshot))->delete();

        expect(fn () => Vat::import($owner, [], $posting, [], $snapshot, assignments: $assignments))
            ->toThrow(InvalidArgumentException::class, 'The tenant assignment cannot be verified against committed VAT progress');
        $this->assertDatabaseCount('vat_snapshot_assignments', 0);
    }

    $this->assertDatabaseCount('posting_accounts', 0);
    $this->assertDatabaseCount('import_outcomes', 2);
    $this->assertDatabaseCount('import_checkpoints', 4);
});

it('requires reconciliation for a legacy empty VAT snapshot while allowing a fresh empty intake', function (): void {
    $owner = IdentityFixture::create();
    $snapshot = 'legacy-empty';
    $approved = [Vat::INSTALLATION => [$owner->tenant->id]];
    $counts = [Vat::VAT => 0, Vat::POSTING => 0];
    expect(Vat::import($owner, [], [], [], $snapshot, assignments: $approved))->toBe($counts);
    $checkpoints = DB::table('import_checkpoints')->orderBy('id')->get()->all();
    expect(array_column($checkpoints, 'position'))->toEqual([0, 0]);
    $this->assertDatabaseCount('import_outcomes', 0);
    DB::table('vat_snapshot_assignments')->where('snapshot_hash', hash('sha256', $snapshot))->delete();

    $unexpectedRead = static fn (): never => throw new RuntimeException('An unverified legacy assignment must be rejected before either reader opens.');
    foreach ([[], $approved] as $assignments) {
        expect(fn () => Vat::importReaders($owner, [
            Vat::VAT => $unexpectedRead,
            Vat::POSTING => $unexpectedRead,
        ], [], $snapshot, assignments: $assignments))
            ->toThrow(InvalidArgumentException::class, 'The tenant assignment cannot be verified against committed VAT progress')
            ->and(DB::table('import_checkpoints')->orderBy('id')->get()->all())->toEqual($checkpoints);
        $this->assertDatabaseCount('vat_snapshot_assignments', 0);
        $this->assertDatabaseCount('import_outcomes', 0);
    }

    $fresh = 'fresh-empty';
    expect(Vat::import($owner, [], [], [], $fresh, assignments: $approved))->toBe($counts)
        ->and(Vat::import($owner, [], [], [], $fresh, assignments: $approved))->toBe($counts);
    $this->assertDatabaseHas('vat_snapshot_assignments', ['snapshot_hash' => hash('sha256', $fresh)]);
    $this->assertDatabaseCount('vat_snapshot_assignments', 1);
    $this->assertDatabaseCount('import_checkpoints', 4);
    $this->assertDatabaseCount('import_outcomes', 0);
});

it('rolls back both table writes, occurrence outcomes and checkpoints when a reader fails', function (): void {
    $identity = IdentityFixture::create();
    Vat::parents($identity);
    $vat = [Vat::configuration()];
    $posting = [Vat::posting()];
    $provider = [Vat::evidence()];
    $checkpoints = DB::table('import_checkpoints')->count();
    $outcomes = DB::table('import_outcomes')->count();
    $broken = function (int $offset) use ($posting): iterable {
        yield from array_slice($posting, $offset);
        throw new RuntimeException('Synthetic posting reader failure');
    };
    expect(fn () => Vat::importReaders($identity, [
        Vat::VAT => new SequentialRows($vat),
        Vat::POSTING => $broken,
    ], $provider))->toThrow(RuntimeException::class, 'Synthetic posting reader failure');

    $this->assertDatabaseCount('vat_configurations', 0);
    $this->assertDatabaseCount('posting_accounts', 0);
    $this->assertDatabaseCount('import_checkpoints', $checkpoints);
    $this->assertDatabaseCount('import_outcomes', $outcomes);
    $this->assertDatabaseCount('vat_snapshot_assignments', 0);
    expect(Vat::import($identity, $vat, $posting, $provider))->toBe([Vat::VAT => 1, Vat::POSTING => 1]);
});
