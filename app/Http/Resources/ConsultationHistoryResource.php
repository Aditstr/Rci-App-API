<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * History payload for an assignment. No description, documents, chat,
 * account, or financial data.
 */
class ConsultationHistoryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'public_ref' => $this->case->public_ref,
            'case_id' => $this->case_id,
            'title' => $this->case->title,
            'category' => $this->case->category,
            'consultation_status' => $this->case->consultation_status,
            'assigned_at' => $this->assigned_at,
            'consultation_completed_at' => $this->case->consultation_completed_at,
            'client' => [
                'name' => $this->case->client?->name,
            ],
            'permissions' => [
                'can_release' => $this->status === 'active',
            ],
        ];
    }
}
