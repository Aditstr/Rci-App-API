<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AuditEvent;
use App\Models\LegalCase;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class DisputeService
{
    public const RESOLUTION_RELEASE = 'release_to_expert';

    public const RESOLUTION_REFUND = 'refund_to_client';

    public function __construct(
        protected EscrowService $escrowService,
    ) {}

    /**
     * Settle a disputed case. Status, funds, and audit row commit together,
     * so a failed payout leaves the case in dispute for a retry.
     *
     * @throws RuntimeException when the case is not in dispute or the resolution is unknown
     */
    public function resolve(LegalCase $case, User $admin, string $resolution, string $note): LegalCase
    {
        if (! in_array($resolution, [self::RESOLUTION_RELEASE, self::RESOLUTION_REFUND], true)) {
            throw new RuntimeException('Jenis penyelesaian dispute tidak dikenal.');
        }

        return DB::transaction(function () use ($case, $admin, $resolution, $note) {
            $locked = LegalCase::whereKey($case->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'dispute') {
                throw new RuntimeException("Kasus tidak sedang dalam sengketa. Status saat ini: {$locked->status}");
            }

            if ($resolution === self::RESOLUTION_RELEASE) {
                $locked->update([
                    'status' => 'completed',
                    'completed_at' => now(),
                ]);

                $this->escrowService->releaseFunds($locked);
            } else {
                // The model observer refunds every pending hold on this transition.
                $locked->update([
                    'status' => 'cancelled',
                    'cancellation_reason' => 'Sengketa diselesaikan admin: '.$note,
                ]);
            }

            AuditEvent::create([
                'subject_type' => LegalCase::class,
                'subject_id' => $locked->id,
                'actor_id' => $admin->id,
                'action' => 'dispute.resolved',
                'reason_code' => $resolution,
                'before' => ['status' => 'dispute'],
                'after' => [
                    'status' => $locked->status,
                    'admin_note' => $note,
                ],
            ]);

            return $locked->refresh();
        });
    }
}
