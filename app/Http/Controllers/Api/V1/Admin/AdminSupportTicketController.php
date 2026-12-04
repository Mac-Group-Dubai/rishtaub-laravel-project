<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Requests\AdminSupportTicketRequest;
use App\Http\Resources\SupportTicketResource;
use App\Models\SupportTicket;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class AdminSupportTicketController extends Controller
{
    use ApiHelpers;

    // GET /api/v1/admin/support-tickets?status=&priority=&user_id=&q=
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = SupportTicket::query()->with('user')->orderByDesc('created_at');

        foreach (['status', 'priority', 'user_id'] as $field) {
            if ($value = $request->query($field)) {
                $query->where($field, (string) $value);
            }
        }

        if ($q = $request->query('q')) {
            $like = $this->like((string) $q);
            $query->where(fn ($w) => $w->where('subject', 'like', $like)->orWhere('message', 'like', $like));
        }

        return SupportTicketResource::collection($query->paginate($this->perPage($request, 20)));
    }

    public function show(string $ticket): SupportTicketResource
    {
        return new SupportTicketResource(SupportTicket::with('user')->findOrFail($ticket));
    }

    // PUT/PATCH /api/v1/admin/support-tickets/{id}   body: status, priority, subject, message
    public function update(AdminSupportTicketRequest $request, string $ticket): SupportTicketResource
    {
        $model = SupportTicket::findOrFail($ticket);
        $old = $model->toArray();

        $model->fill($request->validated())->save();
        $model->refresh()->load('user');

        Audit::log($request, 'support_ticket.update', 'support_tickets', $model->id, $old, $model->toArray());

        return new SupportTicketResource($model);
    }

    public function destroy(Request $request, string $ticket): JsonResponse
    {
        $model = SupportTicket::findOrFail($ticket);
        $old = $model->toArray();
        $model->delete();

        Audit::log($request, 'support_ticket.delete', 'support_tickets', $ticket, $old, null);

        return response()->json(null, 204);
    }
}
