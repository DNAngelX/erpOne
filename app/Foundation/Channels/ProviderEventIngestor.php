<?php

namespace App\Foundation\Channels;

interface ProviderEventIngestor
{
    /**
     * Process an inbound delivery using the authorized active tenant.
     *
     * @param  array<string, mixed>  $delivery
     */
    public function ingest(string $sourceId, ProviderEventAdapter $adapter, array $delivery): void;
}
