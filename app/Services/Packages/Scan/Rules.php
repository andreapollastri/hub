<?php

namespace App\Services\Packages\Scan;

/**
 * What the scanner looks for inside the files of an archive.
 *
 * Every rule here is meant to be precise: a rule that fires on the framework
 * teaches people to ignore the scanner. "critical" and "high" are for code
 * that has no honest reason to exist in a dependency; "medium" and "low" are
 * things worth knowing that honest packages do too.
 */
final class Rules
{
    public const PHP = 'php';

    public const JS = 'js';

    public const SHELL = 'shell';

    /**
     * Rules that are one expression. "also" is a second expression that must
     * match in the same file; "count" is how many matches it takes.
     *
     * @return list<array{id: string, on: list<string>, severity: string, title: string, pattern: string, also?: string, count?: int}>
     */
    public static function content(): array
    {
        $decoders = 'base64_decode|gzinflate|gzuncompress|gzdecode|str_rot13|strrev|hex2bin|convert_uudecode|rawurldecode|urldecode';
        $request = '\$_(?:GET|POST|REQUEST|COOKIE|FILES)\b';

        return [
            [
                'id' => 'php.eval-encoded',
                'on' => [self::PHP],
                'severity' => 'critical',
                'title' => 'Runs PHP code that is stored encoded',
                'pattern' => '~\b(?:eval|assert)\s*\(\s*@?\s*\\\\?(?:'.$decoders.')\s*\(~i',
            ],
            [
                'id' => 'php.eval-request',
                'on' => [self::PHP],
                'severity' => 'critical',
                'title' => 'Runs whatever a web request sends',
                'pattern' => '~\b(?:eval|assert|system|exec|shell_exec|passthru|popen|proc_open|create_function)\s*\(\s*@?\s*(?:\(\s*string\s*\)\s*)?(?:(?:stripslashes|trim|'.$decoders.')\s*\(\s*)*'.$request
                    .'|\b(?:include|require)(?:_once)?\s*\(?\s*'.$request.'~i',
            ],
            [
                'id' => 'php.remote-code',
                'on' => [self::PHP],
                'severity' => 'critical',
                'title' => 'Downloads PHP code and runs it',
                'pattern' => '~\b(?:eval|assert)\s*\(\s*@?\s*(?:file_get_contents|curl_exec)\s*\(\s*["\']https?://|\b(?:include|require)(?:_once)?\s*\(?\s*["\'](?:https?|ftp)://~i',
            ],
            [
                'id' => 'php.webshell',
                'on' => [self::PHP],
                'severity' => 'critical',
                'title' => 'Carries the marks of a known web shell',
                'pattern' => '~\b(?:c99shell|r57shell|b374k|FilesMan|IndoXploit|weevely|AnonymousFox|p0wny@shell|WSO\s+[2-5]\.\d|Mini\s?Shell\s+by)\b~',
            ],
            [
                'id' => 'php.hidden-name',
                'on' => [self::PHP],
                'severity' => 'high',
                'title' => 'Builds the name of a dangerous function from pieces',
                'pattern' => '~(["\'])base\1\s*\.\s*(["\'])64_decode\2|(["\'])ba\3\s*\.\s*(["\'])se64|(["\'])ev\5\s*\.\s*(["\'])al\6|(["\'])as\7\s*\.\s*(["\'])sert\8|(["\'])sys\9\s*\.\s*(["\'])tem\10|(["\'])shell_\11\s*\.\s*(["\'])exec\12|(["\'])gzin\13\s*\.\s*(["\'])flate\14|(["\'])str_\15\s*\.\s*(["\'])rot13\16~i',
            ],
            [
                'id' => 'php.long-payload',
                'on' => [self::PHP],
                'severity' => 'high',
                'title' => 'Holds a long encoded block next to code that can run it',
                'pattern' => '~["\'][A-Za-z0-9+/]{3000,}={0,2}["\']~',
                'also' => '~\b(?:eval|assert|create_function)\s*\(\s*(?!["\'])~i',
            ],
            [
                'id' => 'any.reverse-shell',
                'on' => [self::PHP, self::JS, self::SHELL],
                'severity' => 'critical',
                'title' => 'Opens a shell to another machine',
                'pattern' => '~/dev/tcp/\d{1,3}(?:\.\d{1,3}){3}/\d+|\bbash\s+-i\s+>&\s*/dev/(?:tcp|udp)/|\bnc(?:at)?\s+(?:-[a-z]*e|--exec)\s+/bin/(?:ba)?sh\b|\bmkfifo\s+/tmp/\w+\s*;[^\n]{0,120}\bnc\b~',
            ],
            [
                'id' => 'js.obfuscated',
                'on' => [self::JS],
                'severity' => 'high',
                'title' => 'JavaScript that was run through an obfuscator',
                'pattern' => '~\b_0x[a-f0-9]{4,6}\b~',
                'count' => 40,
            ],
            [
                'id' => 'js.eval-encoded',
                'on' => [self::JS],
                'severity' => 'high',
                'title' => 'Runs JavaScript that is stored encoded',
                'pattern' => '~\b(?:eval|Function)\s*\(\s*(?:atob|unescape)\s*\(|\bnew\s+Function\s*\(\s*(?:atob|Buffer\.from)\s*\(|\beval\s*\(\s*Buffer\.from\s*\(|\beval\s*\(\s*(?:require\s*\(\s*["\']zlib["\']\s*\)|zlib)\.\w+Sync\s*\(~',
            ],
            [
                'id' => 'js.env-dump',
                'on' => [self::JS],
                'severity' => 'medium',
                'title' => 'Serialises every environment variable',
                'pattern' => '~JSON\.stringify\s*\(\s*process\.env\s*[,)]~',
            ],
            [
                'id' => 'any.exfil-host',
                'on' => [self::PHP, self::JS, self::SHELL],
                'severity' => 'medium',
                'title' => 'Names a service that is often used to collect stolen data',
                'pattern' => '~\b(?:webhook\.site|[a-z0-9]+\.m\.pipedream\.net|burpcollaborator\.net|oastify\.com|oast\.(?:fun|live|site|pro|me|online)|interact\.sh|requestbin\.(?:com|net)|discord(?:app)?\.com/api/webhooks/\d{10,}|api\.telegram\.org/bot\d{6,}:|transfer\.sh/|bashupload\.com)~i',
            ],
            [
                'id' => 'shell.pipe-to-shell',
                'on' => [self::SHELL],
                'severity' => 'medium',
                'title' => 'Downloads a script and runs it',
                'pattern' => '~\b(?:curl|wget)\b[^\n|;&]{0,300}\|\s*(?:sudo\s+)?(?:ba|z|da)?sh\b~',
            ],
        ];
    }

