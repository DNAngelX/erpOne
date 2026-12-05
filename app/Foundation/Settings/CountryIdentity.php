<?php

namespace App\Foundation\Settings;

use App\Foundation\Import\IncompleteRejectedKeyProvenance;

interface CountryIdentity
{
    /**
     * Resolve an accepted geography target ID in the active tenant and source installation.
     *
     * @throws IncompleteRejectedKeyProvenance
     */
    public function resolve(string $installation, string $snapshot, int $sourceId, bool $sealIfAbsent = false): ?int;
}
