<?php

namespace App\Modules\FinanceMethods\Models;

use App\Foundation\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

final class PaymentIntake extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $fillable = ['source_hash', 'snapshot_hash', 'assignment_hash'];
}
