<?php

namespace App\Http\Requests;

use App\Models\Webhook;
use App\Rules\WebhookUrl;
use Closure;
use Illuminate\Validation\Rule;

class WebhookRequest extends ManageRepositoryRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'url' => ['bail', 'required', 'string', 'max:500', new WebhookUrl, function (string $attribute, mixed $value, Closure $fail) {
                if ($this->repository()->webhooks()->where('url', $value)->exists()) {
                    $fail('This repository already calls this address.');
                } elseif ($this->repository()->webhooks()->count() >= Webhook::LIMIT) {
                    $fail('This repository has '.Webhook::LIMIT.' webhooks. Delete the ones nobody uses.');
                }
            }],
            // Whoever receives the call checks the signature with it: a short one can be guessed.
            'secret' => ['required', 'string', 'min:16', 'max:255'],
            // Only the pushes to this branch. Without it, every branch and tag.
            'branch' => ['nullable', 'string', 'max:200'],
            // The pushes alone, when nothing else is asked for.
            'events' => ['sometimes', 'array', 'min:1'],
            'events.*' => ['string', 'distinct', Rule::in(Webhook::EVENTS)],
        ];
    }
}
