<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

// Body of "mark as read": { "last_message_id": "<message id>" }
class MarkReadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'last_message_id' => ['required', 'uuid'],
        ];
    }
}
