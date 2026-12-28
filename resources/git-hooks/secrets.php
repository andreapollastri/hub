<?php

/*
 * The part of the pre-receive hook that looks for secrets in what a push
 * adds. It starts without the framework, so that a push does not wait for it.
 * Ends with 1 to refuse the push.
 */

use App\Services\Security\Scan\SecretRules;

require __DIR__.'/../../app/Services/Security/Scan/SecretRules.php';

const SECONDS = 25;
const SHOWN = 10;

$new = [];

while (($line = fgets(STDIN)) !== false) {
    $commit = explode(' ', trim($line))[1] ?? '';

    if (trim($commit, '0') !== '' && ctype_xdigit($commit)) {
        $new[] = $commit;
    }
}

if ($new === []) {
    exit(0);
}

$log = proc_open(['git', '-c', 'core.quotePath=false', 'log', '--no-color', '--no-ext-diff', '--no-textconv', '-U0', '-p', '--no-prefix', '--format=commit %H', ...array_unique($new), '--not', '--all'], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
$until = microtime(true) + SECONDS;
$found = [];
$commit = $path = '';
$at = 0;
$header = false;

while (($line = fgets($pipes[1])) !== false) {
    if ($header || $line[0] === 'd' || $line[0] === 'c') {
        // Between "diff" and the first "@@" the lines are about the file, not from it
        if (str_starts_with($line, 'commit ')) {
            [$commit, $header] = [substr($line, 7, 7), false];
        } elseif (str_starts_with($line, 'diff ')) {
            $header = true;
        } elseif (str_starts_with($line, '+++ ')) {
            $path = trim(substr($line, 4));
        }
    }

    if ($line[0] === '@' && preg_match('/^@@ -\S+ \+(\d+)/', $line, $m) === 1) {
        [$at, $header] = [(int) $m[1], false];
    } elseif ($line[0] === '+' && ! $header) {
        foreach (SecretRules::in(substr($line, 1), $path) as $secret) {
            $found[$secret['found']] ??= ['title' => $secret['title'], 'path' => $path, 'line' => $at, 'commit' => $commit];
        }

        $at++;
    }

    if (microtime(true) > $until) {
        // A whole history, or a very slow disk: what is left is for the scan that follows
        break;
    }
}

proc_terminate($log);

if ($found === []) {
    exit(0);
}

for ($i = 0; $i < (int) getenv('GIT_PUSH_OPTION_COUNT'); $i++) {
    if (getenv('GIT_PUSH_OPTION_'.$i) === 'secrets=allow') {
        // App\Services\Git\PushRecorder writes it in the security log, with the name of who did it
        file_put_contents(getcwd().'/hub-secrets-'.(int) getenv('HUB_USER'), json_encode(array_values($found)));
        fwrite(STDERR, "Hub: this push carries a secret, and you said it can. It is in the security log.\n");

        exit(0);
    }
}

$lines = ['', 'Hub: this push was not taken, because it carries a secret.', ''];

foreach (array_slice($found, 0, SHOWN, true) as $secret => ['title' => $title, 'path' => $path, 'line' => $line, 'commit' => $commit]) {
    $lines[] = "  {$path}:{$line}  {$title}  ".SecretRules::mask((string) $secret)."  in commit {$commit}";
}

if (count($found) > SHOWN) {
    $lines[] = '  and '.(count($found) - SHOWN).' more';
}

$lines[] = '';
$lines[] = 'Take it out of the commits (git commit --amend, or git rebase -i) and push again.';
$lines[] = 'If it was ever anywhere else, revoke it too. If it is not a secret, write hub:ignore';
$lines[] = 'in a comment on its line, or push with: git push -o secrets=allow';
$lines[] = '';
fwrite(STDERR, implode("\n", $lines)."\n");

exit(1);
