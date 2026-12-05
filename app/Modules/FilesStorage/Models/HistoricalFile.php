<?php

namespace App\Modules\FilesStorage\Models;

use App\Foundation\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

final class HistoricalFile extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $fillable = ['positions', 'expected_sha256'];

    protected function casts(): array
    {
        return ['positions' => 'array'];
    }
}
