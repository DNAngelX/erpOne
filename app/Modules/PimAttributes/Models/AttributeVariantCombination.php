<?php

namespace App\Modules\PimAttributes\Models;

use App\Foundation\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

final class AttributeVariantCombination extends Model
{
    use BelongsToTenant, HasUlids;

    public $timestamps = false;

    protected $fillable = ['family_key', 'family_hash', 'selection_hash', 'value_ids'];

    protected $casts = ['value_ids' => 'array'];
}
