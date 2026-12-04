<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Requests\NotificationRequest;
use App\Http\Resources\NotificationResource;
use App\Models\AdminNotification;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class AdminNotificationController extends Controller
{
    use ApiHelpers;

    // GET /api/v1/admin/notifications?target=
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = AdminNotification::query()->orderByDesc('sent_at');

        if ($target = $request->query('target')) {
            $query->where('target', (string) $target);
        }

        return NotificationResource::collection($query->paginate($this->perPage($request, 20)));
    }

    public function show(string $notification): NotificationResource
    {
        return new NotificationResource(AdminNotification::findOrFail($notification));
    }

    // POST /api/v1/admin/notifications   body: title, body, target (all | free | premium | male | female)
    public function store(NotificationRequest $request): JsonResponse
    {
        $model = new AdminNotification();
        $model->fill(array_merge(['target' => 'all'], $request->validated(), [
            'sent_at' => now(),
            'sent_by' => $request->user()->id,
        ]))->save();
        $model->refresh();

        Audit::log($request, 'notification.create', 'notifications', $model->id, null, $model->toArray());

        return (new NotificationResource($model))->response()->setStatusCode(201);
    }

    public function update(NotificationRequest $request, string $notification): NotificationResource
    {
        $model = AdminNotification::findOrFail($notification);
        $old = $model->toArray();

        $model->fill($request->validated())->save();

        Audit::log($request, 'notification.update', 'notifications', $model->id, $old, $model->toArray());

        return new NotificationResource($model->refresh());
    }

    public function destroy(Request $request, string $notification): JsonResponse
    {
        $model = AdminNotification::findOrFail($notification);
        $old = $model->toArray();
        $model->delete();

        Audit::log($request, 'notification.delete', 'notifications', $notification, $old, null);

        return response()->json(null, 204);
    }
}
