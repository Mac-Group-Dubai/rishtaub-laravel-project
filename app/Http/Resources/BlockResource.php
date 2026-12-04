<?php

namespace App\Http\Resources;

use App\Support\ProfileShape;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BlockResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $admin = $request->routeIs('admin.*');

        return [
            'id' => $this->id,
            'blocker_id' => $this->blocker_id,
            'blocked_id' => $this->blocked_id,
            'conversation_id' => $this->conversation_id,
            'reason' => $this->reason,
            'created_at' => $this->created_at,
            'blocked' => $this->whenLoaded('blocked', fn () => ProfileShape::for($this->blocked, $admin)),
            'blocker' => $this->when($admin && $this->relationLoaded('blocker'), fn () => ProfileShape::for($this->blocker, true)),
        ];
    }
}
