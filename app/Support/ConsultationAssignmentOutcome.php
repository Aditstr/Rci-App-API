<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\ConsultationAssignment;
use App\Models\LegalCase;

/**
 * Outcome of an accept or release operation.
 *
 * The membership-expired case is returned instead of thrown so its
 * cancellation and audit row commit before the controller replies 409.
 */
final class ConsultationAssignmentOutcome
{
    public const ASSIGNED = 'assigned';

    public const MEMBERSHIP_EXPIRED = 'membership_expired';

    public const RELEASED = 'released';

    public function __construct(
        public readonly string $status,
        public readonly LegalCase $case,
        public readonly ?ConsultationAssignment $assignment = null,
    ) {}
}
