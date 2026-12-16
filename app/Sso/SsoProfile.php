<?php

namespace App\Sso;

final class SsoProfile
{
    /**
     * @param  list<string>  $groups
     */
    public function __construct(
        public readonly string $subject,
        public readonly string $email,
        public readonly ?string $name,
        public readonly array $groups,
    ) {}

    public function domain(): string
    {
        $at = strrpos($this->email, '@');

        return $at === false ? '' : strtolower(substr($this->email, $at + 1));
    }

    /** @return list<string> */
    public static function groupsFrom(mixed $value): array
    {
        $values = is_array($value) ? $value : (is_string($value) ? [$value] : []);
        $out = [];
        foreach ($values as $item) {
            if (! is_string($item) && ! is_int($item)) {
                continue;
            }
            $item = trim((string) $item);
            if ($item !== '') {
                $out[] = $item;
            }
        }

        return array_values(array_unique($out));
    }

    public static function normalizeEmail(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = $value[0] ?? null;
        }
        if (! is_string($value)) {
            return null;
        }
        $email = strtolower(trim($value));

        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : null;
    }
}
