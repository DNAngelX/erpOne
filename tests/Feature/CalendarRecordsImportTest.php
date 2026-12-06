<?php

use App\Foundation\Tenancy\TenantContext;
use App\Modules\CalendarRecords\Application\ImportCalendarRecords;
use App\Modules\Import\Models\ImportCheckpoint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Tests\Support\IdentityFixture;
use Tests\Support\TenantSettingsFixture;

function importCalendarRecords(IdentityFixture $identity, array $readers, string $snapshot = 'calendar-fixture'): array
{
    return app(TenantContext::class)->run(
        $identity->tenant->id,
        fn (): array => app(ImportCalendarRecords::class)->execute('fixture-installation-a', $snapshot, $readers),
    );
}

function calendarTestRows(): array
{
    return [
        'plenty_calendars' => [71, 'Fixture calendar', 'label', 72, 'text', 1, 'text', null, 'text', 1, 0, 0, null, null],
        'plenty_calendar_objects_type' => [71, 'Fixture type', 72, 0, 0, null, null, null],
        'plenty_calendar_buffer_times' => [71, 72, 73, 15, 30],
        'plenty_calendar_principals' => [71, 72, 'entries.read', 73, 'synthetic principal'],
        'plenty_calendar_objects' => array_pad([
            71, null, 72, 'Fixture item', 'synthetic reminder', 73, '2030-01-02 12:00:00',
            '2030-01-02 12:30:00', 'text', 'text', 74, 'text',
        ], 29, null),
        'plenty_calendar_events' => [71, 72, 'Fixture source event', 'synthetic event', 73, 74, 75],
    ];
}

function calendarCheckpoint(IdentityFixture $identity, string $table, string $snapshot = 'calendar-fixture'): object
{
    return DB::table('import_checkpoints')->where([
        'tenant_id' => $identity->tenant->id,
        'source_hash' => hash('sha256', serialize(['fixture-installation-a', $table])),
        'source_table_hash' => hash('sha256', $table),
        'snapshot_hash' => hash('sha256', $snapshot),
    ])->sole();
}

it('records each calendar disposition with stable provenance and no live targets on replay', function (): void {
    $tenant = IdentityFixture::create();
    Queue::fake();
    Notification::fake();

    $dispositions = [
        'plenty_calendars' => 'calendar_metadata_staged',
        'plenty_calendar_objects_type' => 'calendar_item_type_staged',
        'plenty_calendar_buffer_times' => 'calendar_buffer_rule_staged',
        'plenty_calendar_principals' => 'calendar_acl_default_deny',
        'plenty_calendar_objects' => 'calendar_item_no_reminders',
        'plenty_calendar_events' => 'calendar_event_source_archive',
    ];
    $offsets = [];
    $readers = [];
    foreach (calendarTestRows() as $table => $row) {
        $other = $row;
        $other[2] = 'different synthetic value';
        $readers[$table] = function (int $offset) use ($table, $row, $other, &$offsets): array {
            $offsets[$table][] = $offset;

            return array_slice([$row, [71], $other, $row], $offset);
        };
    }

    $counts = array_fill_keys(array_keys($dispositions), 4);
    expect(importCalendarRecords($tenant, $readers))->toBe($counts);
    $first = DB::table('import_outcomes')->orderBy('id')->get()->all();

    expect(importCalendarRecords($tenant, $readers))->toBe($counts)
        ->and(DB::table('import_outcomes')->orderBy('id')->get()->all())->toEqual($first)
        ->and($offsets)->toBe(array_fill_keys(array_keys($dispositions), [0, 4]));

    foreach ($dispositions as $table => $reason) {
        $checkpoint = calendarCheckpoint($tenant, $table);
        $outcomes = DB::table('import_outcomes')->where('checkpoint_id', $checkpoint->id)->orderBy('position')->get();
        expect((int) $checkpoint->position)->toBe(4)
            ->and($outcomes->pluck('reason')->all())->toBe([$reason, 'unknown_shape', $reason, $reason])
            ->and($outcomes->pluck('position')->map(fn ($position): int => (int) $position)->all())->toBe([1, 2, 3, 4]);

        foreach ($outcomes as $outcome) {
            expect($outcome->tenant_id)->toBe($tenant->tenant->id)
                ->and($outcome->source_hash)->toBe($checkpoint->source_hash)
                ->and($outcome->target_id)->toBeNull()
                ->and($outcome->key_hash)->toBeNull()
                ->and($outcome->rejected_key_hash)->toBeNull()
                ->and($outcome->fingerprint)->toBeNull();
        }
    }

    $this->assertDatabaseCount('import_checkpoints', 6);
    $this->assertDatabaseCount('import_outcomes', 24);
    $this->assertDatabaseCount('reference_outbox', 0);
    Queue::assertNothingPushed();
    Notification::assertNothingSent();
});

