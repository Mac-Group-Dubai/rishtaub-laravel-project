<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Requests\ChatReportRequest;
use App\Http\Resources\ChatReportResource;
use App\Models\ChatReport;
use App\Models\Message;
use App\Support\Chat;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;

class ChatReportController extends Controller
{
    use ApiHelpers;

    // GET /api/v1/chat-reports   (only the reports I made, like the live RLS)
    public function index(Request $request): AnonymousResourceCollection
    {
        $page = ChatReport::query()
            ->where('reporter_id', $request->user()->id)
            ->orderByDesc('created_at')
            ->paginate($this->perPage($request, 50));

        return ChatReportResource::collection($page);
    }

    // POST /api/v1/chat-reports
    public function store(ChatReportRequest $request): JsonResponse
    {
        $me = $request->user()->id;
        $data = $request->validated();

        $conversation = Chat::myConversation($data['conversation_id'], $me);

        if (Chat::peerId($conversation, $me) !== $data['reported_user_id']) {
            throw ValidationException::withMessages([
                'reported_user_id' => 'You can only report the other member of this conversation.',
            ]);
        }

        if (! empty($data['message_id'])) {
            $belongs = Message::withTrashed()
                ->where('id', $data['message_id'])
                ->where('conversation_id', $conversation->id)
                ->exists();

            if (! $belongs) {
                throw ValidationException::withMessages([
                    'message_id' => 'That message was not found in this conversation.',
                ]);
            }
        }

        $report = new ChatReport();
        $report->fill([
            'reporter_id' => $me,
            'reported_user_id' => $data['reported_user_id'],
            'conversation_id' => $conversation->id,
            'message_id' => $data['message_id'] ?? null,
            'reason' => $data['reason'],
        ])->save();

        return (new ChatReportResource($report->refresh()))->response()->setStatusCode(201);
    }
}
