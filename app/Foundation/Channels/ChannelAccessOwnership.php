<?php

namespace App\Foundation\Channels;

/** Implemented and registered by the provider adapter that owns provisioning. */
interface ChannelAccessOwnership
{
    public function adapterId(): string;

    /** Confirm ownership against local provisioning records using canonical ULIDs. */
    public function owns(string $tenantId, string $accountId, string $referenceId): bool;
}
