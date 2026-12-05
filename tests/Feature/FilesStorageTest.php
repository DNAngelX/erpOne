<?php

use App\Foundation\Tenancy\TenantContext;
use App\Modules\FilesStorage\Application\BinarySource;
use App\Modules\FilesStorage\Application\FindFileAvailability;
use App\Modules\FilesStorage\Application\ImportFileMetadata;
use App\Modules\FilesStorage\Infrastructure\LocalBinarySource;
use App\Modules\FilesStorage\Models\HistoricalFile;
use App\Modules\Identity\Models\Tenant;
use App\Modules\Import\Application\SequentialRows;
use App\Modules\Import\Models\ImportCheckpoint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;

function fileStorageRow(?string $key = 'fixture-file', ?string $checksum = null): array
{
    return [
        'positions' => [17, 0, 3, 5, 9, 'Retained label', 'Retained value'],
        'source_key' => $key,
        'sha256' => $checksum,
    ];
}

function importFileStorage(Tenant $tenant, array $rows, string $snapshot): int
{
    return app(TenantContext::class)->run($tenant->id, fn () => app(ImportFileMetadata::class)
        ->execute('fixture-source', $snapshot, new SequentialRows($rows)));
}

it('reconciles all file row dispositions and preserves metadata targets across snapshots', function (): void {
    $tenant = Tenant::factory()->create();
    $checksum = hash('sha256', 'fixture bytes');
    $verified = fileStorageRow('verified', $checksum);
    $unverified = fileStorageRow('unverified');
    $short = fileStorageRow('short');
    array_pop($short['positions']);
    $wrongType = fileStorageRow('wrong-type');
    $wrongType['positions'][0] = '17';
    $rows = [
        $verified,
        fileStorageRow('verified', strtoupper($checksum)),
        fileStorageRow(' '),
        $short,
        $wrongType,
        fileStorageRow('invalid-checksum', 'bogus'),
        $unverified,
    ];

    expect(importFileStorage($tenant, $rows, 'first'))->toBe(7);
    $sourceHash = hash('sha256', serialize(['fixture-source', 'plenty_files']));
    $ledger = DB::table('import_outcomes')->where('tenant_id', $tenant->id)->where('source_hash', $sourceHash);
    $initial = (clone $ledger)->orderBy('position')->get();
    expect($initial->pluck('position')->map(fn ($position): int => (int) $position)->all())->toBe(range(1, 7))
        ->and($initial->pluck('reason')->all())->toBe([null, null, 'missing_key', 'unknown_shape', 'unknown_shape', 'invalid_fields', null])
        ->and($initial[0]->key_hash)->toBe(hash('sha256', 'verified'))
        ->and($initial[1]->replayed_key_hash)->toBe($initial[0]->key_hash)
        ->and($initial[6]->key_hash)->toBe(hash('sha256', 'unverified'));

    $targets = DB::table('historical_files')->where('tenant_id', $tenant->id)->orderBy('id');
    $before = $targets->get();
    expect($before)->toHaveCount(2)
        ->and((string) $before[0]->id)->toBe($initial[0]->target_id)
        ->and((string) $before[1]->id)->toBe($initial[6]->target_id)
        ->and(json_decode($before[0]->positions, true, flags: JSON_THROW_ON_ERROR))->toBe($verified['positions'])
        ->and($before[0]->expected_sha256)->toBe($checksum)
        ->and($before[1]->expected_sha256)->toBeNull();

    expect(importFileStorage($tenant, $rows, 'first'))->toBe(7)
        ->and($ledger->count())->toBe(7);

    $changedPositions = $verified;
    $changedPositions['positions'][6] = 'Changed retained value';
    $changedChecksum = fileStorageRow('verified', hash('sha256', 'different candidate'));
    $later = [$unverified, $verified, $changedPositions, $changedChecksum];
    expect(importFileStorage($tenant, $later, 'later'))->toBe(4)
        ->and(importFileStorage($tenant, $later, 'later'))->toBe(4);

    $checkpoint = DB::table('import_checkpoints')->where([
        'tenant_id' => $tenant->id,
        'source_hash' => $sourceHash,
        'snapshot_hash' => hash('sha256', 'later'),
    ])->first();
    $laterOutcomes = (clone $ledger)->where('checkpoint_id', $checkpoint->id)->orderBy('position')->get();
    expect((int) $checkpoint->position)->toBe(4)
        ->and($laterOutcomes->pluck('reason')->all())->toBe([null, null, 'changed_row', 'changed_row'])
        ->and($laterOutcomes->pluck('replayed_key_hash')->all())->toBe([$initial[6]->key_hash, $initial[0]->key_hash, null, null])
        ->and($laterOutcomes->pluck('conflicting_key_hash')->all())->toBe([null, null, $initial[0]->key_hash, $initial[0]->key_hash])
        ->and($ledger->count())->toBe(11)
        ->and($targets->get()->all())->toEqual($before->all());
    $this->assertDatabaseCount('reference_outbox', 0);
});

