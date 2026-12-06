<?php

namespace App\Modules\LegacySync\Models;

use App\Foundation\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

final class LegacySyncDefinition extends Model
{
    use BelongsToTenant;
    use HasUlids;

    public $timestamps = false;

    protected $fillable = ['source_hash', 'source_table', 'key_hash', 'fields'];

    protected function casts(): array
    {
        return ['fields' => 'encrypted:array', 'enabled' => 'boolean'];
    }
}
