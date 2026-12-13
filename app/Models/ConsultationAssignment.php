<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ConsultationAssignment extends Model
{
    use HasFactory;

    protected $fillable = [
        'case_id',
        'paralegal_id',
        'active_case_id',
        'status',
        'assigned_at',
        'released_at',
        'release_reason',
        'accepted_via',
    ];

    protected function casts(): array
    {
        return [
            'assigned_at' => 'datetime',
            'released_at' => 'datetime',
        ];
    }

    public function case(): BelongsTo
    {
        return $this->belongsTo(LegalCase::class, 'case_id');
    }

    /**
     * The case this assignment currently holds, cleared when it is released.
     */
    public function activeCase(): BelongsTo
    {
        return $this->belongsTo(LegalCase::class, 'active_case_id');
    }

    public function paralegal(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paralegal_id');
    }

    public function honorarium(): HasOne
    {
        return $this->hasOne(ConsultationHonorarium::class, 'consultation_assignment_id');
    }
}
