<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** A branch or a tag, from GitRepository::refList(). */
class RefResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $ref = $this->resource;

        return [
            'name' => $ref['name'],
            ...(isset($ref['default']) ? ['default' => $ref['default']] : []),
            'sha' => $ref['sha'],
            'subject' => $ref['subject'],
            'author' => $ref['author_name'],
            'date' => date(DATE_ATOM, $ref['date']),
        ];
    }
}
