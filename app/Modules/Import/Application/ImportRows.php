<?php

namespace App\Modules\Import\Application;

use App\Foundation\Import\HistoricalRowRejection;
use App\Foundation\Import\IncompleteRejectedKeyProvenance;
use App\Modules\Import\Domain\QuarantineReason;
use App\Modules\Import\Domain\RowFingerprint;
use App\Modules\Import\Domain\RowLayout;
use App\Modules\Import\Models\ImportCheckpoint;
use App\Modules\Import\Models\ImportOutcome;
use Closure;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use UnexpectedValueException;

final class ImportRows
{
    private const REJECTED_KEY_PAGE_SIZE = 256;

    /**
     * @param  callable(int): iterable<mixed>  $readAfter  Open the immutable snapshot after the given number of rows.
     * @param  (Closure(string, list<mixed>): (string|int))|HistoricalRowRejection  $write  Target writer or fixed disposition for recognized rows.
     * @param  (Closure(list<mixed>): ?HistoricalRowRejection)|null  $reject  Reject a keyed row or, when enabled, a recognized row without a usable key.
     * @param  (Closure(mixed): ?string)|null  $rejectedKey
     * @param  (Closure(list<mixed>): ?HistoricalRowRejection)|null  $rejectNew
     * @param  (Closure(bool, mixed, int): void)|null  $beforeRecord  Runs under the checkpoint lock for a new occurrence, including malformed rows.
     */
    public function execute(
        string $sourceSystem,
        string $table,
        string $snapshot,
        callable $readAfter,
        RowLayout $layout,
        Closure|HistoricalRowRejection $write,
        ?Closure $reject = null,
        ?Closure $rejectedKey = null,
        bool $trackRepeats = false,
        ?Closure $rejectNew = null,
        bool $recoverRejectedKeys = false,
        ?Closure $beforeRecord = null,
        bool $rejectMissingKey = false,
    ): int {
        if ($sourceSystem === '' || $table === '' || $snapshot === '') {
            throw new InvalidArgumentException('A source system, table and immutable snapshot identity are required.');
        }
        if ($recoverRejectedKeys && $rejectedKey === null) {
            throw new InvalidArgumentException('Rejected key recovery requires a canonical key extractor.');
        }

        $tableHash = hash('sha256', $table);
        $requiresProvenance = $write instanceof HistoricalRowRejection || $reject !== null || $rejectNew !== null || $rejectedKey !== null || $trackRepeats;
        $checkpoint = ImportCheckpoint::query()->firstOrCreate([
            'source_hash' => $this->sourceHash($sourceSystem, $table),
            'snapshot_hash' => hash('sha256', $snapshot),
        ], ['position' => 0, 'source_table_hash' => $tableHash, 'requires_provenance' => $requiresProvenance]);

        if ($checkpoint->source_table_hash === null) {
            $checkpoint->update(['source_table_hash' => $tableHash]);
        }
        if ($requiresProvenance && ! $checkpoint->requires_provenance && ! $checkpoint->parent_stream_completed) {
            $checkpoint->update(['requires_provenance' => true]);
        }
        [$committed, $input] = $recoverRejectedKeys && $checkpoint->position > 0
            ? $this->recoverRejectedKeys($checkpoint, $readAfter, $layout, $rejectedKey)
            : [$checkpoint->position, $readAfter($checkpoint->position)];
        $position = $committed;
        foreach ($input as $row) {
            $position++;
            if ($position <= $committed) {
                continue;
            }

            $committed = DB::transaction(function () use ($checkpoint, $position, $row, $layout, $write, $reject, $rejectedKey, $trackRepeats, $rejectNew, $recoverRejectedKeys, $beforeRecord, $rejectMissingKey): int {
                $current = ImportCheckpoint::query()->lockForUpdate()->findOrFail($checkpoint->id);
                if ($current->position >= $position) {
                    return $current->position;
                }
                if ($current->parent_stream_completed) {
                    throw new UnexpectedValueException('The immutable parent stream has already completed.');
                }

                $identity = $layout->identify($row);
                $beforeRecord?->__invoke(is_string($identity), $row, $position);
                $provenanceKey = is_string($identity) ? $identity : $rejectedKey?->__invoke($row);
                if ($reject !== null && (is_string($identity) || ($rejectMissingKey && $identity === QuarantineReason::MissingKey))) {
                    $identity = $reject($row) ?? $identity;
                }

                $this->record($current, $position, $identity, $row, $write, $provenanceKey, $recoverRejectedKeys, $trackRepeats, $rejectNew);
                $current->update(['position' => $position]);

                return $position;
            }, attempts: 5);
        }

        if ($recoverRejectedKeys) {
            ImportCheckpoint::query()->whereKey($checkpoint->id)->where('position', $position)
                ->where('parent_stream_completed', false)->update(['parent_stream_completed' => true]);
        }

        return $committed;
    }

