<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

// An admin can also change the status and the priority
class AdminSupportTicketRequest extends SupportTicketRequest
{
    public const STATUSES = ['open', 'in_progress', 'resolved', 'closed'];

    public const PRIORITIES = ['low', 'medium', 'high'];

    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'status' => ['sometimes', Rule::in(self::STATUSES)],
            'priority' => ['sometimes', Rule::in(self::PRIORITIES)],
        ]);
    }
}
