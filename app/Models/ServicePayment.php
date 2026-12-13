<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ServicePayment extends Model
{
    use HasFactory;

    protected $fillable = [
        'service_engagement_id',
        'case_id',
        'payer_id',
        'payer_name',
        'payer_relationship',
        'payee_id',
        'amount',
        'currency',
        'payee_bank_name',
        'payee_account_number',
        'payee_account_holder',
        'status',
        'confirmed_by',
        'confirmed_at',
        'confirmation_note',
    ];

    /**
     * The account number is only readable server-side. Never serialize it.
     */
    protected $hidden = [
        'payee_account_number',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'confirmed_at' => 'datetime',
        ];
    }

    public function engagement(): BelongsTo
    {
        return $this->belongsTo(ServiceEngagement::class, 'service_engagement_id');
    }

    public function case(): BelongsTo
    {
        return $this->belongsTo(LegalCase::class, 'case_id');
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'payer_id');
    }

    public function payee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'payee_id');
    }

    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function proofs(): HasMany
    {
        return $this->hasMany(PaymentProof::class, 'service_payment_id');
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(PaymentRefund::class, 'service_payment_id');
    }

    public function commissionItem(): HasOne
    {
        return $this->hasOne(CommissionItem::class, 'service_payment_id');
    }
}
