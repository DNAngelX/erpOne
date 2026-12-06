<?php

namespace App\Modules\ExchangeMonitoring\Models;

use App\Foundation\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

final class ArchivedMonitoringRow extends Model
{
    use BelongsToTenant, HasUlids;

    public $timestamps = false;

    protected $fillable = ['source_table', 'installation', 'snapshot', 'row_position', 'positional_payload'];

    protected $hidden = ['positional_payload'];

    protected function casts(): array
    {
        return ['positional_payload' => 'encrypted', 'row_position' => 'integer'];
    }
}
