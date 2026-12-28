<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** A commit, from GitRepository::commits(). */
class CommitResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $commit = $this->resource;

        return [
            'sha' => $commit['sha'],
            'subject' => $commit['subject'],
            'author' => ['name' => $commit['author_name'], 'email' => $commit['author_email']],
            'date' => date(DATE_ATOM, $commit['date']),
        ];
    }
}
