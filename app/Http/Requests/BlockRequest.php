<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// Body of "block": { "blocked_id": "...", "conversation_id": "...", "reason": "..." }
class BlockRequest extends FormRequest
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
            'blocked_id' => ['required', 'uuid', 'exists:profiles,id', Rule::notIn([$this->user()->id])],
            'conversation_id' => ['nullable', 'uuid'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'blocked_id.exists' => 'That profile was not found.',
            'blocked_id.not_in' => 'You cannot block yourself.',
        ];
    }
}
