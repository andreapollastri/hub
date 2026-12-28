<?php

namespace App\Services\Mirrors;

use App\Models\GitMirror;
use App\Models\Repository;
use App\Services\Webhooks\WebhookAddress;
use App\Services\Webhooks\WebhookException;

/**
 * Opens the other side of a mirror. A class of its own so that tests can give
 * a repository of the same disk.
 */
class Remotes
{
    public function __construct(private readonly WebhookAddress $address) {}

    public function open(Repository $repository, GitMirror $mirror): Remote
    {
        try {
            // Whoever manages a repository chose the address, and the call leaves from the server: only the public internet, as for a webhook
            $target = $this->address->resolve($mirror->url);
        } catch (WebhookException $e) {
            throw new MirrorException($e->getMessage());
        }

        $addresses = array_map(fn (string $address) => str_contains($address, ':') ? '['.$address.']' : $address, $target['addresses']);

        return new Remote($repository->git()->path, $mirror->url, [
            // GitHub wants this name before a token; GitLab, Gitea and Forgejo take any
            'http.extraHeader' => 'Authorization: Basic '.base64_encode(($mirror->isOnGitHub() ? 'x-access-token' : 'oauth2').':'.$mirror->token),
            // To the address that was checked, and nowhere else: a redirect would take the token along
            'http.curloptResolve' => $target['host'].':'.$target['port'].':'.implode(',', $addresses),
            'http.followRedirects' => 'false',
            'credential.helper' => '',
            'http.lowSpeedLimit' => '1000',
            'http.lowSpeedTime' => '60',
        ], config('hub.webhooks.allow_private') ? 'https:http' : 'https');
    }
}
