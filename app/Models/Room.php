<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Models\Game;

class Room extends Model
{
    protected $fillable = [
        'code',
        'host_nickname',
        'host_token_hash',
        'mode',
        'status',
        'settings',
        'host_avatar',
    ];

    protected $hidden = [
        'host_token_hash',
    ];

    protected function casts(): array
    {
        return [
            'settings' => 'array',
        ];
    }

    public function players(): HasMany
    {
        return $this->hasMany(RoomPlayer::class);
    }

    public function games(): HasMany
    {
        return $this->hasMany(Game::class);
    }
}
