<?php

namespace App\Modules\ChannelsSettings\Application;

use App\Foundation\Audit\AuditLog;
use App\Foundation\Channels\OriginCatalog;
use App\Foundation\Identity\TenantAuthorization;
use App\Foundation\Tenancy\TenantContext;
use App\Modules\ChannelsSettings\Models\ChannelSetting;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

final readonly class ConfigureChannelSettings
{
    public const WRITE_PERMISSION = 'channels.settings.write';

    public function __construct(
        private OriginCatalog $catalog,
        private TenantContext $tenant,
        private TenantAuthorization $authorization,
        private AuditLog $audit,
    ) {}

    /** Change generic enablement for an authorized backend caller. */
    public function setEnabled(int $actorId, string $originId, bool $enabled): void
    {
        if (! $this->authorization->permits($actorId, $this->tenant->id(), self::WRITE_PERMISSION)) {
            throw new AuthorizationException;
        }

        DB::transaction(function () use ($actorId, $originId, $enabled): void {
            $channelId = $this->catalog->resolve($originId)['channel_id'] ?? throw new DomainException('The origin has no catalog channel.');
            $setting = ChannelSetting::query()->lockForUpdate()->createOrFirst(
                ['channel_hash' => hash('sha256', $channelId)],
                ['channel_id' => $channelId, 'enabled' => $enabled],
            );

            if ($setting->wasRecentlyCreated || $setting->enabled !== $enabled) {
                if (! $setting->wasRecentlyCreated) {
                    $setting->update(['enabled' => $enabled]);
                }
                $this->audit->record($actorId, 'channels.settings.enabled.set', $setting->getKey());
            }
        }, attempts: 5);
    }

    public function enabled(string $originId): ?bool
    {
        $this->tenant->id();
        $channelId = $this->catalog->resolve($originId)['channel_id'] ?? null;

        return $channelId === null
            ? null
            : ChannelSetting::query()->where('channel_hash', hash('sha256', $channelId))->value('enabled');
    }
}
