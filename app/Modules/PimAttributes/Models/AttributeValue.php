<?php

namespace App\Modules\PimAttributes\Models;

use App\Foundation\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class AttributeValue extends Model
{
    use BelongsToTenant, HasUlids;

    public $timestamps = false;

    protected $fillable = ['attribute_id', 'position'];

    protected $casts = ['position' => 'integer'];

    /** @return HasMany<AttributeValueTranslation, $this> */
    public function names(): HasMany
    {
        return $this->hasMany(AttributeValueTranslation::class);
    }
}
