<?php

namespace App\Http\Requests;

use App\Models\DeployToken;
use Closure;

class DeployTokenRequest extends ManageRepositoryRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:60', function (string $attribute, mixed $value, Closure $fail) {
                if ($this->repository()->deployTokens()->count() >= DeployToken::LIMIT) {
                    $fail('This repository has '.DeployToken::LIMIT.' deploy tokens. Delete the ones nobody uses.');
                }
            }],
            'packages' => ['sometimes', 'boolean'],
        ];
    }
}
