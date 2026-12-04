<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class NotificationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'body' => $this->body,
            'sent_at' => $this->sent_at,
            $this->mergeWhen($request->routeIs('admin.*'), [
                'target' => $this->target,
                'sent_by' => $this->sent_by,
            ]),
        ];
    }
}
