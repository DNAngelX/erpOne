<?php

namespace App\Modules\ChannelsSettings\Models;

use App\Foundation\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

final class ChannelAdapterReference extends Model
{
    use BelongsToTenant, HasUlids;

    public $timestamps = false;

    protected $fillable = ['channel_setting_id', 'adapter_hash', 'adapter_id', 'account_id', 'reference_id'];
}
