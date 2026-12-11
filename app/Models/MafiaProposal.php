<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MafiaProposal extends Model
{
    protected $fillable = [
        'meeting_id',
        'proposer_id',
        'target_id',
        'proposal_type',
        'status',
    ];

    public function meeting(): BelongsTo
    {
        return $this->belongsTo(MafiaMeeting::class, 'meeting_id');
    }

    public function proposer(): BelongsTo
    {
        return $this->belongsTo(GamePlayer::class, 'proposer_id');
    }

    public function target(): BelongsTo
    {
        return $this->belongsTo(GamePlayer::class, 'target_id');
    }

    public function responses(): HasMany
    {
        return $this->hasMany(MafiaProposalResponse::class, 'proposal_id');
    }
}