<?php

namespace App\Modules\ExchangeDefinitions\Models;

use App\Foundation\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

final class ExchangeDefinition extends Model
{
    use BelongsToTenant;
    use HasUlids;

    public $timestamps = false;

    protected $fillable = ['source_hash', 'source_table', 'key_hash', 'parent_id', 'fields'];

    protected function casts(): array
    {
        return ['fields' => 'array', 'enabled' => 'boolean'];
    }
}
