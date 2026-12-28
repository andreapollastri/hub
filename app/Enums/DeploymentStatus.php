<?php

namespace App\Enums;

enum DeploymentStatus: string
{
    /** The gates are not all known yet: the scan is still looking. */
    case Checking = 'checking';

    /** Somebody has to say yes. */
    case Waiting = 'waiting';

    /** Its turn has not come: another one runs, or the environment is paused. */
    case Queued = 'queued';

    case Running = 'running';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case RolledBack = 'rolled_back';

    /** A gate said no. */
    case Blocked = 'blocked';

    case Rejected = 'rejected';
    case Canceled = 'canceled';

    /** A newer commit came before this one went out. */
    case Superseded = 'superseded';

    public function isOver(): bool
    {
        return ! in_array($this, self::open(), true);
    }

    /**
     * @return list<self>
     */
    public static function open(): array
    {
        return [self::Checking, self::Waiting, self::Queued, self::Running];
    }

    /**
     * What a newer commit makes useless.
     *
     * @return list<self>
     */
    public static function notStarted(): array
    {
        return [self::Checking, self::Waiting, self::Queued];
    }

    public function label(): string
    {
        return match ($this) {
            self::Checking => 'Checking',
            self::Waiting => 'Waiting for approval',
            self::Queued => 'Queued',
            self::Running => 'Deploying',
            self::Succeeded => 'Live',
            self::Failed => 'Failed',
            self::RolledBack => 'Rolled back',
            self::Blocked => 'Blocked',
            self::Rejected => 'Rejected',
            self::Canceled => 'Canceled',
            self::Superseded => 'Replaced by a newer one',
        };
    }
}
