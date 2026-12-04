<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ConversationOpenRequest;
use App\Http\Resources\ChatPeerResource;
use App\Http\Resources\MessageResource;
use App\Http\Resources\PublicProfileResource;
use App\Models\Conversation;
use App\Models\Interest;
use App\Models\Message;
use App\Models\Profile;
use App\Models\UserBlock;
use App\Support\Chat;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class ConversationController extends Controller
{
    // GET /api/v1/chatable-members
    // Members I can start a chat with: an accepted interest (either direction), active, not blocked. Live getChatableMembers().
    public function chatableMembers(Request $request): AnonymousResourceCollection
    {
        $me = $request->user()->id;

        $peerIds = Interest::query()
            ->where('status', 'accepted')
            ->where(fn ($q) => $q->where('sender_id', $me)->orWhere('receiver_id', $me))
            ->get(['sender_id', 'receiver_id'])
            ->map(fn ($row) => $row->sender_id === $me ? $row->receiver_id : $row->sender_id)
            ->unique()
            ->values();

        $profiles = Profile::query()
            ->whereIn('id', $peerIds)
            ->where('is_active', true)
            ->get()
            ->reject(fn ($profile) => Chat::blockedBetween($me, $profile->id))
            ->values();

        return PublicProfileResource::collection($profiles);
    }

    // GET /api/v1/conversations   (live getMyConversations: my chats, newest message first)
    public function index(Request $request): AnonymousResourceCollection
    {
        $me = $request->user()->id;

        $conversations = Conversation::query()
            ->whereIn('id', DB::table('conversation_participants')->where('user_id', $me)->select('conversation_id'))
            ->get();

        if ($conversations->isEmpty()) {
            return ChatPeerResource::collection([]);
        }

        $ids = $conversations->pluck('id');
        $peerIds = DB::table('conversation_participants')
            ->whereIn('conversation_id', $ids)
            ->where('user_id', '!=', $me)
            ->pluck('user_id', 'conversation_id');
        $profiles = Profile::query()->whereIn('id', $peerIds->values())->where('is_active', true)->get()->keyBy('id');
        $reads = DB::table('message_read_states')
            ->where('user_id', $me)
            ->whereIn('conversation_id', $ids)
            ->pluck('last_read_message_id', 'conversation_id');
        $blocks = UserBlock::query()->where('blocker_id', $me)->orWhere('blocked_id', $me)->get();

        $rows = [];

        foreach ($conversations as $conversation) {
            $peerId = $peerIds->get($conversation->id);
            $peer = $peerId ? $profiles->get($peerId) : null;

            // a blocked (inactive) member is hidden, like the live RLS
            if (! $peer) {
                continue;
            }

            $last = Message::query()
                ->where('conversation_id', $conversation->id)
                ->orderByDesc('created_at')->orderByDesc('id')
                ->first();

            $unread = Message::query()
                ->where('conversation_id', $conversation->id)
                ->where('sender_id', '!=', $me);
            Chat::afterReadMarker($unread, $reads->get($conversation->id));

            $relevant = $blocks->filter(fn ($b) => $b->conversation_id === $conversation->id
                || ($b->blocker_id === $me && $b->blocked_id === $peerId)
                || ($b->blocker_id === $peerId && $b->blocked_id === $me));

            $rows[] = [
                'conversation_id' => $conversation->id,
                'peer' => $peer,
                'last_message' => $last?->body,
                'last_message_at' => $last?->created_at ?? $conversation->last_message_at,
                'unread_count' => $unread->count(),
                'is_blocked' => $relevant->isNotEmpty(),
                'blocked_by_me' => $relevant->contains(fn ($b) => $b->blocker_id === $me),
            ];
        }

        usort($rows, fn ($a, $b) => ($b['last_message_at']?->timestamp ?? 0) <=> ($a['last_message_at']?->timestamp ?? 0));

        return ChatPeerResource::collection($rows);
    }

    // POST /api/v1/conversations   body: { "user_id": "<profile id>" }
    // Live get_or_create_conversation: needs an accepted interest and no block, returns the existing chat if there is one
    public function open(ConversationOpenRequest $request): JsonResponse
    {
        $me = $request->user()->id;
        $other = $request->validated()['user_id'];

        if (! Chat::canChat($me, $other)) {
            return response()->json([
                'message' => 'Users are not eligible to chat.',
                'code' => 'not_eligible',
            ], 403);
        }

        $existing = Chat::between($me, $other);

        if ($existing) {
            return response()->json(['data' => ['conversation_id' => $existing->id]]);
        }

        $conversation = DB::transaction(function () use ($me, $other) {
            $conversation = new Conversation();
            $conversation->fill(['created_by' => $me])->save();

            DB::table('conversation_participants')->insert([
                ['conversation_id' => $conversation->id, 'user_id' => $me, 'joined_at' => now()],
                ['conversation_id' => $conversation->id, 'user_id' => $other, 'joined_at' => now()],
            ]);

            DB::table('message_read_states')->insert([
                ['conversation_id' => $conversation->id, 'user_id' => $me, 'last_read_message_id' => null, 'last_read_at' => now()],
                ['conversation_id' => $conversation->id, 'user_id' => $other, 'last_read_message_id' => null, 'last_read_at' => now()],
            ]);

            return $conversation;
        });

        return response()->json(['data' => ['conversation_id' => $conversation->id]], 201);
    }

    // GET /api/v1/messages/unread
    // What the live header bell shows: the latest 20 unread messages from other members, with the total number
    public function unreadMessages(Request $request): AnonymousResourceCollection
    {
        $me = $request->user()->id;

        $conversationIds = DB::table('conversation_participants')->where('user_id', $me)->pluck('conversation_id');

        if ($conversationIds->isEmpty()) {
            return MessageResource::collection([])->additional(['meta' => ['total_unread' => 0]]);
        }

        $reads = DB::table('message_read_states')
            ->where('user_id', $me)
            ->whereIn('conversation_id', $conversationIds)
            ->pluck('last_read_message_id', 'conversation_id');

        $query = Message::query()
            ->where('sender_id', '!=', $me)
            ->where(function ($q) use ($conversationIds, $reads) {
                foreach ($conversationIds as $conversationId) {
                    $q->orWhere(function ($w) use ($conversationId, $reads) {
                        $w->where('conversation_id', $conversationId);
                        Chat::afterReadMarker($w, $reads->get($conversationId));
                    });
                }
            });

        $total = (clone $query)->count();

        $latest = $query->with('sender')->orderByDesc('created_at')->orderByDesc('id')->limit(20)->get();

        return MessageResource::collection($latest)->additional(['meta' => ['total_unread' => $total]]);
    }
}
