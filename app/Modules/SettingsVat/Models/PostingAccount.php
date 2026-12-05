<?php

namespace App\Modules\SettingsVat\Models;

use App\Foundation\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

final class PostingAccount extends Model
{
    use BelongsToTenant, HasUlids;

    public $timestamps = false;

    protected $fillable = [
        'source_installation', 'source_hash', 'source_id', 'location_source_id', 'location_id',
        'type', 'position', 'subtype', 'name', 'account', 'retained_positions',
    ];
}
