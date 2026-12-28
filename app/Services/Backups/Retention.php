<?php

namespace App\Services\Backups;

/**
 * Which backups to keep: the last one of each of the last days, weeks and
 * months that have one.
 */
final class Retention
{
    public function __construct(public readonly int $daily = 7, public readonly int $weekly = 4, public readonly int $monthly = 12) {}

    /**
     * @param  list<string>  $names  names of backups
     * @return list<string> the ones to keep, newest first
     */
    public function keep(array $names): array
    {
        rsort($names);
        $keep = array_slice($names, 0, 1);

        foreach (['Ymd' => $this->daily, 'oW' => $this->weekly, 'Ym' => $this->monthly] as $period => $count) {
            $seen = [];

            foreach ($names as $name) {
                $seen[Manifest::moment($name)->format($period)] ??= $name;
            }

            array_push($keep, ...array_slice(array_values($seen), 0, $count));
        }

        $keep = array_values(array_unique($keep));
        rsort($keep);

        return $keep;
    }
}
