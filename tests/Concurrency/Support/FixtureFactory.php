<?php

declare(strict_types=1);

namespace Tests\Concurrency\Support;

use App\Models\ConsultationAssignment;
use App\Models\ConsultationHonorarium;
use App\Models\ExpertProfile;
use App\Models\LegalCase;
use App\Models\Subscription;
use App\Models\User;
use App\Support\ConsultationConsent;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Builds the smallest fixture each scenario needs and records every ID.
 *
 * LegalCaseFactory is deliberately not used: it does not set any of the
 * consultation columns and generates public_ref nowhere.
 */
final class FixtureFactory
{
    public function __construct(
        private readonly Manifest $manifest,
        private readonly string $runId,
    ) {}

    /**
     * @return array{case: LegalCase, actors: array<string, User>}
     */
    public function build(string $fixture): array
    {
        return match ($fixture) {
            'queued' => $this->queued(),
            'assigned' => $this->acceptedConsultation(LegalCase::CONSULTATION_ASSIGNED),
            'in_progress' => $this->acceptedConsultation(LegalCase::CONSULTATION_IN_PROGRESS),
            default => throw new RuntimeException("Fixture tidak dikenal: {$fixture}"),
        };
    }

    /**
     * @return array{case: LegalCase, actors: array<string, User>}
     */
    private function queued(): array
    {
        $client = $this->client('client');
        $paralegalA = $this->paralegal('paralegal-a');
        $paralegalB = $this->paralegal('paralegal-b');
        $case = $this->consultationCase($client, LegalCase::CONSULTATION_QUEUED);

        return [
            'case' => $case,
            'actors' => [
                'client' => $client,
                'paralegal_a' => $paralegalA,
                'paralegal_b' => $paralegalB,
            ],
        ];
    }

    /**
     * @return array{case: LegalCase, actors: array<string, User>}
     */
    private function acceptedConsultation(string $status): array
    {
        $client = $this->client('client');
        $paralegal = $this->paralegal('paralegal-a');
        $case = $this->consultationCase($client, $status);
        $assignment = $this->assignment($case, $paralegal);
        $this->honorarium($case, $paralegal, $assignment);

        return [
            'case' => $case,
            'actors' => [
                'client' => $client,
                'paralegal_a' => $paralegal,
            ],
        ];
    }

    private function client(string $label): User
    {
        $user = User::create([
            'name' => "Concurrency {$label} {$this->runId}",
            'email' => $this->email($label),
            'password' => Str::random(40),
            'role' => 'client',
            'email_verified_at' => now(),
            'is_verified' => true,
            'is_active' => true,
        ]);

        $this->record('users', $user->id);

        $subscription = Subscription::create([
            'user_id' => $user->id,
            'plan_name' => 'pro',
            'price' => 250000,
            'currency' => 'IDR',
            'status' => 'active',
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addDay(),
        ]);

        $this->record('subscriptions', $subscription->id);

        return $user;
    }

    private function paralegal(string $label): User
    {
        $user = User::create([
            'name' => "Concurrency {$label} {$this->runId}",
            'email' => $this->email($label),
            'password' => Str::random(40),
            'role' => 'paralegal',
            'email_verified_at' => now(),
            'is_verified' => true,
            'is_active' => true,
        ]);

        $this->record('users', $user->id);

        $profile = ExpertProfile::create([
            'user_id' => $user->id,
            'license_number' => 'CONC-'.strtoupper($this->slug($this->runId)).'-'.$label,
            'specialization_tags' => ['general'],
            'experience_years' => 1,
            'bio' => 'Fixture concurrency harness.',
            'is_verified' => true,
            'verification_status' => 'approved',
            'verified_at' => now(),
        ]);

        $this->record('expert_profiles', $profile->id);

        return $user;
    }

    private function consultationCase(User $client, string $consultationStatus): LegalCase
    {
        $case = new LegalCase([
            'case_number' => LegalCase::generateCaseNumber(),
            'client_id' => $client->id,
            'title' => '['.$this->marker().'] '.$consultationStatus,
            'description' => 'Fixture concurrency harness.',
            'category' => 'general',
            'status' => 'submitted',
            'submitted_at' => now(),
            'is_marketplace' => false,
        ]);

        $case->forceFill([
            'public_ref' => (string) Str::uuid(),
            'payment_mode' => 'direct',
            'consultation_status' => $consultationStatus,
            'consultation_started_at' => $consultationStatus === LegalCase::CONSULTATION_IN_PROGRESS ? now() : null,
            'consultation_consent_at' => now(),
            'consultation_consent_version' => ConsultationConsent::VERSION,
        ])->save();

        $this->record('cases', $case->id);
        $this->manifest->setMeta('case', [
            'id' => $case->id,
            'public_ref' => $case->public_ref,
            'case_number' => $case->case_number,
            'marker' => $this->marker(),
        ]);
        $this->manifest->save();

        return $case;
    }

    private function assignment(LegalCase $case, User $paralegal): ConsultationAssignment
    {
        $assignment = ConsultationAssignment::create([
            'case_id' => $case->id,
            'paralegal_id' => $paralegal->id,
            'active_case_id' => $case->id,
            'status' => 'active',
            'assigned_at' => now(),
            'accepted_via' => 'fixture',
        ]);

        $this->record('consultation_assignments', $assignment->id);

        return $assignment;
    }

    private function honorarium(
        LegalCase $case,
        User $paralegal,
        ConsultationAssignment $assignment,
    ): void {
        $honorarium = ConsultationHonorarium::create([
            'consultation_assignment_id' => $assignment->id,
            'case_id' => $case->id,
            'paralegal_id' => $paralegal->id,
            'period' => null,
            'amount' => null,
            'status' => 'pending_amount',
            'funding_source' => 'membership',
        ]);

        $this->record('consultation_honoraria', $honorarium->id);
    }

    private function record(string $bucket, int|string $id): void
    {
        $this->manifest->add($bucket, $id);
        $this->manifest->save();
    }

    private function email(string $label): string
    {
        return strtolower("conc-{$label}-{$this->runId}@example.invalid");
    }

    private function marker(): string
    {
        return 'CONCURRENCY-'.$this->runId;
    }

    private function slug(string $value): string
    {
        return (string) preg_replace('/[^A-Za-z0-9_]+/', '_', $value);
    }
}
