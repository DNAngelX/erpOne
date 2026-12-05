<?php

namespace App\Modules\FinanceMethods\Models;

use App\Foundation\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

final class PaymentMethodRecord extends Model
{
    use BelongsToTenant, HasUlids;

    public $timestamps = false;

    protected $fillable = ['source_installation', 'source_hash', 'source_table', 'source_key_hash', 'historical_id', 'disposition', 'retained_positions'];

    protected $hidden = ['retained_positions'];

    protected function casts(): array
    {
        return ['retained_positions' => 'encrypted'];
    }
}
