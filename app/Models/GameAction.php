<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GameAction extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'game_id',
        'actor_id',
        'target_id',
        'action_type',
        'round',
        'created_at',
        'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'round' => 'integer',
            'created_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(
            GamePlayer::class,
            'actor_id'
        );
    }

    public function target(): BelongsTo
    {
        return $this->belongsTo(
            GamePlayer::class,
            'target_id'
        );
    }
}