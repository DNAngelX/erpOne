<?php

namespace App\Foundation\Channels;

interface OriginCatalog
{
    /** Record an immutable association in the authorized active tenant. */
    public function record(string $originId, string $channelId): void;

    /** @return array{origin_id: string, channel_id: string}|null */
    public function resolve(string $originId): ?array;
}
