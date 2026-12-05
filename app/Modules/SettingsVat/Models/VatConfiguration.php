<?php

namespace App\Modules\SettingsVat\Models;

use App\Foundation\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

final class VatConfiguration extends Model
{
    use BelongsToTenant, HasUlids;

    public $timestamps = false;

    protected $fillable = [
        'source_installation', 'source_hash', 'source_id', 'location_source_id', 'location_id', 'country_source_id', 'country_id',
        'margin_scheme', 'evidence_status', 'started_at', 'invalid_from', 'rates', 'retained_positions',
    ];

    protected function casts(): array
    {
        return ['rates' => 'array', 'disputed' => 'boolean'];
    }
}
