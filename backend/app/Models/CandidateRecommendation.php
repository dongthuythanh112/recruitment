<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CandidateRecommendation extends Model
{
    public const STATUS_SUGGESTED = 'suggested';

    protected $fillable = [
        'job_id',
        'candidate_id',
        'match_score',
        'match_reason',
        'matching_details',
        'status',
        'recommended_at',
    ];

    protected function casts(): array
    {
        return [
            'match_score' => 'float',
            'matching_details' => 'array',
            'recommended_at' => 'datetime',
        ];
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(Job::class, 'job_id');
    }

    public function candidate(): BelongsTo
    {
        return $this->belongsTo(CandidateProfile::class, 'candidate_id');
    }
}
