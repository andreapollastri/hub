<?php

namespace App\Enums;

/**
 * What an access token opens. Each level opens what the ones before it do,
 * and none opens more than the role of its owner in a project.
 */
enum TokenAccess: string
{
    case Read = 'read';
    case Git = 'git';
    case Api = 'api';

    public function label(): string
    {
        return match ($this) {
            self::Read => 'Read only',
            self::Git => 'Git',
            self::Api => 'Git and API',
        };
    }

    public function purpose(): string
    {
        return match ($this) {
            self::Read => 'A server or a script that only takes code and packages',
            self::Git => 'Git on your computer',
            self::Api => 'A tool that uses the API too, like Studio or Cipi',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Read => 'Clone, fetch, and install packages. It cannot push or publish.',
            self::Git => 'Clone, fetch and push. Composer and npm: install and publish.',
            self::Api => 'All of the above, and the API: list and create repositories, run pipelines, add webhooks.',
        };
    }

    public function canPush(): bool
    {
        return $this !== self::Read;
    }

    public function opensApi(): bool
    {
        return $this === self::Api;
    }

    /**
     * @return list<array{value: string, label: string, purpose: string, description: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $access) => [
            'value' => $access->value,
            'label' => $access->label(),
            'purpose' => $access->purpose(),
            'description' => $access->description(),
        ], [self::Git, self::Read, self::Api]);
    }
}
