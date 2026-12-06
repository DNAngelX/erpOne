<?php

namespace App\Foundation\Channels;

/** Internal contract for authorized provider adapters in the active tenant. */
interface ChannelAdapterAccess
{
    /** Record access confirmed by the registered adapter. For rotation, supply the expected current reference. */
    public function record(int $actorId, string $originId, ProvisionedChannelAccess $access, ?string $replaceReferenceId = null): void;

    /** Resolve an adapter-owned access reference in the active tenant. */
    public function resolve(string $originId, string $adapterId, string $accountId): ?string;
}
