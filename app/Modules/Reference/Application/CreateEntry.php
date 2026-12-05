<?php

namespace App\Modules\Reference\Application;

use App\Foundation\Audit\AuditLog;
use App\Foundation\Tenancy\TenantContext;
use App\Modules\Reference\Domain\EntryStatus;
use App\Modules\Reference\Events\EntryCreated;
use App\Modules\Reference\Models\Entry;
use Illuminate\Support\Facades\DB;

final class CreateEntry
{
    public function __construct(private readonly TenantContext $context, private readonly AuditLog $audit) {}

    public function execute(int $actorId, string $name, EntryStatus $status): Entry
    {
        return DB::transaction(function () use ($actorId, $name, $status): Entry {
            $entry = Entry::query()->create(['name' => $name, 'status' => $status]);
            $this->audit->record($actorId, 'reference.entry.created', $entry->getKey());
            event(new EntryCreated($this->context->id(), $entry->getKey()));

            return $entry;
        });
    }
}
