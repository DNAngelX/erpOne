<?php

namespace App\Modules\SettingsTenant\Models;

use App\Foundation\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

final class AccountingLocation extends Model
{
    use BelongsToTenant, HasUlids;

    public $timestamps = false;

    protected $fillable = ['source_installation', 'source_hash', 'source_id', 'country_source_id', 'name', 'store_id'];
}
