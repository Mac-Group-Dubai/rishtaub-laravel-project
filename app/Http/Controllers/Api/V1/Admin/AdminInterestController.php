<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Requests\AdminInterestUpdateRequest;
use App\Http\Resources\InterestResource;
use App\Models\Interest;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class AdminInterestController extends Controller
{
    use ApiHelpers;

    // GET /api/v1/admin/interests?status=&sender_id=&receiver_id=
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = Interest::query()->with(['sender', 'receiver'])->orderByDesc('created_at');

        foreach (['status', 'sender_id', 'receiver_id'] as $field) {
            if ($value = $request->query($field)) {
                $query->where($field, (string) $value);
            }
        }

        return InterestResource::collection($query->paginate($this->perPage($request, 20)));
    }

    public function show(string $interest): InterestResource
    {
        return new InterestResource(Interest::with(['sender', 'receiver'])->findOrFail($interest));
    }

    // PATCH /api/v1/admin/interests/{id}   body: { "status": "pending|accepted|rejected|withdrawn" }
    public function update(AdminInterestUpdateRequest $request, string $interest): InterestResource
    {
        $model = Interest::findOrFail($interest);
        $old = $model->toArray();
        $status = $request->validated()['status'];

        $model->fill([
            'status' => $status,
            'acted_at' => $status === 'pending' ? null : now(),
        ])->save();

        $model->refresh()->load(['sender', 'receiver']);
        Audit::log($request, 'interest.update', 'interests', $model->id, $old, $model->toArray());

        return new InterestResource($model);
    }

    public function destroy(Request $request, string $interest): JsonResponse
    {
        $model = Interest::findOrFail($interest);
        $old = $model->toArray();
        $model->delete();

        Audit::log($request, 'interest.delete', 'interests', $interest, $old, null);

        return response()->json(null, 204);
    }
}
