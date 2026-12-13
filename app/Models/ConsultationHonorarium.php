<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ConsultationHonorarium extends Model
{
    use HasFactory;

    protected $fillable = [
        'consultation_assignment_id',
        'case_id',
        'paralegal_id',
        'period',
        'amount',
        'currency',
        'status',
        'honorarium_invoice_id',
        'funding_source',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
        ];
    }

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(ConsultationAssignment::class, 'consultation_assignment_id');
    }

    public function case(): BelongsTo
    {
        return $this->belongsTo(LegalCase::class, 'case_id');
    }

    public function paralegal(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paralegal_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(HonorariumInvoice::class, 'honorarium_invoice_id');
    }
}
