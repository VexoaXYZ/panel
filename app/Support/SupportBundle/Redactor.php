<?php

namespace App\Support\SupportBundle;

/**
 * Strips secrets from what goes into a support bundle: by key name in arrays,
 * and by value pattern in free text such as log lines. When in doubt it
 * redacts, since a bundle is meant to be shared.
 */
final class Redactor
{
    public const string MASK = '[redacted]';

    // A key whose name contains any of these is treated as a secret.
    private const string KEYWORDS = 'key|secret|token|passw|pass|pwd|dsn|auth|cookie|credential|private|signature|salt|bearer|session_?id|_session';

    // Config keys whose values are removed from logs word for word.
    private const string CONFIG_KEYWORDS = 'key|secret|token|passw|dsn|private|salt|credential';

    /** @var list<string> */
    private array $known;

    /** @param  iterable<string>  $known  secret values to remove wherever they appear, such as APP_KEY */
    public function __construct(iterable $known = [])
    {
        $values = [];
        foreach ($known as $value) {
            if (strlen($value) >= 6) {
                $values[] = $value;
            }
        }
        // Longest first, so a secret that contains another is removed whole.
        usort($values, fn (string $a, string $b) => strlen($b) <=> strlen($a));
        $this->known = array_values(array_unique($values));
    }

    /** Every secret-looking string value in the app's config, so it is removed if it turns up in a log. */
    public static function fromConfig(): self
    {
        return new self(self::secretsIn((array) config()->all()));
    }

    public static function sensitiveKey(int|string $key): bool
    {
        return is_string($key) && preg_match('/'.self::KEYWORDS.'/i', $key) === 1;
    }

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    public function array(array $data): array
    {
        $clean = [];
        foreach ($data as $key => $value) {
            $clean[$key] = match (true) {
                self::sensitiveKey($key) && $value !== null && $value !== '' && ! is_bool($value) => self::MASK,
                is_array($value) => $this->array($value),
                is_string($value) => $this->text($value),
                default => $value,
            };
        }

        return $clean;
    }

    public function text(string $text): string
    {
        foreach ($this->known as $secret) {
            $text = str_replace($secret, self::MASK, $text);
        }

        $kw = self::KEYWORDS;
        $name = "[A-Za-z0-9_.\-]*(?:{$kw})[A-Za-z0-9_.\-]*";
        $patterns = [
            // PEM private keys, whole, or up to the next log entry when the tail cut the end off.
            '/-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----(?:.*?-----END [A-Z0-9 ]*PRIVATE KEY-----|.*?(?=\n\[\d{4}-|\z))/s' => self::MASK,
            // A line of bare base64, such as the body of a key whose BEGIN line the tail cut off.
            '/^[A-Za-z0-9+\/]{60,}={0,2}$/m' => self::MASK,
            // Credentials in URLs and DSNs: scheme://user:pass@host and scheme://token@host.
            '~\b([a-z][a-z0-9+.\-]*://)[^\s/@]+@~i' => '$1'.self::MASK.'@',
            // Authorization and cookie headers, to the end of the line.
            '/\b((?:Proxy-)?Authorization|Set-Cookie|Cookie)(\s*[:=]\s*)[^\r\n]+/i' => '$1$2'.self::MASK,
            '/\b(Bearer)(\s+)[A-Za-z0-9\-._~+\/]+=*/i' => '$1$2'.self::MASK,
            // "password": "..." in JSON, including arrays and objects as values.
            '/("'.$name.'"\s*:\s*)(\[[^\]\n]*\]|\{[^{}\n]*\}|"(?:[^"\\\\\n]|\\\\.)*"|[^,}\]\s]+)/i' => '$1"'.self::MASK.'"',
            // 'password' => '...' in PHP dumps.
            '/([\'"]?'.$name.'[\'"]?\s*=>\s*)(\'(?:[^\'\\\\\n]|\\\\.)*\'|"(?:[^"\\\\\n]|\\\\.)*"|[^\s,)\]]+)/i' => '$1'.self::MASK,
            // PASSWORD=..., token: ..., ?api_key=... in env files, headers and query strings.
            '/(?<![A-Za-z0-9_\-\/.\\\\])('.$name.')(\s*[=:]\s*)("[^"\n]*"|\'[^\'\n]*\'|[^\s&,;"\'<>]+)/i' => '$1$2'.self::MASK,
            // Token shapes that show up without a name next to them.
            '/\bbase64:[A-Za-z0-9+\/]{16,}={0,2}/' => self::MASK,
            '/\beyJ[A-Za-z0-9_\-]{8,}\.[A-Za-z0-9_\-]{8,}\.[A-Za-z0-9_\-]{8,}/' => self::MASK,
            '/\b(?:gh[pousr]_[A-Za-z0-9]{20,}|github_pat_[A-Za-z0-9_]{20,}|glpat-[A-Za-z0-9_\-]{20,})/' => self::MASK,
            '/\b(?:sk|rk|pk|whsec)_(?:live|test)_[A-Za-z0-9]{10,}/' => self::MASK,
            '/\bxox[abprs]-[A-Za-z0-9\-]{10,}/' => self::MASK,
            '/\b(?:AKIA|ASIA)[0-9A-Z]{16}\b/' => self::MASK,
            '/\bsk-[A-Za-z0-9_\-]{20,}/' => self::MASK,
        ];

        foreach ($patterns as $pattern => $replacement) {
            $text = (string) preg_replace($pattern, $replacement, $text);
        }

        return $text;
    }

    // A config value like "password" or "App\\Models\\User" sits under a secret-sounding key
    // without being a secret; removing it everywhere would wreck the log.
    private static function secretShaped(string $value): bool
    {
        return strlen($value) >= 8 && preg_match('/[\s\\\\]|^\//', $value) !== 1
            && (strlen($value) >= 16 || preg_match('/\d/', $value) === 1);
    }

    /**
     * @param  array<mixed>  $config
     * @return list<string>
     */
    private static function secretsIn(array $config, bool $sensitive = false): array
    {
        $found = [];
        foreach ($config as $key => $value) {
            $secret = is_int($key) ? $sensitive : preg_match('/'.self::CONFIG_KEYWORDS.'/i', $key) === 1;
            if (is_array($value)) {
                array_push($found, ...self::secretsIn($value, $secret));
            } elseif ($secret && is_string($value) && self::secretShaped($value)) {
                $found[] = $value;
            }
        }

        return $found;
    }
}
