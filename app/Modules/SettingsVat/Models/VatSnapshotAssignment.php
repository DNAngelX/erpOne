<?php

namespace App\Modules\SettingsVat\Models;

use App\Foundation\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

final class VatSnapshotAssignment extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $fillable = ['source_hash', 'snapshot_hash', 'assignment_hash'];
}
