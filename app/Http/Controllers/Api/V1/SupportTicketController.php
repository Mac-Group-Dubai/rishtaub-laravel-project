<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Requests\SupportTicketRequest;
use App\Http\Resources\SupportTicketResource;
use App\Models\SupportTicket;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

// A member's own support tickets
class SupportTicketController extends Controller
{
    use ApiHelpers;

    // GET /api/v1/support-tickets?status=open
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = SupportTicket::query()->where('user_id', $request->user()->id)->orderByDesc('created_at');

        if ($status = $request->query('status')) {
            $query->where('status', (string) $status);
        }

        return SupportTicketResource::collection($query->paginate($this->perPage($request, 20)));
    }

    // POST /api/v1/support-tickets   body: { "subject": "...", "message": "..." }  (status starts as open, priority as medium)
    public function store(SupportTicketRequest $request): JsonResponse
    {
        $ticket = new SupportTicket();
        $ticket->fill([
            'user_id' => $request->user()->id,
            'subject' => $request->validated()['subject'],
            'message' => $request->validated()['message'],
            'status' => 'open',
            'priority' => 'medium',
        ])->save();

        return (new SupportTicketResource($ticket->refresh()))->response()->setStatusCode(201);
    }

    public function show(Request $request, string $ticket): SupportTicketResource
    {
        return new SupportTicketResource($this->mine($request, $ticket));
    }

    // PUT/PATCH /api/v1/support-tickets/{id}   (only while the ticket is still open)
    public function update(SupportTicketRequest $request, string $ticket): JsonResponse|SupportTicketResource
    {
        $model = $this->mine($request, $ticket);

        if ($model->status !== 'open') {
            return response()->json(['message' => 'Only an open ticket can be edited.'], 422);
        }

        $model->fill($request->validated())->save();

        return new SupportTicketResource($model->refresh());
    }

    private function mine(Request $request, string $id): SupportTicket
    {
        return SupportTicket::query()->where('user_id', $request->user()->id)->findOrFail($id);
    }
}
