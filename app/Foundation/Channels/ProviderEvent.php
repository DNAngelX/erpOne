<?php

namespace App\Foundation\Channels;

final readonly class ProviderEvent
{
    public function __construct(
        public string $eventId,
        public string $originId,
        public string $channelId,
    ) {}
}
