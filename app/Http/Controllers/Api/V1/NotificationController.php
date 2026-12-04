<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Resources\NotificationResource;
use App\Models\AdminNotification;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class NotificationController extends Controller
{
    use ApiHelpers;

    // GET /api/v1/notifications   (announcements for everyone, for my plan, or for my gender; newest first)
    public function index(Request $request): AnonymousResourceCollection
    {
        $profile = $request->user()->profile;

        $query = AdminNotification::query()
            ->where(function ($q) use ($profile) {
                $q->where('target', 'all');

                if ($profile) {
                    $q->orWhere('target', $profile->plan ?? 'free');

                    if ($profile->gender) {
                        $q->orWhere('target', $profile->gender);
                    }
                }
            })
            ->orderByDesc('sent_at');

        return NotificationResource::collection($query->paginate($this->perPage($request, 20)));
    }
}
