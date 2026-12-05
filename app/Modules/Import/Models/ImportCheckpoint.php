<?php

namespace App\Modules\Import\Models;

use App\Foundation\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

final class ImportCheckpoint extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $fillable = ['source_hash', 'snapshot_hash', 'source_table_hash', 'requires_provenance', 'position', 'parent_stream_completed'];

    protected function casts(): array
    {
        return ['position' => 'integer', 'requires_provenance' => 'boolean', 'parent_stream_completed' => 'boolean'];
    }
}
