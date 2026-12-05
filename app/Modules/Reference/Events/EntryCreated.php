<?php

namespace App\Modules\Reference\Events;

final readonly class EntryCreated
{
    public const TYPE = 'reference.entry.created.v1';

    public function __construct(public string $tenantId, public string $entryId) {}
}
