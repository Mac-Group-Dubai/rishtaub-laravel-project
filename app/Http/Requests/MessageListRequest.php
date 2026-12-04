<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * ?limit=30 (live default)  &before=<message id or timestamp>  (older messages, like the live "load more")
 * ?after=<message id>  (only newer messages, for polling until realtime is added)
 */
class MessageListRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'before' => ['nullable', 'string', 'max:64'],
            'after' => ['nullable', 'uuid'],
        ];
    }
}
