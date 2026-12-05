<?php

namespace App\Modules\Import\Models;

use App\Foundation\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

final class ImportOutcome extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $fillable = [
        'source_hash',
        'checkpoint_id',
        'position',
        'key_hash',
        'target_id',
        'fingerprint',
        'conflicting_key_hash',
        'rejected_key_hash',
        'rejected_key_checked',
        'replayed_key_hash',
        'reason',
    ];
}
