<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

// Body of "send message": { "body": "..." }  (the live site trims it and refuses an empty message)
class MessageStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('body'))) {
            $this->merge(['body' => trim($this->input('body'))]);
        }
    }

    public function rules(): array
    {
        return [
            // stored exactly as typed; the website shows it as plain text
            'body' => ['required', 'string', 'max:5000'],
        ];
    }
}
