<?php

namespace App\Modules\ExchangeDefinitions\Models;

use App\Foundation\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

final class ExchangeRestoreSnapshot extends Model
{
    use BelongsToTenant;
    use HasUlids;

    public $timestamps = false;

    protected $fillable = ['source_hash', 'snapshot_hash', 'intake_hash'];
}
