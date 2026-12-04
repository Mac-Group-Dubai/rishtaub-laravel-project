<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\MarkReadRequest;
use App\Http\Requests\MessageListRequest;
use App\Http\Requests\MessageStoreRequest;
use App\Http\Resources\MessageResource;
use App\Models\Message;
use App\Models\Profile;
use App\Support\Chat;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MessageController extends Controller
{
    // GET /api/v1/conversations/{id}/messages?limit=30&before=<id or time>&after=<id>
    // Oldest first, like the live getMessages(). meta.has_more tells whether there are older messages (or newer, with "after").
    public function index(MessageListRequest $request, string $conversation): AnonymousResourceCollection
    {
        Chat::myConversation($conversation, $request->user()->id);

        $limit = (int) $request->query('limit', 30);
        $query = Message::query()->where('conversation_id', $conversation)->with('sender');

        if ($after = $request->query('after')) {
            $marker = $this->marker($conversation, $after, 'after');

            $rows = $query
                ->where(fn ($q) => $q
                    ->where('created_at', '>', $marker->created_at)
                    ->orWhere(fn ($w) => $w->where('created_at', $marker->created_at)->where('id', '>', $marker->id)))
                ->orderBy('created_at')->orderBy('id')
                ->limit($limit + 1)
                ->get();

            $hasMore = $rows->count() > $limit;
            $rows = $rows->take($limit)->values();
        } else {
            if ($before = $request->query('before')) {
                $this->applyBefore($query, $conversation, (string) $before);
            }

            $rows = $query->orderByDesc('created_at')->orderByDesc('id')->limit($limit + 1)->get();

            $hasMore = $rows->count() > $limit;
            $rows = $rows->take($limit)->reverse()->values();
        }

        return MessageResource::collection($rows)->additional(['meta' => ['limit' => $limit, 'has_more' => $hasMore]]);
    }

    // POST /api/v1/conversations/{id}/messages   body: { "body": "..." }
    public function store(MessageStoreRequest $request, string $conversation): JsonResponse
    {
        $me = $request->user()->id;
        $chat = Chat::myConversation($conversation, $me);
        $peerId = Chat::peerId($chat, $me);

        // Same as the live chat screen: no sending once the interest is gone, a block exists, or the other member is blocked
        $allowed = $peerId
            && Chat::canChat($me, $peerId)
            && Profile::where('id', $peerId)->where('is_active', true)->exists();

        if (! $allowed) {
            return response()->json([
                'message' => 'You can no longer chat with this member.',
                'code' => 'chat_not_allowed',
            ], 403);
        }

        $message = DB::transaction(function () use ($chat, $me, $request) {
            $message = new Message();
            $message->fill([
                'conversation_id' => $chat->id,
                'sender_id' => $me,
                'body' => $request->validated()['body'],
            ])->save();

            // The live site bumps the conversation so the chat list sorts by the latest message
            $chat->fill(['last_message_at' => now()])->save();

            return $message;
        });

        $message->refresh()->load('sender');

        return (new MessageResource($message))->response()->setStatusCode(201);
    }

    // POST /api/v1/conversations/{id}/read   body: { "last_message_id": "<message id>" }
    public function markRead(MarkReadRequest $request, string $conversation): JsonResponse
    {
        $me = $request->user()->id;
        Chat::myConversation($conversation, $me);

        $this->marker($conversation, $request->validated()['last_message_id'], 'last_message_id');

        DB::table('message_read_states')->updateOrInsert(
            ['conversation_id' => $conversation, 'user_id' => $me],
            ['last_read_message_id' => $request->validated()['last_message_id'], 'last_read_at' => now()]
        );

        return response()->json(null, 204);
    }

    // A message of this conversation (deleted ones count too), otherwise a 422 on that field
    private function marker(string $conversation, string $messageId, string $field): Message
    {
        $message = Message::withTrashed()->where('conversation_id', $conversation)->where('id', $messageId)->first();

        if (! $message) {
            throw ValidationException::withMessages([$field => 'That message was not found in this conversation.']);
        }

        return $message;
    }

    // "before" is a message id or a timestamp (the live site used a timestamp)
    private function applyBefore($query, string $conversation, string $before): void
    {
        if (Str::isUuid($before)) {
            $marker = $this->marker($conversation, $before, 'before');

            $query->where(fn ($q) => $q
                ->where('created_at', '<', $marker->created_at)
                ->orWhere(fn ($w) => $w->where('created_at', $marker->created_at)->where('id', '<', $marker->id)));

            return;
        }

        try {
            $time = Carbon::parse($before);
        } catch (\Throwable $e) {
            throw ValidationException::withMessages(['before' => 'Use a message id or a valid date and time.']);
        }

        $query->where('created_at', '<', $time);
    }
}