    /**
     * Places a credential stealer reads. One is normal for a tool that works
     * with that service; several different ones in one file is not.
     *
     * @return array<string, string>
     */
    public static function secrets(): array
    {
        return [
            'npm' => '~\.npmrc\b~',
            'ssh' => '~\.ssh/(?:id_|authorized_keys|known_hosts)|\bid_(?:rsa|ed25519|ecdsa)\b~',
            'aws' => '~\.aws/credentials~',
            'git' => '~\.git-credentials~',
            'kubernetes' => '~\.kube/config~',
            'docker' => '~\.docker/config\.json~',
            'gcloud' => '~application_default_credentials\.json~',
            'browser' => '~Login Data|Local Extension Settings|logins\.json|key4\.db~',
            'wallet' => '~wallet\.dat|\.solana/id\.json|\bExodus\b|\bkeystore/UTC--~',
        ];
    }

    public const NETWORK = '~\b(?:https?\.(?:request|get)|fetch\s*\(|axios\b|XMLHttpRequest|net\.connect|dgram\.createSocket|dns\.(?:resolve|lookup))~';

    /**
     * What makes the script of an npm install hook dangerous by itself.
     */
    public const INSTALL_COMMAND = '~\b(?:curl|wget)\b[^|;&]*\|\s*(?:sudo\s+)?(?:ba|z|da)?sh\b|/dev/tcp/|\bbase64\s+(?:-d|--decode)\b[^|]*\|\s*(?:ba|z|da)?sh\b|\bpowershell\b[^\n]*(?:-e(?:nc|ncodedcommand)?\b|downloadstring|\biex\b)|\bnode\s+-e\s+["\'][^"\']*(?:https?\.|child_process|eval\()~i';

    public const INSTALL_HOOKS = ['preinstall', 'install', 'postinstall'];

    /** Files that are pictures or fonts: PHP has no business inside them. */
    public const ASSETS = ['png', 'jpg', 'jpeg', 'gif', 'ico', 'bmp', 'webp', 'woff', 'woff2', 'ttf', 'otf', 'eot'];

    /**
     * Which rules apply to a file, from its name and its first bytes.
     */
    public static function kind(string $path, string $head): ?string
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return match (true) {
            in_array($extension, ['php', 'phtml', 'php5', 'php7', 'php8', 'phps', 'inc', 'module', 'install'], true) && str_contains($head, '<?') => self::PHP,
            $extension === 'php' => self::PHP,
            in_array($extension, ['js', 'cjs', 'mjs', 'jsx'], true) => self::JS,
            in_array($extension, ['sh', 'bash', 'zsh'], true) => self::SHELL,
            preg_match('~^#!\s*\S*(?:/|env\s+)(?:ba|z|da)?sh\b~', $head) === 1 => self::SHELL,
            preg_match('~^#!\s*\S*(?:/|env\s+)node\b~', $head) === 1 => self::JS,
            preg_match('~^#!\s*\S*(?:/|env\s+)php\b~', $head) === 1 || str_starts_with(ltrim($head), '<?php') => self::PHP,
            default => null,
        };
    }

    /**
     * Whether the first bytes are those of a compiled program.
     */
    public static function isExecutable(string $head): bool
    {
        if (str_starts_with($head, "\x7fELF")) {
            return true;
        }

        if (in_array(substr($head, 0, 4), ["\xfe\xed\xfa\xce", "\xfe\xed\xfa\xcf", "\xce\xfa\xed\xfe", "\xcf\xfa\xed\xfe"], true)) {
            return true;
        }

        if (str_starts_with($head, 'MZ') && strlen($head) >= 64) {
            $at = unpack('V', substr($head, 60, 4))[1];

            return $at > 0 && $at + 4 <= strlen($head) && substr($head, $at, 4) === "PE\0\0";
        }

        return false;
    }
}