    public function requireParentStreamReady(string $sourceSystem, string $table, string $snapshot, bool $sealIfAbsent = false): void
    {
        $checkpoints = $this->snapshotCheckpoint($sourceSystem, $table, $snapshot);
        $checkpoint = (clone $checkpoints)->lockForUpdate()->first();
        if ($checkpoint === null && $sealIfAbsent) {
            // An unprovided parent stream is empty for this immutable snapshot after a child links to it.
            try {
                $checkpoint = ImportCheckpoint::query()->create([
                    'source_hash' => $this->sourceHash($sourceSystem, $table),
                    'snapshot_hash' => hash('sha256', $snapshot),
                    'source_table_hash' => hash('sha256', $table),
                    'position' => 0,
                    'parent_stream_completed' => true,
                ]);
            } catch (UniqueConstraintViolationException $exception) {
                $checkpoint = $checkpoints->lockForUpdate()->first() ?? throw $exception;
            }
        }

        if ($checkpoint !== null && ! $checkpoint->parent_stream_completed) {
            throw new IncompleteRejectedKeyProvenance($table);
        }
    }

    /**
     * @return array{int, iterable<mixed>} The locked checkpoint position and its unread rows.
     */
    private function recoverRejectedKeys(ImportCheckpoint $checkpoint, callable $readAfter, RowLayout $layout, Closure $rejectedKey): array
    {
        return DB::transaction(function () use ($checkpoint, $readAfter, $layout, $rejectedKey): array {
            $current = ImportCheckpoint::query()->lockForUpdate()->findOrFail($checkpoint->id);
            $pending = $this->uncheckedShapeRejections(ImportOutcome::query()->where('checkpoint_id', $current->id))
                ->where('position', '<=', $current->position)
                ->lockForUpdate()
                ->select(['id', 'tenant_id', 'position', 'reason'])
                ->lazyById(self::REJECTED_KEY_PAGE_SIZE, 'position')->getIterator();
            $pending->rewind();

            if (! $pending->valid()) {
                return [$current->position, $readAfter($current->position)];
            }

            $position = (int) $pending->current()->position - 1;
            $input = (static function () use ($readAfter, $position): Generator {
                yield from $readAfter($position);
            })();
            foreach ($input as $row) {
                $position++;
                $outcome = $pending->current();
                if ($outcome !== null && $position === (int) $outcome->position) {
                    $identity = $layout->identify($row);
                    if (! $identity instanceof QuarantineReason || $identity->value !== $outcome->reason) {
                        throw new UnexpectedValueException('The immutable snapshot does not match the saved rejection at position '.$position.'.');
                    }

                    $key = $rejectedKey($row);
                    $outcome->update([
                        'rejected_key_hash' => $key === null ? null : hash('sha256', $key),
                        'rejected_key_checked' => true,
                    ]);
                    $pending->next();
                }

                if ($position === $current->position) {
                    return [$position, $this->remainingRows($input)];
                }
            }

            throw new UnexpectedValueException('The immutable snapshot ended before its saved checkpoint.');
        });
    }

    /** @return Generator<mixed> */
    private function remainingRows(Generator $input): Generator
    {
        for ($input->next(); $input->valid(); $input->next()) {
            yield $input->current();
        }
    }

    /**
     * @param  Builder<ImportOutcome>  $outcomes
     * @return Builder<ImportOutcome>
     */
    private function uncheckedShapeRejections(Builder $outcomes): Builder
    {
        return $outcomes->where('rejected_key_checked', false)
            ->whereNull('rejected_key_hash')
            ->whereIn('reason', [QuarantineReason::UnknownShape->value, QuarantineReason::MissingKey->value]);
    }

    public function hasConflict(string $sourceSystem, string $table, string $snapshot, string $sourceKey): bool
    {
        $keyHash = hash('sha256', $sourceKey);
        $checkpoint = $this->snapshotCheckpoint($sourceSystem, $table, $snapshot)->lockForUpdate()->first(['id']);
        if ($checkpoint === null) {
            return false;
        }
        $outcomes = ImportOutcome::query()->where('checkpoint_id', $checkpoint->id);

        return (clone $outcomes)->where('rejected_key_hash', $keyHash)->lockForUpdate()->first(['id']) !== null
            || $outcomes->where('conflicting_key_hash', $keyHash)->lockForUpdate()->first(['id']) !== null;
    }

    public function wasAcceptedInSnapshot(string $sourceSystem, string $table, string $snapshot, string $sourceKey): bool
    {
        $keyHash = hash('sha256', $sourceKey);

        return $this->snapshotOutcomes($sourceSystem, $table, $snapshot)
            ->where(fn (Builder $query): Builder => $query->where('key_hash', $keyHash)->orWhere('replayed_key_hash', $keyHash))
            ->exists();
    }

