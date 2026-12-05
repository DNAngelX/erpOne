<?php

namespace App\Modules\Identity\Models;

use App\Foundation\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

final class Role extends Model
{
    use BelongsToTenant, HasUlids;

    public $timestamps = false;
}
