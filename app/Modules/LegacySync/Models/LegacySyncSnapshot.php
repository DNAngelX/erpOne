<?php

namespace App\Modules\LegacySync\Models;

use App\Foundation\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

final class LegacySyncSnapshot extends Model
{
    use BelongsToTenant;
    use HasUlids;

    public $timestamps = false;

    protected $fillable = ['source_hash', 'snapshot_hash', 'intake_hash'];
}
