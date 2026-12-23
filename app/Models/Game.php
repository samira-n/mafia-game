<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Game extends Model
{
    protected $fillable = [
        'room_id',
        'status',
        'phase',
        'night_step',
        'round',
        'winner',
        'started_at',
        'finished_at',
        'phase_started_at',
        'transition_started_at',
        'paused_at',
        'remaining_seconds',
    ];

    protected function casts(): array
    {
        return [
            'round' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'phase_started_at' => 'datetime',
            'transition_started_at' => 'datetime',
            'paused_at' => 'datetime',
            'remaining_seconds' => 'integer',
        ];
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    public function players(): HasMany
    {
        return $this->hasMany(GamePlayer::class);
    }

    public function actions(): HasMany
    {
        return $this->hasMany(GameAction::class);
    }

    public function votes(): HasMany
    {
        return $this->hasMany(Vote::class);
    }

    public function mafiaMeetings(): HasMany
    {
        return $this->hasMany(MafiaMeeting::class);
    }
}
