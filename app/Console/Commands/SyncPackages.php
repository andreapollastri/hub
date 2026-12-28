<?php

namespace App\Console\Commands;

use App\Models\Package;
use App\Services\Packages\Advisories;
use App\Services\Packages\Policy;
use App\Services\Packages\PolicyEngine;
use App\Services\Packages\Refused;
use App\Services\Packages\Registry;
use Illuminate\Console\Command;
use Throwable;

class SyncPackages extends Command
{
    protected $signature = 'hub:packages-sync
        {package? : One package, such as spatie/laravel-pdf or @vue/shared. All mirrors when omitted}
        {--no-warm : Do not fetch and scan the newest version of the packages in use}';

    protected $description = 'Refresh the mirrored packages: new releases, advisories, the malware list';

    public function handle(Registry $registry, Advisories $advisories): int
    {
        if (! config('hub.packages.enabled')) {
            $this->line('Packages are turned off.');

            return self::SUCCESS;
        }

        $policy = Policy::current();
        $query = Package::where('kind', Package::MIRROR);

        if (($name = $this->argument('package')) !== null) {
            $query->where('name', $name);
        }

        try {
            $this->line('Malware list of Packagist: '.$advisories->refreshMalwareList().' packages.');
        } catch (Throwable $e) {
            $this->warn('The malware list could not be fetched: '.$e->getMessage());
        }

        $failed = 0;
        $total = 0;

        $query->orderBy('id')->chunkById(100, function ($packages) use ($registry, $advisories, $policy, &$failed, &$total) {
            // A direct package is not served from its mirror: nobody would read the news.
            $packages = $packages->reject(fn (Package $package) => $policy->isDirect($package->name));

            foreach ($packages as $package) {
                $total++;
                $registry->mirror($package->ecosystem)->refresh($package, force: true);

                if ($package->sync_error !== null) {
                    $failed++;
                    $this->warn($package->name.': '.$package->sync_error);
                }
            }

            try {
                $advisories->refresh($packages);
            } catch (Throwable $e) {
                $this->warn('Advisories could not be fetched: '.$e->getMessage());
            }

            if (! $this->option('no-warm')) {
                foreach ($packages as $package) {
                    $this->warm($registry, $package->refresh(), $policy);
                }
            }
        });

        $this->info($total.' '.str('mirror')->plural($total).' refreshed'.($failed > 0 ? ', '.$failed.' could not be reached.' : '.'));

        return self::SUCCESS;
    }

    /**
     * Fetch and scan the latest release, for the packages somebody installs
     * and once the rules allow it: what the scanner finds is then known before the
     * next `composer update`, not during it.
     */
    private function warm(Registry $registry, Package $package, Policy $policy): void
    {
        if ($package->status !== Package::ACTIVE || ! $package->versions()->where('downloads', '>', 0)->exists()) {
            return;
        }

        $mirror = $registry->mirror($package->ecosystem);
        $version = (string) $package->latest_version;
        $info = $mirror->versions($package)[$version] ?? null;

        if ($info === null || $package->versions()->where('version', $version)->whereNotNull('archive')->exists() || ! (new PolicyEngine($policy))->verdict($package, $version, $info)->isAllowed()) {
            return;
        }

        try {
            $row = $mirror->archive($package, $version, null, null, $policy);
            // Fetching for the scanner is not somebody installing.
            $row->decrement('downloads');
            $this->line("  {$package->name} {$version}: ".($row->refresh()->risk ?? 'clean'));
        } catch (Refused $e) {
            $this->line("  {$package->name} {$version}: ".$e->getMessage());
        }
    }
}
