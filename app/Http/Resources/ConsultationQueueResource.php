<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Queue payload: nothing that identifies the client or the case.
 */
class ConsultationQueueResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'public_ref' => $this->public_ref,
            'category' => $this->category,
            'waiting_since' => $this->created_at,
        ];
    }
}
