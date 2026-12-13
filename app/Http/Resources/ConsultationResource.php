<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Client-facing consultation payload. Never includes account, wallet,
 * payment, escrow, or expert data.
 */
class ConsultationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'public_ref' => $this->public_ref,
            'case_id' => $this->id,
            'category' => $this->category,
            'consultation_status' => $this->consultation_status,
            'title' => $this->title,
            'description' => $this->description,
            'client' => $this->whenLoaded('client', fn () => [
                'name' => $this->client->name,
                'role' => $this->client->role,
            ]),
            // Assignments arrive in a later stage.
            'paralegal' => null,
            'consultation_consent_version' => $this->consultation_consent_version,
            'consultation_started_at' => $this->consultation_started_at,
            'consultation_completed_at' => $this->consultation_completed_at,
            'created_at' => $this->created_at,
        ];
    }
}
