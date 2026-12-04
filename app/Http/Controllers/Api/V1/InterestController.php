<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Requests\InterestListRequest;
use App\Http\Requests\InterestRespondRequest;
use App\Http\Requests\InterestStoreRequest;
use App\Http\Resources\InterestResource;
use App\Models\Interest;
use App\Support\ProfileCompleteness;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class InterestController extends Controller
{
    use ApiHelpers;

    // GET /api/v1/interests/sent?status=pending   (interests I sent, newest first, with the receiver profile)
    public function sent(InterestListRequest $request): AnonymousResourceCollection
    {
        return $this->list($request, 'sender_id', 'receiver');
    }

    // GET /api/v1/interests/received?status=pending   (interests sent to me, with the sender profile)
    public function received(InterestListRequest $request): AnonymousResourceCollection
    {
        return $this->list($request, 'receiver_id', 'sender');
    }

    // GET /api/v1/interests/with/{profile_id}   (the interest between me and one member, or data: null)
    public function between(Request $request, string $profile): JsonResponse
    {
        $me = $request->user()->id;

        $row = Interest::query()
            ->where(fn ($q) => $q->where('sender_id', $me)->where('receiver_id', $profile))
            ->orWhere(fn ($q) => $q->where('sender_id', $profile)->where('receiver_id', $me))
            ->orderByRaw("status = 'accepted' desc")
            ->orderByDesc('created_at')
            ->first();

        return $row
            ? (new InterestResource($row))->response()
            : response()->json(['data' => null]);
    }

    // POST /api/v1/interests   body: { "receiver_id": "<profile id>" }
    public function store(InterestStoreRequest $request): JsonResponse
    {
        $me = $request->user();
        $profile = $me->profile;

        if (! $profile) {
            return response()->json(['message' => 'Only members can send interests.'], 403);
        }

        // The live rule: the sender's profile must be complete first
        $missing = ProfileCompleteness::missing($profile);
        if ($missing) {
            return response()->json([
                'message' => 'Complete your profile first. Missing: '
                    . implode(', ', array_slice($missing, 0, 3))
                    . (count($missing) > 3 ? '...' : ''),
                'code' => 'profile_incomplete',
                'missing' => $missing,
            ], 422);
        }

        $receiverId = $request->validated()['receiver_id'];

        if (Interest::where('sender_id', $me->id)->where('receiver_id', $receiverId)->exists()) {
            return response()->json([
                'message' => 'You have already sent an interest to this member.',
                'code' => 'already_sent',
            ], 409);
        }

        $interest = new Interest();
        $interest->fill([
            'sender_id' => $me->id,
            'receiver_id' => $receiverId,
            'status' => 'pending',
        ])->save();

        $interest->refresh()->load('receiver');

        return (new InterestResource($interest))
            ->additional(['message' => 'Interest sent!'])
            ->response()
            ->setStatusCode(201);
    }

    // PATCH /api/v1/interests/{id}   body: { "status": "accepted" | "rejected" }   (only the receiver, only while pending)
    public function respond(InterestRespondRequest $request, string $interest): JsonResponse|InterestResource
    {
        $row = $this->findMine($request, $interest);

        if ($row->receiver_id !== $request->user()->id) {
            return response()->json(['message' => 'Only the member who received this interest can answer it.'], 403);
        }

        if ($row->status !== 'pending') {
            return response()->json(['message' => 'This interest was already answered.'], 422);
        }

        $row->fill([
            'status' => $request->validated()['status'],
            'acted_at' => now(),
        ])->save();

        return new InterestResource($row->refresh()->load('sender'));
    }

    // DELETE /api/v1/interests/{id}   (withdraw: only the sender, only while pending, like the live My Interests page)
    public function withdraw(Request $request, string $interest): JsonResponse
    {
        $row = $this->findMine($request, $interest);

        if ($row->sender_id !== $request->user()->id) {
            return response()->json(['message' => 'Only the member who sent this interest can withdraw it.'], 403);
        }

        if ($row->status !== 'pending') {
            return response()->json(['message' => 'Only a pending interest can be withdrawn.'], 422);
        }

        $row->delete();

        return response()->json(null, 204);
    }

    private function list(Request $request, string $mine, string $with): AnonymousResourceCollection
    {
        $query = Interest::query()
            ->where($mine, $request->user()->id)
            ->with($with)
            ->orderByDesc('created_at');

        if ($status = $request->query('status')) {
            $query->where('status', (string) $status);
        }

        return InterestResource::collection($query->paginate($this->perPage($request, 50)));
    }

    // An interest I am part of (as sender or receiver), otherwise 404
    private function findMine(Request $request, string $id): Interest
    {
        $me = $request->user()->id;

        return Interest::query()
            ->where('id', $id)
            ->where(fn ($q) => $q->where('sender_id', $me)->orWhere('receiver_id', $me))
            ->firstOrFail();
    }
}
