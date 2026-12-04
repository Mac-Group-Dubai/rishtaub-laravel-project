<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Same shape as the live interests rows: id, sender_id, receiver_id, status, acted_at, created_at, updated_at,
 * plus the nested "sender" or "receiver" profile that the live queries joined in.
 * from_me replaces the live "fromMe" flag. A profile that is blocked is returned as null, like the live RLS did.
 */
class InterestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $admin = $request->routeIs('admin.*');

        return [
            'id' => $this->id,
            'sender_id' => $this->sender_id,
            'receiver_id' => $this->receiver_id,
            'status' => $this->status,
            'acted_at' => $this->acted_at,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'from_me' => $this->sender_id === $request->user()?->id,
            'sender' => $this->whenLoaded('sender', fn () => $this->shape($this->sender, $admin)),
            'receiver' => $this->whenLoaded('receiver', fn () => $this->shape($this->receiver, $admin)),
        ];
    }

    private function shape($profile, bool $admin)
    {
        if (! $profile) {
            return null;
        }

        if ($admin) {
            return new ProfileResource($profile);
        }

        return $profile->is_active ? new PublicProfileResource($profile) : null;
    }
}
