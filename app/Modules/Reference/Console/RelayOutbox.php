<?php

namespace App\Modules\Reference\Console;

use App\Modules\Reference\Jobs\ProjectEntryCreated;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Throwable;

final class RelayOutbox extends Command
{
    protected $signature = 'foundation:relay-outbox';

    protected $description = 'Relay committed reference events to the configured queue';

    public function handle(): int
    {
        $events = DB::transaction(function () {
            $events = DB::table('reference_outbox')->whereNull('processed_at')->where('available_at', '<=', now())
                ->orderBy('available_at')->orderBy('id')->limit(100)->lockForUpdate()->get(['id', 'tenant_id']);

            if ($events->isNotEmpty()) {
                DB::table('reference_outbox')->whereIn('id', $events->pluck('id'))->update(['available_at' => now()->addMinute()]);
            }

            return $events;
        }, attempts: 3);

        $failed = false;
        foreach ($events as $event) {
            try {
                Bus::dispatch(new ProjectEntryCreated($event->tenant_id, $event->id));
            } catch (Throwable $exception) {
                report($exception);
                $failed = true;
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
