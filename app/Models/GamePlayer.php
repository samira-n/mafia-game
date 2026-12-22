<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GamePlayer extends Model
{
    protected $fillable = [
        'game_id',
        'room_player_id',
        'role',
        'team',
        'is_alive',
        'eliminated_at',
        'left_at',
    ];

    protected $hidden = [
        'role',
        'team',
    ];

    protected function casts(): array
    {
        return [
            'is_alive' => 'boolean',
            'eliminated_at' => 'datetime',
            'left_at' => 'datetime',
        ];
    }

    // Позволяет получить партию, в которой участвует игрок
    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }

    public function roomPlayer(): BelongsTo
    {
        return $this->belongsTo(RoomPlayer::class);
    }

    public function votesGiven(): HasMany
    {
        return $this->hasMany(Vote::class, 'voter_id');
    }

    public function votesReceived(): HasMany
    {
        return $this->hasMany(Vote::class, 'target_id');
    }

    public function mafiaProposals(): HasMany
    {
        return $this->hasMany(MafiaProposal::class, 'proposer_id');
    }

    public function mafiaTargets(): HasMany
    {
        return $this->hasMany(MafiaProposal::class, 'target_id');
    }

    public function mafiaProposalResponses(): HasMany
    {
        return $this->hasMany(MafiaProposalResponse::class, 'game_player_id');
    }
}