    /** @return array{has_checkpoint: bool, position: int, outcomes: list<array{reason: ?string, count: int}>} */
    public function committedProgress(string $sourceSystem, string $table, string $snapshot): array
    {
        $checkpoint = $this->snapshotCheckpoint($sourceSystem, $table, $snapshot)->first(['id', 'position']);
        if ($checkpoint === null) {
            return ['has_checkpoint' => false, 'position' => 0, 'outcomes' => []];
        }

        $outcomes = ImportOutcome::query()->where('checkpoint_id', $checkpoint->id)
            ->where('position', '<=', $checkpoint->position)
            ->selectRaw('reason, count(*) as occurrence_count')
            ->groupBy('reason')->get()
            ->map(fn (ImportOutcome $outcome): array => ['reason' => $outcome->reason, 'count' => (int) $outcome->occurrence_count])
            ->all();

        return ['has_checkpoint' => true, 'position' => $checkpoint->position, 'outcomes' => $outcomes];
    }

    /** @return Builder<ImportOutcome> */
    private function snapshotOutcomes(string $sourceSystem, string $table, string $snapshot): Builder
    {
        return ImportOutcome::query()->whereIn('checkpoint_id', $this->snapshotCheckpoint($sourceSystem, $table, $snapshot)->select('id'));
    }

    /** @return Builder<ImportCheckpoint> */
    private function snapshotCheckpoint(string $sourceSystem, string $table, string $snapshot): Builder
    {
        return ImportCheckpoint::query()
            ->where('source_hash', $this->sourceHash($sourceSystem, $table))
            ->where('snapshot_hash', hash('sha256', $snapshot));
    }

    private function sourceHash(string $sourceSystem, string $table): string
    {
        return hash('sha256', serialize([$sourceSystem, $table]));
    }

    private function record(ImportCheckpoint $checkpoint, int $position, string|QuarantineReason|HistoricalRowRejection $identity, mixed $row, Closure|HistoricalRowRejection $write, ?string $provenanceKey, bool $checkedRejectedKey, bool $trackRepeats, ?Closure $rejectNew): void
    {
        $location = [
            'source_hash' => $checkpoint->source_hash,
            'checkpoint_id' => $checkpoint->id,
            'position' => $position,
        ];
        if ($write instanceof HistoricalRowRejection) {
            $reason = $identity instanceof HistoricalRowRejection || $identity === QuarantineReason::UnknownShape ? $identity : $write;
            $this->recordRejection($location, $reason, null);

            return;
        }

        if (! is_string($identity)) {
            $this->recordRejection($location, $identity, $provenanceKey, $checkedRejectedKey);

            return;
        }

        $fingerprint = RowFingerprint::of($row);
        $key = [
            'source_hash' => $checkpoint->source_hash,
            'key_hash' => hash('sha256', $identity),
        ];
        $accepted = null;
        if ($rejectNew !== null) {
            $accepted = ImportOutcome::query()->where($key)->lockForUpdate()->first();
            if ($accepted === null && ($rejection = $rejectNew($row)) !== null) {
                $this->recordRejection($location, $rejection, $identity);

                return;
            }
        }
        $accepted ??= ImportOutcome::query()->lockForUpdate()->createOrFirst($key, [...$location, 'fingerprint' => $fingerprint]);

        if ($accepted->wasRecentlyCreated) {
            $target = $write($identity, $row);
            if ((! is_string($target) && ! is_int($target)) || (string) $target === '' || strlen((string) $target) > 255) {
                throw new UnexpectedValueException('The import writer must return a target ID of 1 to 255 bytes.');
            }
            $accepted->update(['target_id' => (string) $target]);
        } elseif ($accepted->fingerprint !== $fingerprint) {
            ImportOutcome::query()->create([
                ...$location,
                'conflicting_key_hash' => $accepted->key_hash,
                'fingerprint' => $fingerprint,
                'reason' => QuarantineReason::ChangedRow->value,
            ]);
        } elseif ($trackRepeats) {
            ImportOutcome::query()->create([
                ...$location,
                'replayed_key_hash' => $accepted->key_hash,
            ]);
        }
    }

    /** @param array{source_hash: string, checkpoint_id: int, position: int} $location */
    private function recordRejection(array $location, QuarantineReason|HistoricalRowRejection $reason, ?string $provenanceKey, bool $checkedRejectedKey = false): void
    {
        ImportOutcome::query()->create([
            ...$location,
            'reason' => $reason->value,
            'rejected_key_hash' => $provenanceKey === null ? null : hash('sha256', $provenanceKey),
            ...($checkedRejectedKey && $provenanceKey === null ? ['rejected_key_checked' => true] : []),
        ]);
    }
}
