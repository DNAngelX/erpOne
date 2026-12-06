<?php

namespace App\Modules\SettingsBoards\Models;

use App\Foundation\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

final class BoardColumn extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'settings_board_columns';

    protected $fillable = ['board_id', 'name'];
}
