<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * One small event for everything realtime: a private channel name, an event name and a payload.
 * It is sent at once (no queue worker needed).
 */
class RealtimeEvent implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(
        public string $channel,
        public string $name,
        public array $payload = [],
    ) {
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel($this->channel)];
    }

    public function broadcastAs(): string
    {
        return $this->name;
    }

    public function broadcastWith(): array
    {
        return $this->payload;
    }
}
