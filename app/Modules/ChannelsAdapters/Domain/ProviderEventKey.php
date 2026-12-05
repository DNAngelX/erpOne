<?php

namespace App\Modules\ChannelsAdapters\Domain;

use InvalidArgumentException;

final readonly class ProviderEventKey
{
    public function __construct(public string $sourceId, public string $eventId)
    {
        foreach ([$sourceId, $eventId] as $identifier) {
            if (strlen($identifier) > 255 || preg_match('/(*UCP)\S/u', $identifier) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $identifier) === 1) {
                throw new InvalidArgumentException('Source and event identifiers must be nonblank UTF-8 of up to 255 bytes without ASCII control characters.');
            }
        }
    }

    public function hash(): string
    {
        return hash('sha256', $this->sourceId."\0".$this->eventId);
    }
}
