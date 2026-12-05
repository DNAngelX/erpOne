<?php

namespace App\Modules\ChannelsAdapters\Models;

use App\Foundation\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

final class ProviderEventReceipt extends Model
{
    use BelongsToTenant, HasUlids;

    public $timestamps = false;

    protected $fillable = ['event_hash', 'source_id', 'event_id', 'origin_id', 'channel_id'];
}
