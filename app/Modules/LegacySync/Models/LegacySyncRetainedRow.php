<?php

namespace App\Modules\LegacySync\Models;

use App\Foundation\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

final class LegacySyncRetainedRow extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $fillable = ['snapshot_id', 'source_table', 'position', 'positional_payload'];

    protected function casts(): array
    {
        return ['positional_payload' => 'encrypted'];
    }
}
