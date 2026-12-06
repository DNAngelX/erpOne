<?php

namespace App\Foundation\Import;

/** Read committed progress for a single historical table in the active tenant. */
interface HistoricalSnapshotProgress
{
    /**
     * An existing checkpoint may have position zero after a committed empty intake.
     * The grouped outcomes include a null reason for recorded acceptance or replay.
     * Core's unknown_shape and missing_key reasons describe rows rejected before module validation.
     * Core's changed_row reason describes a fingerprint conflict after module validation.
     * A committed position can exceed the outcome total when unchanged rows were not tracked.
     *
     * @return array{has_checkpoint: bool, position: int, outcomes: list<array{reason: ?string, count: int}>}
     */
    public function committedProgress(string $sourceSystem, string $table, string $snapshot): array;
}
