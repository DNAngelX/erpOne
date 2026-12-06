<?php

namespace App\Modules\ExchangeDefinitions\Models;

use App\Foundation\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

final class ExchangeRetainedRow extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $fillable = ['snapshot_id', 'source_table', 'position', 'positional_payload'];

    protected function casts(): array
    {
        return ['positional_payload' => 'encrypted'];
    }
}
