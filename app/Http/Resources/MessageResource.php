<?php

namespace App\Http\Resources;

use App\Support\ProfileShape;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MessageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $admin = $request->routeIs('admin.*');

        return [
            'id' => $this->id,
            'conversation_id' => $this->conversation_id,
            'sender_id' => $this->sender_id,
            'body' => $this->body,
            'created_at' => $this->created_at,
            'from_me' => $this->sender_id === $request->user()?->id,
            'sender' => $this->whenLoaded('sender', fn () => ProfileShape::for($this->sender, $admin)),
            $this->mergeWhen($admin, ['deleted_at' => $this->deleted_at]),
        ];
    }
}
