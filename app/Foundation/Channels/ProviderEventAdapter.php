<?php

namespace App\Foundation\Channels;

interface ProviderEventAdapter
{
    /** @param array<string, mixed> $delivery */
    public function normalize(array $delivery): ProviderEvent;
}
