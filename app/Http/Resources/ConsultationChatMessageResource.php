<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Consultation chat payload. Attachments stay empty until R3 document review.
 */
class ConsultationChatMessageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'message' => $this->message,
            'attachments' => [],
            'is_read' => $this->is_read,
            'read_at' => $this->read_at,
            'created_at' => $this->created_at,
            'is_mine' => $request->user()?->id === $this->sender_id,
            'sender' => new ConsultationChatSenderResource($this->whenLoaded('sender')),
            'reported_by_me' => $this->whenLoaded(
                'complianceFlags',
                fn (): bool => $this->complianceFlags->isNotEmpty(),
            ),
            'can_report' => (bool) (
                $request->user()?->isClient()
                && $this->relationLoaded('sender')
                && $this->sender?->isExpert()
                && $request->user()->id !== $this->sender_id
            ),
        ];
    }
}
