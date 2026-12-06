<?php

namespace App\Modules\PimAttributes\Models;

use App\Foundation\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class AttributeDefinition extends Model
{
    use BelongsToTenant, HasUlids;

    public $timestamps = false;

    protected $fillable = [
        'source_hash',
        'source_id',
        'backend_name',
        'position',
        'amazon_attribute',
        'fruugo_attribute',
        'la_redoute_attribute',
        'type_of_selection_in_online_store',
        'retained_positions',
    ];

    protected $casts = ['position' => 'integer'];

    /** @return HasMany<AttributeValue, $this> */
    public function values(): HasMany
    {
        return $this->hasMany(AttributeValue::class, 'attribute_id')->orderBy('position')->orderBy('id');
    }

    /** @return HasMany<AttributeTranslation, $this> */
    public function names(): HasMany
    {
        return $this->hasMany(AttributeTranslation::class, 'attribute_id')->orderBy('language')->orderBy('id');
    }
}
