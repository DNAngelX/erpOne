<?php

namespace App\Modules\SettingsGeo\Models;

use App\Foundation\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

final class GeoImportRecord extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $fillable = [
        'source_system',
        'source_hash',
        'source_table',
        'source_key',
        'disposition',
        'projection',
        'retained_positions',
        'country_id',
        'currency_id',
    ];

    protected function casts(): array
    {
        return ['projection' => 'array'];
    }
}
