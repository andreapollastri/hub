<?php

namespace App\Services\Packages;

use App\Enums\Ecosystem;
use App\Models\Package;
use App\Services\Packages\Mirrors\ComposerMirror;
use App\Services\Packages\Mirrors\Mirror;
use App\Services\Packages\Mirrors\NpmMirror;

/**
 * Decides what a name means when a client asks for it: a private package of
 * this server, a mirrored public one, or nothing.
 */
final class Registry
{
    public function __construct(private readonly ComposerMirror $composer, private readonly NpmMirror $npm) {}

    public function mirror(Ecosystem $ecosystem): Mirror
    {
        return $ecosystem === Ecosystem::Composer ? $this->composer : $this->npm;
    }

    /**
     * Whether a client is sent to the public registry for a name. A package
     * of this server, and one an administrator blocked, never go that way.
     */
    public function isDirect(Ecosystem $ecosystem, string $name, Policy $policy): bool
    {
        if (! $policy->isDirect($name) || ! $policy->mirrors($ecosystem) || ! $ecosystem->accepts($name)) {
            return false;
        }

        $package = Package::named($ecosystem, $name);

        return $package === null || ($package->isMirror() && $package->status !== Package::BLOCKED);
    }

    /**
     * The package somebody gets under a name. A private package always wins,
     * and a private or reserved name is never looked up on the public
     * registry, whoever asks: that is what stops a stranger from publishing
     * a public package under the name of one of yours.
     */
    public function resolve(Ecosystem $ecosystem, string $name, Client $client, Policy $policy): Package
    {
        $missing = new Refused(404, "This registry has no package named {$name}.");

        if (! $ecosystem->accepts($name)) {
            throw $missing;
        }

        if (! $client->mayAsk($name)) {
            throw new Refused(404, $client->label." does not install {$name}: it is for other packages.");
        }

        $package = Package::named($ecosystem, $name);

        if ($package !== null && $package->isPrivate()) {
            return $client->reads($package) ? $package : throw $missing;
        }

        if (! $policy->mirrors($ecosystem) || $policy->isReserved($name)) {
            throw $missing;
        }

        try {
            $package ??= $this->mirror($ecosystem)->find($name, $client->user, $policy);
        } catch (UpstreamException $e) {
            throw new Refused(502, "{$name} is not mirrored yet and the public registry cannot be asked: ".$e->getMessage());
        }

        if ($package === null) {
            throw $missing;
        }

        $this->mirror($ecosystem)->refresh($package);

        return $package;
    }
}
