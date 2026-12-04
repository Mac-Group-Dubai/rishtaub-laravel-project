<?php

namespace App\Http\Resources;

use App\Support\ProfileShape;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ChatReportResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $admin = $request->routeIs('admin.*');

        return [
            'id' => $this->id,
            'reporter_id' => $this->reporter_id,
            'reported_user_id' => $this->reported_user_id,
            'conversation_id' => $this->conversation_id,
            'message_id' => $this->message_id,
            'reason' => $this->reason,
            'created_at' => $this->created_at,
            $this->mergeWhen($admin, [
                'reporter' => $this->whenLoaded('reporter', fn () => ProfileShape::for($this->reporter, true)),
                'reported' => $this->whenLoaded('reportedUser', fn () => ProfileShape::for($this->reportedUser, true)),
                'message' => $this->whenLoaded('message', fn () => $this->message ? [
                    'id' => $this->message->id,
                    'body' => $this->message->body,
                    'created_at' => $this->message->created_at,
                ] : null),
            ]),
        ];
    }
}
