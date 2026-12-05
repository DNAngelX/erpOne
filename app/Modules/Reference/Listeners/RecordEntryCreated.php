<?php

namespace App\Modules\Reference\Listeners;

use App\Foundation\Tenancy\TenantContext;
use App\Modules\Reference\Events\EntryCreated;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

final class RecordEntryCreated
{
    public function handle(EntryCreated $event): void
    {
        if (DB::transactionLevel() === 0 || app(TenantContext::class)->id() !== $event->tenantId) {
            throw new LogicException('Record the event within the originating tenant transaction.');
        }

        DB::table('reference_outbox')->insert([
            'id' => strtolower((string) Str::ulid()),
            'tenant_id' => $event->tenantId,
            'entry_id' => $event->entryId,
            'event_type' => EntryCreated::TYPE,
            'available_at' => now(),
        ]);
    }
}