it('rolls back a failed occurrence and resumes from the committed offset in its own tenant', function (): void {
    $tenant = IdentityFixture::create();
    $other = IdentityFixture::create();
    $rows = calendarTestRows();
    $table = 'plenty_calendars';
    $offsets = [];
    $readers = array_fill_keys(array_keys($rows), fn (): array => []);
    $readers[$table] = function (int $offset) use (&$offsets, $rows, $table): array {
        $offsets[] = $offset;

        return array_slice([$rows[$table], $rows[$table]], $offset);
    };

    $interrupt = true;
    Event::listen('eloquent.updated: '.ImportCheckpoint::class, function (ImportCheckpoint $checkpoint) use (&$interrupt): void {
        if ($interrupt && $checkpoint->wasChanged('position') && (int) $checkpoint->position === 2) {
            throw new RuntimeException('Synthetic calendar checkpoint failure');
        }
    });

    expect(fn () => importCalendarRecords($tenant, $readers))->toThrow(RuntimeException::class, 'Synthetic calendar checkpoint failure')
        ->and((int) calendarCheckpoint($tenant, $table)->position)->toBe(1);
    $this->assertDatabaseCount('import_outcomes', 1);

    $interrupt = false;
    expect(importCalendarRecords($other, $readers)[$table])->toBe(2)
        ->and(importCalendarRecords($tenant, $readers)[$table])->toBe(2)
        ->and($offsets)->toBe([0, 0, 1])
        ->and(calendarCheckpoint($other, $table)->id)->not->toBe(calendarCheckpoint($tenant, $table)->id);
    $this->assertDatabaseCount('import_outcomes', 4);
});

it('keeps apparent references ineffective and preserves separate assignment quarantines', function (): void {
    $tenant = IdentityFixture::create([]);
    $other = IdentityFixture::create();
    TenantSettingsFixture::import($other, TenantSettingsFixture::rows(), 'missing_assignment');
    $token = $tenant->token();
    $this->getJson('/api/v1/entries', $tenant->headers($token))->assertForbidden();

    $rows = calendarTestRows();
    $rows['plenty_calendar_principals'][4] = $other->roleId;
    $unresolved = $rows['plenty_calendar_principals'];
    $unresolved[4] = 'missing-role';
    $readers = array_map(fn (array $row): Closure => fn (int $offset): array => array_slice([$row], $offset), $rows);
    $readers['plenty_calendar_principals'] = fn (int $offset): array => array_slice([$rows['plenty_calendar_principals'], $unresolved], $offset);

    Queue::fake();
    Notification::fake();
    foreach ([
        'missing_assignment' => [],
        'ambiguous_assignment' => ['fixture-installation-a' => [$tenant->tenant->id, $other->tenant->id]],
    ] as $reason => $assignments) {
        TenantSettingsFixture::import($tenant, TenantSettingsFixture::rows(), $reason, assignments: $assignments);
        expect(importCalendarRecords($tenant, $readers, $reason)['plenty_calendar_principals'])->toBe(2);
        $checkpoint = calendarCheckpoint($tenant, 'plenty_calendar_principals', $reason);
        expect(DB::table('import_outcomes')->where('checkpoint_id', $checkpoint->id)->pluck('reason')->all())
            ->toBe(['calendar_acl_default_deny', 'calendar_acl_default_deny']);

        $rejections = DB::table('import_outcomes')->where([
            'tenant_id' => $tenant->tenant->id,
            'reason' => $reason,
        ]);
        expect($rejections->count())->toBe(5)
            ->and((clone $rejections)->whereNull('target_id')->whereNotNull('checkpoint_id')->whereNotNull('position')->count())->toBe(5);
    }

    $this->getJson('/api/v1/entries', $tenant->headers($token))->assertForbidden();
    $this->assertDatabaseCount('stores', 2);
    $this->assertDatabaseCount('warehouses', 1);
    $this->assertDatabaseCount('accounting_locations', 2);
    $this->assertDatabaseCount('reference_outbox', 0);
    Queue::assertNothingPushed();
    Notification::assertNothingSent();

    $migration = require app_path('Modules/CalendarRecords/Database/Migrations/2026_01_01_000019_register_calendar_records_import.php');
    $migration->down();
    $this->assertDatabaseCount('import_checkpoints', 9);
    $this->assertDatabaseCount('import_outcomes', 15);
});

it('requires a tenant context and a reader for every scoped table before opening the snapshot', function (): void {
    $tenant = IdentityFixture::create();
    $reader = fn () => throw new RuntimeException('Calendar reader must stay closed');
    $readers = array_fill_keys(array_keys(calendarTestRows()), $reader);

    expect(fn () => app(ImportCalendarRecords::class)->execute('fixture-installation-a', 'calendar-fixture', $readers))
        ->toThrow(LogicException::class, 'A tenant context is required.');

    unset($readers['plenty_calendar_events']);
    $readers['unexpected_table'] = $reader;
    expect(fn () => importCalendarRecords($tenant, $readers))
        ->toThrow(InvalidArgumentException::class, 'A reader is required for plenty_calendar_events.');
    $this->assertDatabaseCount('import_checkpoints', 0);
});

it('publishes no calendar operation in Laravel or OpenAPI', function (): void {
    $contract = json_decode(file_get_contents(base_path('openapi/v1.json')), true, flags: JSON_THROW_ON_ERROR);
    foreach (array_keys($contract['paths']) as $path) {
        expect(stripos($path, 'calendar'))->toBeFalse();
    }
    foreach (Route::getRoutes() as $route) {
        expect(stripos($route->uri(), 'calendar'))->toBeFalse()
            ->and(stripos($route->getActionName(), 'CalendarRecords'))->toBeFalse();
    }
});
