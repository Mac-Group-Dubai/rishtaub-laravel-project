<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Requests\BlockRequest;
use App\Http\Resources\BlockResource;
use App\Models\UserBlock;
use App\Support\Chat;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;

class BlockController extends Controller
{
    use ApiHelpers;

    // GET /api/v1/blocks   (the members I blocked)
    public function index(Request $request): AnonymousResourceCollection
    {
        $page = UserBlock::query()
            ->where('blocker_id', $request->user()->id)
            ->with('blocked')
            ->orderByDesc('created_at')
            ->paginate($this->perPage($request, 50));

        return BlockResource::collection($page);
    }

    // POST /api/v1/blocks   body: { "blocked_id": "...", "conversation_id": "...", "reason": "..." }
    public function store(BlockRequest $request): JsonResponse
    {
        $me = $request->user()->id;
        $data = $request->validated();

        // Like the live chat screen: you block the other member of one of your conversations
        if (! empty($data['conversation_id'])) {
            $conversation = Chat::myConversation($data['conversation_id'], $me);

            if (Chat::peerId($conversation, $me) !== $data['blocked_id']) {
                throw ValidationException::withMessages([
                    'blocked_id' => 'You can only block the other member of this conversation.',
                ]);
            }
        }

        if (UserBlock::where('blocker_id', $me)->where('blocked_id', $data['blocked_id'])->exists()) {
            return response()->json(['message' => 'You already blocked this member.', 'code' => 'already_blocked'], 409);
        }

        $block = new UserBlock();
        $block->fill([
            'blocker_id' => $me,
            'blocked_id' => $data['blocked_id'],
            'conversation_id' => $data['conversation_id'] ?? null,
            'reason' => $data['reason'] ?? null,
        ])->save();

        $block->refresh()->load('blocked');

        return (new BlockResource($block))->response()->setStatusCode(201);
    }

    // DELETE /api/v1/blocks/{blocked_member_id}   (unblock, the live RLS allows it for the blocker)
    public function destroy(Request $request, string $blocked): JsonResponse
    {
        $deleted = UserBlock::where('blocker_id', $request->user()->id)->where('blocked_id', $blocked)->delete();

        abort_if($deleted === 0, 404);

        return response()->json(null, 204);
    }
}
