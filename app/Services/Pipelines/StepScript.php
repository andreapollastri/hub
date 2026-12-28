<?php

namespace App\Services\Pipelines;

use Illuminate\Support\Str;

/**
 * What an executor hands to `sh -s` to run one step: the variables of the
 * job, then the command.
 *
 * The variables travel in the script, on the input of the shell, and never
 * as arguments or in the environment of a process of the server: a secret
 * does not show in the list of processes, and a variable of the job cannot
 * change how Docker itself is called. The command does not get the rest of
 * the script as its input, and its errors come out with everything else.
 */
final class StepScript
{
    /**
     * @param  array<string, string>  $env
     */
    public static function build(array $env, string $command): string
    {
        $lines = [];

        foreach ($env as $name => $value) {
            $lines[] = 'export '.$name.'='.self::quote($value);
        }

        // The step before may have left the directory, or taken it away
        $lines[] = '[ -z "${HUB_REPORTS:-}" ] || mkdir -p "$HUB_REPORTS"';
        // npm reads the token of the run from the environment, but only a file can tell it for which server
        if (isset($env['HUB_TOKEN'], $env['npm_config_userconfig'])) {
            $lines[] = "printf '%s\\n' ".self::quote('//'.Str::after(url('/npm/'), '://').'/:_authToken=${HUB_TOKEN}').' > "$npm_config_userconfig"';
        }

        $lines[] = 'HUB_STEP='.self::quote($command);
        $lines[] = 'exec sh -ec "$HUB_STEP" </dev/null 2>&1';

        return implode("\n", $lines)."\n";
    }

    private static function quote(string $value): string
    {
        return "'".str_replace("'", "'\\''", $value)."'";
    }
}
