<?php

namespace App\Modules\SettingsUnits\Models;

use App\Foundation\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class Unit extends Model
{
    use BelongsToTenant, HasUlids;

    public $timestamps = false;

    protected $fillable = ['source_hash', 'source_id', 'iso_code', 'retained_positions'];

    /** @return HasMany<UnitName, $this> */
    public function names(): HasMany
    {
        return $this->hasMany(UnitName::class)->orderBy('language')->orderBy('id');
    }
}
