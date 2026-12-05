<?php

namespace App\Modules\SettingsTenant\Models;

use App\Foundation\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

final class Warehouse extends Model
{
    use BelongsToTenant, HasUlids;

    public $timestamps = false;

    protected $fillable = [
        'source_installation', 'source_hash', 'source_id', 'name', 'type_id',
        'storage_location_type', 'storage_location_zone', 'logistics_type', 'retained_positions',
    ];
}
