<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Resources\AdminConversationResource;
use App\Http\Resources\MessageResource;
use App\Models\Conversation;
use App\Models\Message;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class AdminChatController extends Controller
{
    use ApiHelpers;

    // GET /api/v1/admin/conversations?user_id=
    public function conversations(Request $request): AnonymousResourceCollection
    {
        $query = Conversation::query()->with('participants')->orderByDesc('last_message_at');

        if ($userId = $request->query('user_id')) {
            $query->whereIn('id', DB::table('conversation_participants')->where('user_id', (string) $userId)->select('conversation_id'));
        }

        return AdminConversationResource::collection($query->paginate($this->perPage($request, 20)));
    }

    // GET /api/v1/admin/conversations/{id}/messages   (newest first, deleted messages included for moderation)
    public function messages(Request $request, string $conversation): AnonymousResourceCollection
    {
        Conversation::findOrFail($conversation);

        $page = Message::withTrashed()
            ->where('conversation_id', $conversation)
            ->with('sender')
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($this->perPage($request, 50));

        return MessageResource::collection($page);
    }

    // DELETE /api/v1/admin/messages/{id}   (soft delete: members stop seeing it, the row stays for the record)
    public function destroyMessage(Request $request, string $message): JsonResponse
    {
        $model = Message::findOrFail($message);
        $old = $model->toArray();
        $model->delete();

        Audit::log($request, 'message.delete', 'messages', $message, $old, null);

        return response()->json(null, 204);
    }
}
