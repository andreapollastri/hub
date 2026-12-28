<?php

namespace App\Services\Packages\Scan;

final readonly class ArchiveEntry
{
    public const FILE = 'file';

    public const DIRECTORY = 'directory';

    public const LINK = 'link';

    public const OTHER = 'other';

    public function __construct(public string $path, public int $size, public string $type, public ?string $target = null) {}
}
