<?php

namespace App\Modules\ChannelsAdapters\Application;

use App\Foundation\Channels\CatalogIdentifier;
use App\Foundation\Channels\OriginCatalog;
use App\Foundation\Channels\ProviderEventAdapter;
use App\Foundation\Channels\ProviderEventIngestor;
use App\Foundation\Tenancy\TenantContext;
use App\Modules\ChannelsAdapters\Domain\ProviderEventKey;
use App\Modules\ChannelsAdapters\Models\ProviderEventReceipt;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

final class PersistedProviderEventIngestor implements ProviderEventIngestor
{
    public function __construct(private TenantContext $tenant, private OriginCatalog $catalog) {}

    public function ingest(string $sourceId, ProviderEventAdapter $adapter, array $delivery): void
    {
        $this->tenant->id();
        $event = $adapter->normalize($delivery);
        $key = new ProviderEventKey($sourceId, $event->eventId);
        CatalogIdentifier::validate($event->originId);
        CatalogIdentifier::validate($event->channelId);

        $eventHash = $key->hash();

        DB::transaction(function () use ($key, $event, $eventHash): void {
            try {
                ProviderEventReceipt::query()->create([
                    'event_hash' => $eventHash,
                    'source_id' => $key->sourceId,
                    'event_id' => $key->eventId,
                    'origin_id' => $event->originId,
                    'channel_id' => $event->channelId,
                ]);
            } catch (UniqueConstraintViolationException $exception) {
                // A locking read sees the winning receipt even under an older snapshot.
                $receipt = ProviderEventReceipt::query()->where('event_hash', $eventHash)->sharedLock()->first()
                    ?? throw $exception;

                if ($receipt->source_id !== $key->sourceId || $receipt->event_id !== $key->eventId
                    || $receipt->origin_id !== $event->originId || $receipt->channel_id !== $event->channelId) {
                    throw new DomainException('The event identifier already has a different association.');
                }

                return;
            }

            $this->catalog->record($event->originId, $event->channelId);
        });
    }
}
