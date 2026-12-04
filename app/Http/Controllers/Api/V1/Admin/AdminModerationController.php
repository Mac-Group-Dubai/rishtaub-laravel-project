<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Resources\BlockResource;
use App\Http\Resources\ChatReportResource;
use App\Models\ChatReport;
use App\Models\UserBlock;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class AdminModerationController extends Controller
{
    use ApiHelpers;

    // GET /api/v1/admin/chat-reports?reporter_id=&reported_user_id=&conversation_id=
    public function reports(Request $request): AnonymousResourceCollection
    {
        $query = ChatReport::query()->with(['reporter', 'reportedUser', 'message'])->orderByDesc('created_at');

        foreach (['reporter_id', 'reported_user_id', 'conversation_id'] as $field) {
            if ($value = $request->query($field)) {
                $query->where($field, (string) $value);
            }
        }

        return ChatReportResource::collection($query->paginate($this->perPage($request, 20)));
    }

    public function showReport(string $report): ChatReportResource
    {
        return new ChatReportResource(ChatReport::with(['reporter', 'reportedUser', 'message'])->findOrFail($report));
    }

    public function destroyReport(Request $request, string $report): JsonResponse
    {
        $model = ChatReport::findOrFail($report);
        $old = $model->toArray();
        $model->delete();

        Audit::log($request, 'chat_report.delete', 'chat_reports', $report, $old, null);

        return response()->json(null, 204);
    }

    // GET /api/v1/admin/user-blocks?blocker_id=&blocked_id=
    public function blocks(Request $request): AnonymousResourceCollection
    {
        $query = UserBlock::query()->with(['blocker', 'blocked'])->orderByDesc('created_at');

        foreach (['blocker_id', 'blocked_id'] as $field) {
            if ($value = $request->query($field)) {
                $query->where($field, (string) $value);
            }
        }

        return BlockResource::collection($query->paginate($this->perPage($request, 20)));
    }

    public function destroyBlock(Request $request, string $block): JsonResponse
    {
        $model = UserBlock::findOrFail($block);
        $old = $model->toArray();
        $model->delete();

        Audit::log($request, 'user_block.delete', 'user_blocks', $block, $old, null);

        return response()->json(null, 204);
    }
}