it('rolls back a file write and its outcome together when the checkpoint transaction fails', function (): void {
    $tenant = Tenant::factory()->create();
    $rows = [fileStorageRow('first'), fileStorageRow('second')];
    $interrupt = true;
    Event::listen('eloquent.updated: '.ImportCheckpoint::class, function (ImportCheckpoint $checkpoint) use (&$interrupt): void {
        if ($interrupt && (int) $checkpoint->position === 2) {
            throw new RuntimeException('Synthetic checkpoint interruption');
        }
    });

    expect(fn () => importFileStorage($tenant, $rows, 'rollback'))->toThrow(RuntimeException::class, 'Synthetic checkpoint interruption');
    $this->assertDatabaseCount('historical_files', 1);
    $this->assertDatabaseCount('import_outcomes', 1);
    $this->assertDatabaseHas('import_checkpoints', ['tenant_id' => $tenant->id, 'position' => 1]);
    $firstId = DB::table('import_outcomes')->where('position', 1)->value('target_id');

    $interrupt = false;
    $offsets = [];
    $readAfter = function (int $offset) use (&$offsets, $rows): iterable {
        $offsets[] = $offset;

        return array_slice($rows, $offset);
    };
    $committed = app(TenantContext::class)->run($tenant->id, fn () => app(ImportFileMetadata::class)
        ->execute('fixture-source', 'rollback', $readAfter));

    expect($committed)->toBe(2)
        ->and($offsets)->toBe([1])
        ->and(DB::table('import_outcomes')->where('position', 1)->value('target_id'))->toBe($firstId);
    $this->assertDatabaseCount('historical_files', 2);
    $this->assertDatabaseCount('import_outcomes', 2);
});

it('resolves file availability only for the active tenant and requires a matching digest', function (): void {
    $tenant = Tenant::factory()->create();
    $other = Tenant::factory()->create();
    $disk = Storage::fake('files-storage-fixture');
    app()->instance(BinarySource::class, new LocalBinarySource($disk));
    $lookup = app(FindFileAvailability::class);
    $candidate = "\x00synthetic bytes\xFF";
    $rows = [fileStorageRow('verified', hash('sha256', $candidate)), fileStorageRow('unverified')];

    expect(fn () => app(ImportFileMetadata::class)->execute('fixture-source', 'files', new SequentialRows($rows)))
        ->toThrow(LogicException::class, 'A tenant context is required.');
    expect(importFileStorage($tenant, $rows, 'files'))->toBe(2)
        ->and(importFileStorage($other, [$rows[0]], 'files'))->toBe(1);

    $scope = app(TenantContext::class);
    [$verifiedId, $unverifiedId] = $scope->run($tenant->id, fn () => HistoricalFile::query()->orderBy('id')->pluck('id')->all());
    $otherFileId = $scope->run($other->id, fn () => HistoricalFile::query()->sole()->id);
    $find = fn (int $id): ?array => $scope->run($tenant->id, fn () => $lookup->execute($id));
    $absentId = max($verifiedId, $unverifiedId, $otherFileId) + 1;
    expect(fn () => $lookup->execute($verifiedId))->toThrow(LogicException::class, 'A tenant context is required.');
    expect($scope->run($other->id, fn () => $lookup->execute($verifiedId)))->toBeNull()
        ->and($find($otherFileId))->toBe($find($absentId))->toBeNull();

    $disk->put($other->id.'/'.$verifiedId, $candidate);
    $disk->put($tenant->id.'/'.$unverifiedId, $candidate);
    $missing = ['id' => $verifiedId, 'status' => 'unavailable', 'reason' => 'missing_bytes'];
    expect($find($verifiedId))->toBe($missing)
        ->and($find($verifiedId))->toBe($missing)
        ->and($find($unverifiedId))->toBe(['id' => $unverifiedId, 'status' => 'unavailable', 'reason' => 'checksum_unverified']);

    $disk->put($tenant->id.'/'.$verifiedId, 'different bytes');
    expect($find($verifiedId))->toBe(['id' => $verifiedId, 'status' => 'unavailable', 'reason' => 'checksum_mismatch']);

    $disk->put($tenant->id.'/'.$verifiedId, $candidate);
    expect($find($verifiedId))->toBe(['id' => $verifiedId, 'status' => 'available', 'reason' => null]);
    $this->assertDatabaseCount('historical_files', 3);
});

it('closes an open candidate and reports missing bytes when reading raises a warning', function (): void {
    $tenant = Tenant::factory()->create();
    $rows = [fileStorageRow('fixture-file', hash('sha256', 'fixture bytes'))];
    expect(importFileStorage($tenant, $rows, 'read-failure'))->toBe(1);

    $scope = app(TenantContext::class);
    $fileId = $scope->run($tenant->id, fn () => HistoricalFile::query()->sole()->id);
    $source = new class implements BinarySource
    {
        /** @var resource */
        public $stream;

        public function open(string $tenantId, int $fileId)
        {
            return $this->stream = fopen(__DIR__, 'rb');
        }
    };
    $lookup = new FindFileAvailability($scope, $source);

    set_error_handler(static fn (int $severity, string $message) => throw new ErrorException($message, 0, $severity), E_WARNING | E_NOTICE);
    try {
        $availability = $scope->run($tenant->id, fn () => $lookup->execute($fileId));
    } finally {
        restore_error_handler();
    }

    expect($availability)->toBe(['id' => $fileId, 'status' => 'unavailable', 'reason' => 'missing_bytes'])
        ->and(gettype($source->stream))->toBe('resource (closed)');
});
