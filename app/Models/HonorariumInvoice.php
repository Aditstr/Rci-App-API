<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HonorariumInvoice extends Model
{
    use HasFactory;

    protected $fillable = [
        'invoice_number',
        'paralegal_id',
        'period_start',
        'period_end',
        'total_amount',
        'currency',
        'status',
        'due_at',
        'paid_at',
        'proof_path',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
            'total_amount' => 'decimal:2',
            'due_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    public function paralegal(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paralegal_id');
    }

    public function honoraria(): HasMany
    {
        return $this->hasMany(ConsultationHonorarium::class, 'honorarium_invoice_id');
    }
}
