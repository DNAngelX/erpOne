<?php

namespace App\Modules\PimProperties\Models;

use App\Foundation\Tenancy\BelongsToTenant;
use App\Modules\PimProperties\Domain\PropertySourceTable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

final class RetainedPropertyRow extends Model
{
    use BelongsToTenant, HasUlids;

    public $timestamps = false;

    protected $fillable = ['source_table', 'installation', 'snapshot', 'row_position', 'payload'];

    protected $casts = ['source_table' => PropertySourceTable::class, 'row_position' => 'integer'];
}
