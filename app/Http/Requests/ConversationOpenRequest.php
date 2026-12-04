<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// Body of "open a chat": { "user_id": "<profile id>" }
class ConversationOpenRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'user_id' => ['required', 'uuid', 'exists:profiles,id', Rule::notIn([$this->user()->id])],
        ];
    }

    public function messages(): array
    {
        return [
            'user_id.exists' => 'That profile was not found.',
            'user_id.not_in' => 'Cannot create conversation with self.',
        ];
    }
}
