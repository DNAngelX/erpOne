<?php

namespace App\Modules\SettingsTenant\Models;

use App\Foundation\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

final class Store extends Model
{
    use BelongsToTenant, HasUlids;

    public $timestamps = false;

    protected $fillable = ['source_installation', 'source_hash', 'source_id', 'type', 'store_identifier', 'name', 'retained_positions'];

    protected function casts(): array
    {
        return ['source_id' => 'integer', 'store_identifier' => 'integer'];
    }
}
