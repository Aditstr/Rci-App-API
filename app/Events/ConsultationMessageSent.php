<?php

namespace App\Events;

use App\Models\ChatMessage;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ConsultationMessageSent implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public ChatMessage $message,
        public string $publicRef,
    ) {}

    /**
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('consultation.'.$this->publicRef),
        ];
    }

    /**
     * Minimal payload: no case id, sender id, or account data.
     */
    public function broadcastWith(): array
    {
        return [
            'id' => $this->message->id,
            'sender_name' => $this->message->sender->name ?? 'Unknown',
            'sender_role' => $this->message->sender->role ?? null,
            'message' => $this->message->message,
            'attachments' => [],
            'created_at' => $this->message->created_at->toIso8601String(),
        ];
    }
}
