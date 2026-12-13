<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\LegalCase;
use App\Models\Payment;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class EscrowService
{
    /**
     * RCI commission on paralegal service only. Lawyer fees carry no
     * percentage cut until a separate business decision is made.
     */
    private const PARALEGAL_COMMISSION_PERCENT = 20;

    public const PURPOSE_PARALEGAL_SERVICE = 'paralegal_service';

    public const PURPOSE_LAWYER_FEE = 'lawyer_fee';

    public const PURPOSE_LEGACY_SUBMISSION_FEE = 'legacy_submission_fee';

    public function __construct(
        protected XenditService $xenditService,
    ) {}

    // ──────────────────────────────────────────────────────────────
    // 1. TOP-UP  — Create Xendit Invoice for wallet top-up
    // ──────────────────────────────────────────────────────────────

    /**
     * Create a Xendit Invoice for wallet top-up.
     *
     * Flow:
     *  1. Create a pending Payment record.
     *  2. Call Xendit API to create an invoice.
     *  3. Update Payment with Xendit invoice details.
     *  4. Return the Payment (with invoice URL for the user).
     *
     * The actual wallet credit happens later when Xendit sends the
     * webhook callback (handled by XenditWebhookController).
     *
     * @param  User   $user    The user topping up
     * @param  float  $amount  Amount in IDR (must be > 0)
     * @return Payment  The pending payment record with invoice URL
     *
     * @throws RuntimeException if amount is invalid or Xendit API fails
     */
    public function topUp(User $user, float $amount): Payment
    {
        if ($amount <= 0) {
            throw new RuntimeException('Jumlah top-up harus lebih dari 0.');
        }

        if ($amount < 10000) {
            throw new RuntimeException('Jumlah top-up minimum adalah Rp 10.000.');
        }

        $amountStr = number_format($amount, 2, '.', '');

        return DB::transaction(function () use ($user, $amount, $amountStr) {

            // Ensure wallet exists
            Wallet::firstOrCreate(
                ['user_id' => $user->id],
                ['balance' => '0.00'],
            );

            // 1. Create pending payment record
            $payment = Payment::create([
                'user_id'      => $user->id,
                'payment_type' => 'topup',
                'amount'       => $amountStr,
                'currency'     => 'IDR',
                'status'       => 'pending',
            ]);

            // 2. Create Xendit Invoice
            $externalId = "TOPUP-{$payment->id}-{$user->id}";

            $invoiceData = $this->xenditService->createInvoice(
                externalId: $externalId,
                amount: $amount,
                description: "Top-up saldo RCI Wallet - Rp " . number_format($amount, 0, ',', '.'),
                payerEmail: $user->email,
            );

            // 3. Update payment with Xendit details
            $payment->update([
                'payment_gateway_ref' => $externalId,
                'xendit_invoice_id'   => $invoiceData['invoice_id'],
                'xendit_invoice_url'  => $invoiceData['invoice_url'],
                'xendit_expiry_date'  => $invoiceData['expiry_date'] ?? null,
            ]);

            return $payment->fresh();
        });
    }

    /**
     * Direct top-up (instant credit, no payment gateway).
     *
     * Kept for internal/admin use or testing scenarios where
     * instant wallet credit is needed without going through Xendit.
     *
     * @param  User   $user    The user topping up
     * @param  float  $amount  Amount in IDR (must be > 0)
     * @return WalletTransaction  The recorded deposit transaction
     *
     * @throws RuntimeException if amount is invalid
     */
    public function directTopUp(User $user, float $amount): WalletTransaction
    {
        if ($amount <= 0) {
            throw new RuntimeException('Jumlah top-up harus lebih dari 0.');
        }

        $amountStr = number_format($amount, 2, '.', '');

        return DB::transaction(function () use ($user, $amountStr) {

            // Resolve or create wallet, then lock it
            $wallet = Wallet::firstOrCreate(
                ['user_id' => $user->id],
                ['balance' => '0.00'],
            );
            $wallet = Wallet::where('id', $wallet->id)->lockForUpdate()->first();

            // Credit balance
            $wallet->credit($amountStr);

            // Record transaction
            return WalletTransaction::create([
                'wallet_id'      => $wallet->id,
                'amount'         => $amountStr,
                'type'           => 'deposit',
                'status'         => 'success',
                'description'    => "Top-up langsung sebesar Rp " . number_format((float) $amountStr, 0, ',', '.'),
            ]);
        });
    }

    // ──────────────────────────────────────────────────────────────
    // 2. LOCK FUNDS FOR CASE  — Escrow hold
    // ──────────────────────────────────────────────────────────────

    /**
     * Deduct funds from the client's wallet and hold them in escrow.
     *
     * Flow:
     *  1. Validate amount > 0.
     *  2. Resolve the payer's wallet (lock for update).
     *  3. Check sufficient balance → throw if not enough.
     *  4. Debit the amount from the wallet.
     *  5. Record an `escrow_hold` transaction with status `pending`, the
     *     payment purpose, and the beneficiary who is owed the money.
     *
     * The case status is left to the caller: a hold is a funds operation, not
     * a lifecycle transition.
     *
     * @param  LegalCase  $case         The case being funded
     * @param  float      $amount       Amount to lock in escrow (IDR)
     * @param  User|null  $payer        Who pays; defaults to the case client
     * @param  string     $purpose      Which obligation this hold covers
     * @param  User|null  $beneficiary  Who is owed; defaults to the case expert
     * @return WalletTransaction        The escrow_hold transaction record
     *
     * @throws RuntimeException if balance insufficient or amount invalid
     */
    public function lockFundsForCase(
        LegalCase $case,
        float $amount,
        ?User $payer = null,
        string $purpose = self::PURPOSE_PARALEGAL_SERVICE,
        ?User $beneficiary = null,
    ): WalletTransaction {
        if ($amount <= 0) {
            throw new RuntimeException('Jumlah escrow harus lebih dari 0.');
        }

        $amountStr = number_format($amount, 2, '.', '');

        // Use the custom payer if provided, otherwise default to the case's client
        // Eager load client to avoid N+1 lazy loading
        if (! $payer && ! $case->relationLoaded('client')) {
            $case->load('client');
        }
        $actualPayer = $payer ?? $case->client;

        if (! $actualPayer) {
            throw new RuntimeException('Kasus ini belum memiliki pembayar (client/agen) yang valid.');
        }

        return DB::transaction(function () use ($actualPayer, $case, $amountStr, $payer, $purpose, $beneficiary) {

            // Lock the payer's wallet
            $wallet = Wallet::where('user_id', $actualPayer->id)
                ->lockForUpdate()
                ->first();

            if (! $wallet) {
                throw new RuntimeException(
                    "User {$actualPayer->name} belum memiliki wallet. Silakan top-up terlebih dahulu."
                );
            }

            // Check balance (throws RuntimeException via Wallet::debit if insufficient)
            if (bccomp($wallet->balance, $amountStr, 2) < 0) {
                throw new RuntimeException(
                    "Saldo tidak mencukupi. Saldo saat ini: Rp " . number_format((float) $wallet->balance, 0, ',', '.')
                    . ", dibutuhkan: Rp " . number_format((float) $amountStr, 0, ',', '.') . "."
                );
            }

            // Debit from payer wallet
            $wallet->debit($amountStr);

            $payerLabel = $payer ? "COD Agen: {$payer->name}" : "Client";

            // Record escrow_hold transaction (pending until the case settles)
            $transaction = WalletTransaction::create([
                'wallet_id'      => $wallet->id,
                'amount'         => $amountStr,
                'type'           => 'escrow_hold',
                'purpose'        => $purpose,
                'beneficiary_id' => $beneficiary?->id ?? $case->expert_id,
                'reference_id'   => $case->id,
                'reference_type' => LegalCase::class,
                'status'         => 'pending',
                'description'    => "Escrow hold ({$payerLabel}) untuk kasus #{$case->case_number} sebesar Rp "
                                  . number_format((float) $amountStr, 0, ',', '.'),
            ]);

            return $transaction;
        });
    }

    // ──────────────────────────────────────────────────────────────
    // 3. RELEASE FUNDS  — Pay expert + platform fee
    // ──────────────────────────────────────────────────────────────

    /**
     * Release every pending escrow hold for a completed case.
     *
     * Each hold is settled by its own purpose:
     *  - paralegal_service → 80% to the beneficiary, 20% RCI commission
     *  - lawyer_fee        → 100% to the beneficiary, no percentage cut
     *  - legacy holds      → returned to the payer (never a service fee)
     *
     * The case row is locked first so two confirmations cannot release the
     * same holds twice.
     *
     * @throws RuntimeException if validation fails
     */
    public function releaseFunds(LegalCase $case): void
    {
        DB::transaction(function () use ($case) {
            $lockedCase = LegalCase::whereKey($case->getKey())->lockForUpdate()->firstOrFail();

            if ($lockedCase->status !== 'completed') {
                throw new RuntimeException(
                    "Dana hanya bisa dicairkan untuk kasus berstatus 'completed'. Status saat ini: {$lockedCase->status}"
                );
            }

            $holds = WalletTransaction::where('type', 'escrow_hold')
                ->where('status', 'pending')
                ->where('reference_type', LegalCase::class)
                ->where('reference_id', $lockedCase->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($holds->isEmpty()) {
                // Nothing was ever locked (free case), so there is nothing to
                // disburse; completion is still valid.
                return;
            }

            $platformWallet = null;

            foreach ($holds as $hold) {
                if ($hold->purpose === null || $hold->purpose === self::PURPOSE_LEGACY_SUBMISSION_FEE) {
                    $this->refundHold(
                        $hold,
                        "Pengembalian biaya pengajuan lama untuk kasus #{$lockedCase->case_number} sebesar Rp "
                        . number_format((float) $hold->amount, 0, ',', '.'),
                    );

                    continue;
                }

                $beneficiary = $hold->beneficiary_id
                    ? User::find($hold->beneficiary_id)
                    : $lockedCase->expert;

                if (! $beneficiary) {
                    throw new RuntimeException(
                        "Penerima dana escrow untuk kasus #{$lockedCase->case_number} tidak ditemukan."
                    );
                }

                $total = (string) $hold->amount;
                $commission = $hold->purpose === self::PURPOSE_PARALEGAL_SERVICE
                    ? bcdiv(bcmul($total, (string) self::PARALEGAL_COMMISSION_PERCENT, 2), '100', 2)
                    : '0.00';
                $payout = bcsub($total, $commission, 2);

                $beneficiaryWallet = $this->lockWallet($beneficiary);
                $beneficiaryWallet->credit($payout);

                WalletTransaction::create([
                    'wallet_id'      => $beneficiaryWallet->id,
                    'amount'         => $payout,
                    'type'           => 'payment_release',
                    'purpose'        => $hold->purpose,
                    'beneficiary_id' => $beneficiary->id,
                    'reference_id'   => $lockedCase->id,
                    'reference_type' => LegalCase::class,
                    'status'         => 'success',
                    'description'    => "Pencairan {$hold->purpose} kasus #{$lockedCase->case_number} (Rp "
                                      . number_format((float) $payout, 0, ',', '.') . ")",
                ]);

                if (bccomp($commission, '0.00', 2) > 0) {
                    $platformWallet ??= $this->platformWallet();
                    $platformWallet->credit($commission);

                    WalletTransaction::create([
                        'wallet_id'      => $platformWallet->id,
                        'amount'         => $commission,
                        'type'           => 'admin_fee',
                        'purpose'        => $hold->purpose,
                        'reference_id'   => $lockedCase->id,
                        'reference_type' => LegalCase::class,
                        'status'         => 'success',
                        'description'    => "Komisi RCI 20% atas jasa paralegal kasus #{$lockedCase->case_number} (Rp "
                                          . number_format((float) $commission, 0, ',', '.') . ")",
                    ]);
                }

                $hold->update(['status' => 'success']);
            }
        });
    }

    /**
     * Return a pending hold to the wallet it came from.
     */
    private function refundHold(WalletTransaction $hold, string $description): void
    {
        $wallet = $this->lockWalletById($hold->wallet_id);
        $wallet->credit($hold->amount);

        WalletTransaction::create([
            'wallet_id'      => $wallet->id,
            'amount'         => $hold->amount,
            'type'           => 'refund',
            'purpose'        => $hold->purpose,
            'reference_id'   => $hold->reference_id,
            'reference_type' => $hold->reference_type,
            'status'         => 'success',
            'description'    => $description,
        ]);

        // shortcut: refunded holds reuse 'failed' because the status enum has no 'refunded'; add one when reporting must separate them.
        $hold->update(['status' => 'failed']);
    }

    private function lockWallet(User $user): Wallet
    {
        Wallet::firstOrCreate(['user_id' => $user->id], ['balance' => '0.00']);

        return $this->lockWalletById(
            Wallet::where('user_id', $user->id)->value('id')
        );
    }

    private function lockWalletById(int $walletId): Wallet
    {
        return Wallet::where('id', $walletId)->lockForUpdate()->firstOrFail();
    }

    /**
     * Platform revenue wallet: the first admin account. Resolved lazily so a
     * lawyer-only release never depends on an admin wallet existing.
     */
    private function platformWallet(): Wallet
    {
        $admin = User::where('role', 'admin')->orderBy('id')->first();

        if (! $admin) {
            throw new RuntimeException('Akun admin penerima pendapatan platform belum tersedia.');
        }

        return $this->lockWallet($admin);
    }

    // ──────────────────────────────────────────────────────────────
    // 5. REFUND ESCROW — Kembalikan dana ke pembayar jika kasus batal
    // ──────────────────────────────────────────────────────────────

    /**
     * Mengembalikan dana escrow yang tertahan (pending) ke wallet asal.
     * Dipanggil otomatis ketika status kasus menjadi 'cancelled'.
     *
     * @param LegalCase $case
     * @return void
     */
    public function refundEscrow(LegalCase $case): void
    {
        DB::transaction(function () use ($case) {
            $holds = WalletTransaction::where('type', 'escrow_hold')
                ->where('status', 'pending')
                ->where('reference_type', LegalCase::class)
                ->where('reference_id', $case->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($holds as $hold) {
                $this->refundHold(
                    $hold,
                    "Refund jaminan (kasus dibatalkan) untuk kasus #{$case->case_number} sebesar Rp "
                    . number_format((float) $hold->amount, 0, ',', '.'),
                );
            }
        });
    }
}