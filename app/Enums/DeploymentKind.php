<?php

namespace App\Enums;

enum DeploymentKind: string
{
    case Deploy = 'deploy';

    /** Back to the release that was there before, without building it again. */
    case Rollback = 'rollback';
}
