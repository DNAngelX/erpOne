<?php

namespace App\Modules\SettingsBoards\Models;

use App\Foundation\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

final class Board extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'settings_boards';

    protected $fillable = ['name', 'creator_id'];

    protected function casts(): array
    {
        return ['creator_id' => 'integer'];
    }
}
