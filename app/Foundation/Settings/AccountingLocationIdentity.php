<?php

namespace App\Foundation\Settings;

use App\Foundation\Import\IncompleteRejectedKeyProvenance;

interface AccountingLocationIdentity
{
    /**
     * Resolve an accepted, shop-linked location in the active tenant and source installation.
     *
     * @throws IncompleteRejectedKeyProvenance
     */
    public function resolve(string $installation, string $snapshot, int $sourceId, bool $sealIfAbsent = false): ?string;

    /** Resolve the installation hash of a target location in the active tenant. */
    public function sourceHash(string $targetId): ?string;
}
