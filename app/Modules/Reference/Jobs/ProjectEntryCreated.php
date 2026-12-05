<?php

namespace App\Modules\Reference\Jobs;

use App\Foundation\Tenancy\TenantContext;
use App\Modules\Reference\Events\EntryCreated;
use App\Modules\Reference\Models\Entry;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

final class ProjectEntryCreated implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public readonly string $tenantId, public readonly string $outboxId) {}

    public function handle(TenantContext $context): void
    {
        $context->run($this->tenantId, function () use ($context): void {
            DB::transaction(function () use ($context): void {
                $outbox = DB::table('reference_outbox')
                    ->where('id', $this->outboxId)->where('tenant_id', $context->id())
                    ->whereNull('processed_at')->lockForUpdate()->first();

                if ($outbox === null || $outbox->event_type !== EntryCreated::TYPE) {
                    return;
                }

                $entry = Entry::query()->findOrFail($outbox->entry_id);
                if ($entry->processed_at === null) {
                    $entry->forceFill(['processed_at' => now()])->save();
                }

                DB::table('reference_outbox')->where('id', $outbox->id)->where('tenant_id', $context->id())
                    ->update(['processed_at' => now()]);
            });
        });
    }
}
