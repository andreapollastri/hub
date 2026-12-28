<?php

namespace App\Services\Security\Scan;

use App\Services\Packages\Scan\Rules;

/**
 * Lines of a PHP and Laravel application that let somebody in.
 *
 * A rule has to be right most of the times: one that fires on honest code
 * teaches people not to look. So "high" is for what comes straight from a
 * request, and "medium" for what deserves a second look. Nothing is executed
 * and nothing is parsed: these are patterns on lines. Checkpoint, as a step of
 * a pipeline, looks deeper into a Laravel application.
 */
final class CodeRules
{
    public const PHP = 'php';

    public const BLADE = 'blade';

    public const JS = 'js';

    /** What a request brings, as people write it. */
    private const REQUEST = '(?:\$_(?:GET|POST|REQUEST|COOKIE)\b|\$(?:this->)?request->(?!user\b|ip\b|route\b|validated\b|safe\b|session\b|method\b|url\b|boolean\b|integer\b|float\b|date\b|enum\b)\w+|\brequest\(\s*(?:["\']|\)->(?:input|get|query|post|all|cookie|header)\b)|\bRequest::(?:input|get|query|post|all|cookie|header)\b)';

    /**
     * @return array<string, array{on: list<string>, severity: string, title: string, pattern: string}>
     */
    private static function rules(): array
    {
        $request = self::REQUEST;
        $raw = '(?:\bDB::(?:raw|select|selectOne|insert|update|delete|statement|unprepared|scalar)|->(?:where|orWhere|select|orderBy|having|orHaving|groupBy|from)Raw|->(?:query|exec|prepare))';

        return [
            'sql-request' => [
                'on' => [self::PHP], 'severity' => 'high', 'title' => 'Puts what a request sends into SQL',
                // Inside the text of the query, or attached to it: as a binding, after a comma, it is fine
                'pattern' => '~'.$raw.'\s*\(\s*(?:"[^"]*\{?'.$request.'|(?:"[^"]*"|\'[^\']*\')\s*\.\s*'.$request.'|'.$request.')~',
            ],
            'sql-variable' => [
                'on' => [self::PHP], 'severity' => 'medium', 'title' => 'Puts a variable into SQL: a binding is safer',
                'pattern' => '~'.$raw.'\s*\(\s*(?:"[^"]*(?:=|<|>|\blike|\bin)\s*[\'(%]*\{?\$(?!this->table|table)\w+|(?:"[^"]*|\'[^\']*)(?:=|<|>|\blike|\bin)\s*[\'"(%]*["\']\s*\.\s*\$\w+)~i',
            ],
            'command' => [
                'on' => [self::PHP], 'severity' => 'high', 'title' => 'Runs a command with what a request sends',
                'pattern' => '~(?:\b(?:exec|shell_exec|system|passthru|popen|proc_open)|\bProcess::(?:run|start|command|fromShellCommandline))\s*\((?![^;]*escapeshell)[^;]*'.$request.'~',
            ],
            'include' => [
                'on' => [self::PHP], 'severity' => 'high', 'title' => 'Loads the PHP file a request names',
                'pattern' => '~(?<![\w>:$"\'])(?:include|require)(?:_once)?\b(?!\s*[=\'"]\s*[,\])])[^;]*'.$request.'~',
            ],
            'unserialize' => [
                'on' => [self::PHP], 'severity' => 'high', 'title' => 'Unserializes what a request sends',
                'pattern' => '~\bunserialize\s*\(\s*(?:base64_decode\s*\(\s*)?'.$request.'~',
            ],
            'path' => [
                'on' => [self::PHP], 'severity' => 'high', 'title' => 'Opens the file a request names',
                'pattern' => '~(?:\b(?:file_get_contents|readfile|fopen|unlink)\s*\(|\bresponse\(\)->(?:download|file)\s*\()(?![^;]*\bbasename\s*\()[^;,]*'.$request.'~',
            ],
            'redirect' => [
                'on' => [self::PHP], 'severity' => 'medium', 'title' => 'Sends the browser wherever a request says',
                'pattern' => '~(?:\bredirect\(\s*|\bredirect\(\)->(?:to|away)\(\s*|\bRedirect::(?:to|away)\(\s*)'.$request.'~',
            ],
            'xss' => [
                'on' => [self::BLADE], 'severity' => 'high', 'title' => 'Prints what a request sends without escaping it',
                'pattern' => '~\{!!(?![^}]*\b(?:e|json_encode|Purifier::clean|clean)\s*\()[^}]*(?:'.$request.'|\bold\s*\()~',
            ],
            'xss-echo' => [
                'on' => [self::PHP, self::BLADE], 'severity' => 'high', 'title' => 'Prints what a request sends without escaping it',
                'pattern' => '~(?:\becho|<\?=)\s*(?!(?:e|htmlspecialchars|htmlentities|\(int\)|intval|json_encode)\b)(?:"[^"]*\{?|(?:"[^"]*"|\'[^\']*\')\s*\.\s*)?\$_(?:GET|POST|REQUEST|COOKIE)\b~',
            ],
            'mass-assignment' => [
                'on' => [self::PHP], 'severity' => 'medium', 'title' => 'Saves everything a request sends: validated() takes what was checked',
                'pattern' => '~(?:->|::)(?:create|update|fill|forceFill|forceCreate|insert|firstOrCreate|updateOrCreate)\(\s*(?:\$(?:this->)?request->all\(\)|request\(\)->all\(\)|\$_(?:POST|REQUEST)\b)~',
            ],
            'csrf' => [
                'on' => [self::PHP], 'severity' => 'high', 'title' => 'Turns off the protection of every form',
                'pattern' => '~\bvalidateCsrfTokens\s*\(\s*except:\s*\[\s*["\'](?:\*|/\*)["\']~',
            ],
            'tls' => [
                'on' => [self::PHP], 'severity' => 'medium', 'title' => 'Does not check who answers: the certificate is ignored',
                'pattern' => '~\bwithoutVerifying\s*\(|["\']verify["\']\s*=>\s*false|\bCURLOPT_SSL_VERIFY(?:PEER|HOST)\s*(?:,|=>)\s*(?:false|0)\b|["\']verify_peer(?:_name)?["\']\s*=>\s*false~i',
            ],
            'weak-hash' => [
                'on' => [self::PHP], 'severity' => 'high', 'title' => 'Hashes a password with something fast: Hash::make is made for it',
                'pattern' => '~\b(?:md5|sha1|crc32)\s*\(\s*(?:\$\w*(?:password|passwd)\w*|\$(?:this->)?request->(?:password\b|input\(\s*["\']password)|request\(\s*["\']password)~i',
            ],
            'random' => [
                'on' => [self::PHP], 'severity' => 'medium', 'title' => 'Makes a secret with a number that can be guessed: Str::random is made for it',
                'pattern' => '~\$\w*(?:token|secret|otp|password)\w*\s*=\s*(?:md5|sha1|substr|str_shuffle)?\s*\(?\s*(?:rand|mt_rand|uniqid|time|microtime|str_shuffle)\s*\(~i',
            ],
            'phpinfo' => [
                'on' => [self::PHP, self::BLADE], 'severity' => 'medium', 'title' => 'Shows the whole configuration of the server',
                'pattern' => '~(?<![\w>:$])phpinfo\s*\(~',
            ],
            'debug' => [
                'on' => [self::PHP], 'severity' => 'medium', 'title' => 'Debug mode is on whatever the environment says',
                'pattern' => '~^\s*["\']debug["\']\s*=>\s*true\b|\bAPP_DEBUG["\']\s*,\s*true\b~',
            ],
            'written-password' => [
                'on' => [self::PHP, self::JS], 'severity' => 'medium', 'title' => 'A password or a key written in the code',
                'pattern' => '~["\']?\b(?:password|passwd|api_?key|api_?secret|client_?secret|access_?token|auth_?token|private_?key)["\']?\s*(?:=>|=|:)\s*(["\'])(?=[^"\']*[A-Za-z])(?=[^"\']*\d)(?![^"\']*(?:example|changeme|your|placeholder|required|nullable|\$|\{|%s))[^"\'\s|:,./]{12,}\1~i',
            ],
            'database-url' => [
                'on' => [self::PHP, self::JS], 'severity' => 'medium', 'title' => 'The address of a database with its password',
                'pattern' => '~\b(?:mysql|mariadb|postgres(?:ql)?|redis|mongodb(?:\+srv)?|amqps?)://[^\s:@/"\']+:(?!(?:password|secret|pass|root|user|changeme|\$|\{|%))[^\s:@/"\']{4,}@(?!localhost|127\.0\.0\.1)[^\s"\']+~i',
            ],
            'js-dom' => [
                'on' => [self::JS, self::BLADE], 'severity' => 'high', 'title' => 'Writes the address of the page into the page',
                'pattern' => '~(?:\.(?:inner|outer)HTML\s*=|\bdocument\.write(?:ln)?\s*\(|\beval\s*\()[^;]*\b(?:location\.(?:hash|search|href)|document\.(?:URL|referrer))\b(?![^;]*(?:encodeURIComponent|DOMPurify|escape))~',
            ],
        ];
    }

