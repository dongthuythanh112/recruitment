<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class JobRecommendation extends Model
{
    public const STATUS_SUGGESTED = 'suggested';

    protected $fillable = [
        'candidate_id',
        'job_id',
        'match_score',
        'match_reason',
        'status',
        'recommended_at',
    ];

    protected function casts(): array
    {
        return [
            'match_score' => 'float',
            'recommended_at' => 'datetime',
        ];
    }

    public function candidate(): BelongsTo
    {
        return $this->belongsTo(CandidateProfile::class, 'candidate_id');
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(Job::class, 'job_id');
    }
}
