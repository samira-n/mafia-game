<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MafiaMeeting extends Model
{
    protected $fillable = [
        'game_id',
        'round',
        'status',
        'started_at',
        'deadline_at',
        'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'round' => 'integer',
            'started_at' => 'datetime',
            'deadline_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }

    public function proposals(): HasMany
    {
        return $this->hasMany(MafiaProposal::class, 'meeting_id');
    }
}