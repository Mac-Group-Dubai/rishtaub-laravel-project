<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// Body of "report": { "reported_user_id": "...", "conversation_id": "...", "message_id": "...", "reason": "..." }
class ChatReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('reason'))) {
            $this->merge(['reason' => trim(strip_tags($this->input('reason')))]);
        }
    }

    public function rules(): array
    {
        return [
            'reported_user_id' => ['required', 'uuid', 'exists:profiles,id', Rule::notIn([$this->user()->id])],
            'conversation_id' => ['required', 'uuid'],
            'message_id' => ['nullable', 'uuid'],
            'reason' => ['required', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'reported_user_id.exists' => 'That profile was not found.',
            'reported_user_id.not_in' => 'You cannot report yourself.',
        ];
    }
}
