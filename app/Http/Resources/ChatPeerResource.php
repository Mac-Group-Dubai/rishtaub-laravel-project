<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of the live chat list (ChatPeer): the other member plus conversationId, lastMessage,
 * lastMessageAt, unreadCount, isBlocked and blockedByMe (here in snake_case).
 * unread_count is the real number of unread messages from the other member.
 */
class ChatPeerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $row = $this->resource;

        return [
            'conversation_id' => $row['conversation_id'],
            'peer' => new PublicProfileResource($row['peer']),
            'last_message' => $row['last_message'],
            'last_message_at' => $row['last_message_at'],
            'unread_count' => $row['unread_count'],
            'is_blocked' => $row['is_blocked'],
            'blocked_by_me' => $row['blocked_by_me'],
        ];
    }
}
