<?php

namespace App\Support;

use App\Models\Conversation;
use App\Models\Interest;
use App\Models\Message;
use App\Models\UserBlock;
use Illuminate\Support\Facades\DB;

/**
 * The chat rules of the live site (can_users_chat, get_or_create_conversation, is_conversation_participant).
 */
class Chat
{
    // Live can_users_chat(): an accepted interest in either direction and no block in either direction
    public static function canChat(string $a, string $b): bool
    {
        $accepted = Interest::query()
            ->where('status', 'accepted')
            ->where(fn ($q) => $q
                ->where(fn ($w) => $w->where('sender_id', $a)->where('receiver_id', $b))
                ->orWhere(fn ($w) => $w->where('sender_id', $b)->where('receiver_id', $a)))
            ->exists();

        if (! $accepted) {
            return false;
        }

        return ! self::blockedBetween($a, $b);
    }

    public static function blockedBetween(string $a, string $b): bool
    {
        return UserBlock::query()
            ->where(fn ($q) => $q
                ->where(fn ($w) => $w->where('blocker_id', $a)->where('blocked_id', $b))
                ->orWhere(fn ($w) => $w->where('blocker_id', $b)->where('blocked_id', $a)))
            ->exists();
    }

    // A conversation I take part in, otherwise 404 (live is_conversation_participant)
    public static function myConversation(string $conversationId, string $me): Conversation
    {
        return Conversation::query()
            ->where('id', $conversationId)
            ->whereIn('id', DB::table('conversation_participants')->where('user_id', $me)->select('conversation_id'))
            ->firstOrFail();
    }

    // The other member of a 1:1 conversation
    public static function peerId(Conversation $conversation, string $me): ?string
    {
        return DB::table('conversation_participants')
            ->where('conversation_id', $conversation->id)
            ->where('user_id', '!=', $me)
            ->value('user_id');
    }

    // The existing conversation between two members, if there is one
    public static function between(string $a, string $b): ?Conversation
    {
        return Conversation::query()
            ->whereIn('id', DB::table('conversation_participants as cp1')
                ->join('conversation_participants as cp2', 'cp1.conversation_id', '=', 'cp2.conversation_id')
                ->where('cp1.user_id', $a)
                ->where('cp2.user_id', $b)
                ->select('cp1.conversation_id'))
            ->first();
    }

    // Keeps only the messages that come after the "last read" message (created_at, then id as tie breaker)
    public static function afterReadMarker($query, ?string $lastReadMessageId): void
    {
        if (! $lastReadMessageId) {
            return;
        }

        $marker = Message::withTrashed()->find($lastReadMessageId);

        if (! $marker) {
            return;
        }

        $query->where(fn ($q) => $q
            ->where('created_at', '>', $marker->created_at)
            ->orWhere(fn ($w) => $w->where('created_at', $marker->created_at)->where('id', '>', $marker->id)));
    }
}
