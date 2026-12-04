<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminUserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'email' => $this->email,
            'role' => $this->role,
            'email_verified' => $this->email_verified_at !== null,
            'email_verified_at' => $this->email_verified_at,
            'created_at' => $this->created_at,
            'profile' => $this->whenLoaded('profile', fn () => $this->profile ? [
                'id' => $this->profile->id,
                'first_name' => $this->profile->first_name,
                'last_name' => $this->profile->last_name,
                'is_active' => (bool) $this->profile->is_active,
                'plan' => $this->profile->plan,
            ] : null),
        ];
    }
}
