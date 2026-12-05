<?php

namespace App\Modules\ChannelsCatalog\Application;

use App\Foundation\Channels\CatalogIdentifier;
use App\Foundation\Channels\OriginCatalog;
use App\Modules\ChannelsCatalog\Models\ChannelOrigin;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;

final class PersistedOriginCatalog implements OriginCatalog
{
    public function record(string $originId, string $channelId): void
    {
        CatalogIdentifier::validate($originId);
        CatalogIdentifier::validate($channelId);

        $originHash = hash('sha256', $originId);
        $origins = ChannelOrigin::query()->where('origin_hash', $originHash);
        $origin = $origins->first();

        if ($origin === null) {
            try {
                ChannelOrigin::query()->create([
                    'origin_hash' => $originHash,
                    'origin_id' => $originId,
                    'channel_id' => $channelId,
                ]);

                return;
            } catch (UniqueConstraintViolationException $exception) {
                // A locking read sees the winning row even if the caller's snapshot predates it.
                $origin = $origins->sharedLock()->first() ?? throw $exception;
            }
        }

        if ($origin->origin_id !== $originId || $origin->channel_id !== $channelId) {
            throw new DomainException('The origin already has a different association.');
        }
    }

    public function resolve(string $originId): ?array
    {
        CatalogIdentifier::validate($originId);
        $origin = ChannelOrigin::query()->where('origin_hash', hash('sha256', $originId))->first();

        if ($origin === null || $origin->origin_id !== $originId) {
            return null;
        }

        return ['origin_id' => $origin->origin_id, 'channel_id' => $origin->channel_id];
    }
}
