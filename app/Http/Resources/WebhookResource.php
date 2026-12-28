<?php

namespace App\Http\Resources;

use App\Models\Webhook;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A webhook, without its secret: nobody reads that back.
 *
 * @mixin Webhook
 */
class WebhookResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'url' => $this->url,
            'branch' => $this->branch,
            'last_delivery' => $this->last_delivered_at === null ? null : [
                'at' => $this->last_delivered_at->toIso8601String(),
                'status' => $this->last_status,
                'error' => $this->last_error,
            ],
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
