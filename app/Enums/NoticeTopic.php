<?php

namespace App\Enums;

/**
 * What Hub writes an email about. Everybody chooses their own.
 */
enum NoticeTopic: string
{
    case Reviews = 'reviews';
    case Pulls = 'pulls';
    case NewPulls = 'new_pulls';
    case Pipelines = 'pipelines';
    case DefaultBranch = 'default_branch';
    case Deployments = 'deployments';
    case Security = 'security';
    case Mirrors = 'mirrors';
    case Membership = 'membership';

    public function label(): string
    {
        return match ($this) {
            self::Reviews => 'Somebody asks for my review',
            self::Pulls => 'News on the pull requests I take part in',
            self::NewPulls => 'Every new pull request',
            self::Pipelines => 'My pipelines',
            self::DefaultBranch => 'The pipelines of the default branch',
            self::Deployments => 'Deployments',
            self::Security => 'Problems of security',
            self::Mirrors => 'Copies on GitHub',
            self::Membership => 'My place in a project',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Reviews => 'A pull request waits for you.',
            self::Pulls => 'Comments, reviews and the end of the ones you opened, reviewed or commented.',
            self::NewPulls => 'In all your projects, also when nobody asks you.',
            self::Pipelines => 'One you started fails, or works again. For the ones that start by the clock: the owners and the maintainers.',
            self::DefaultBranch => 'One fails or works again, whoever started it.',
            self::Deployments => 'One waits for an approval, for the owners and the maintainers. One of yours fails, is rejected or is rolled back.',
            self::Security => 'The default branch has a new one, high or critical. For the owners and the maintainers.',
            self::Mirrors => 'One no longer follows its repository here. For the owners and the maintainers.',
            self::Membership => 'Somebody adds you, changes your role or removes you.',
        };
    }

    /** Whether somebody who never chose gets it. */
    public function isOnByDefault(): bool
    {
        return ! in_array($this, [self::NewPulls, self::DefaultBranch], true);
    }

    /**
     * @return list<array{value: string, label: string, description: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $topic) => ['value' => $topic->value, 'label' => $topic->label(), 'description' => $topic->description()], self::cases());
    }
}
