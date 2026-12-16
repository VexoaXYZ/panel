<?php

namespace App\Scim;

final class ScimPath
{
    /**
     * @param  array<string, mixed>|null  $filter
     */
    public function __construct(
        public readonly ?string $schema,
        public readonly string $attr,
        public readonly ?string $sub = null,
        public readonly ?array $filter = null,
        public readonly ?string $filterSub = null,
    ) {}

    public const array CORE = [Scim::USER, Scim::GROUP];

    public static function parse(string $path): self
    {
        $path = trim($path);
        if ($path === '') {
            throw ScimException::invalidPath('The path is empty.');
        }

        $open = strpos($path, '[');
        if ($open === false) {
            return self::fromParts($path, null, null);
        }

        $close = strrpos($path, ']');
        if ($close === false || $close < $open) {
            throw ScimException::invalidPath("The path {$path} has a [ without a ].");
        }
        $tail = substr($path, $close + 1);
        if ($tail !== '' && preg_match('/^\.[A-Za-z$][\w$-]*$/', $tail) !== 1) {
            throw ScimException::invalidPath("The path {$path} doesn't end the way SCIM paths do.");
        }

        return self::fromParts(substr($path, 0, $open), ScimFilter::parse(substr($path, $open + 1, $close - $open - 1)), $tail === '' ? null : substr($tail, 1));
    }

    /**
     * @param  array<string, mixed>|null  $filter
     */
    public static function fromParts(string $head, ?array $filter, ?string $filterSub): self
    {
        $head = trim($head);
        $schema = null;
        if (str_starts_with(strtolower($head), 'urn:')) {
            $colon = strrpos($head, ':');
            $schema = substr($head, 0, (int) $colon);
            $head = substr($head, (int) $colon + 1);
            if (self::isCore($schema)) {
                $schema = null;
            }
        }

        [$attr, $sub] = array_pad(explode('.', $head, 2), 2, null);
        foreach ([$attr, $sub] as $name) {
            if ($name !== null && preg_match('/^[A-Za-z$][\w$-]*$/', $name) !== 1) {
                throw ScimException::invalidPath("{$head} isn't an attribute name SCIM allows.");
            }
        }
        if ($filter !== null && $sub !== null) {
            throw ScimException::invalidPath("{$head} can't have a sub-attribute before a filter.");
        }

        return new self($schema, (string) $attr, $sub, $filter, $filterSub);
    }

    public static function isCore(string $schema): bool
    {
        return in_array(strtolower($schema), array_map('strtolower', self::CORE), true);
    }

    public function is(string $attr): bool
    {
        return $this->schema === null && strcasecmp($this->attr, $attr) === 0;
    }
}