    /** Which rules read a file, or null for the ones that are not code. */
    public static function kind(string $path): ?string
    {
        return match (true) {
            str_ends_with($path, '.blade.php') => self::BLADE,
            preg_match('~\.(?:php|phtml|inc)$~', $path) === 1 => self::PHP,
            preg_match('~(?<!\.min)\.(?:js|mjs|cjs|jsx|ts|tsx|vue|svelte)$~', $path) === 1 => self::JS,
            default => null,
        };
    }

    /**
     * What the lines of a file say.
     *
     * @param  list<string>  $lines
     * @return list<array{rule: string, severity: string, title: string, line: int}>
     */
    public static function in(string $kind, array $lines): array
    {
        static $rules = null;
        $rules ??= self::rules();
        $mine = array_filter($rules, fn (array $rule) => in_array($kind, $rule['on'], true));
        $found = [];

        foreach ($lines as $i => $line) {
            $line = trim(substr($line, 0, 2000));

            if ($line === '' || self::isSilent($line)) {
                continue;
            }

            foreach ($mine as $id => $rule) {
                if (preg_match($rule['pattern'], $line) === 1) {
                    $found[] = ['rule' => $id, 'severity' => $rule['severity'], 'title' => $rule['title'], 'line' => $i + 1];

                    // One line, one remark: the first rules are the worst
                    break;
                }
            }
        }

        $said = array_column($found, null, 'line');

        return array_merge($found, array_values(array_filter(self::planted($kind, $lines), fn (array $one) => ! isset($said[$one['line']]))));
    }

