<?php

namespace App\Modules\ChannelsCatalog\Models;

use App\Foundation\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

final class ChannelOrigin extends Model
{
    use BelongsToTenant, HasUlids;

    public $timestamps = false;

    protected $fillable = ['origin_hash', 'origin_id', 'channel_id'];
}
