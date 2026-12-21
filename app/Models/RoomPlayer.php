<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RoomPlayer extends Model
{
    // Поля, которые разрешено заполнять через create() и fill()
    protected $fillable = [
        'room_id',
        'nickname',
        'token_hash',
        'is_ready',
        'is_connected',
        'is_host',
        'last_seen_at',
        'disconnected_at',
        'avatar',
    ];

    // Скрываем токен при преобразовании модели в JSON
    protected $hidden = [
        'token_hash',
    ];

    // Преобразуем значения БД в соответствующие типы PHP
    protected function casts(): array
    {
        return [
            'is_ready' => 'boolean',
            'is_connected' => 'boolean',
            'is_host' => 'boolean',
            'last_seen_at' => 'datetime',
            'disconnected_at' => 'datetime',
        ];
    }

    // Связь: игрок принадлежит одной комнате
    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    public function gamePlayers(): HasMany
    {
        return $this->hasMany(GamePlayer::class);
    }
}