    /** A comment runs nothing, and a line can say that it was looked at. */
    private static function isSilent(string $line): bool
    {
        return preg_match('~^\s*(?://|#(?!\[)|\*|/\*|\{\{--)~', $line) === 1 || stripos($line, SecretRules::IGNORE) !== false;
    }

    /**
     * What has no honest reason to be in any file: the rules for the packages
     * of others, that find code somebody planted.
     *
     * @param  list<string>  $lines
     * @return list<array{rule: string, severity: string, title: string, line: int}>
     */
    private static function planted(string $kind, array $lines): array
    {
        $content = implode("\n", array_map(fn (string $line) => self::isSilent($line) ? '' : $line, $lines));
        $kind = $kind === self::JS ? Rules::JS : Rules::PHP;
        $found = [];

        foreach (Rules::content() as $rule) {
            if (! in_array($kind, $rule['on'], true) || ! in_array($rule['severity'], ['critical', 'high'], true) || isset($rule['count'])
                || preg_match($rule['pattern'], $content, $m, PREG_OFFSET_CAPTURE) !== 1 || (isset($rule['also']) && preg_match($rule['also'], $content) !== 1)) {
                continue;
            }

            $found[] = ['rule' => $rule['id'], 'severity' => $rule['severity'], 'title' => $rule['title'], 'line' => substr_count($content, "\n", 0, $m[0][1]) + 1];
        }

        return $found;
    }
}
