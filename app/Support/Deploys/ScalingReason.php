<?php

namespace App\Support\Deploys;

/**
 * Why a scaling decision was made, kept as translatable sentences with
 * their values, so the scaling log reads in the language of whoever opens
 * it. `english()` is what's stored in app_scaling_events.reason.
 */
final class ScalingReason
{
    /** @param  list<array{0: string, 1: array<string, string|int|float>}>  $parts */
    private function __construct(public readonly array $parts) {}

    /** @param  array<string, string|int|float>  $values */
    public static function of(string $sentence, array $values = []): self
    {
        return new self([[$sentence, $values]]);
    }

    /**
     * One sentence followed by another.
     *
     * @param  array<string, string|int|float>  $values
     */
    public function then(self|string $sentence, array $values = []): self
    {
        return new self([...$this->parts, ...($sentence instanceof self ? $sentence->parts : [[$sentence, $values]])]);
    }

    public function english(): string
    {
        return $this->render('en');
    }

    /** In the current locale. */
    public function translated(): string
    {
        return $this->render(null);
    }

    /** The sentences without their values: two reasons with the same shape differ only in numbers or names. */
    public function shape(): string
    {
        return implode(' ', array_column($this->parts, 0));
    }

    /**
     * As stored in app_scaling_events.reason_parts.
     *
     * @return list<array{0: string, 1: array<string, string|int|float>}>
     */
    public function toArray(): array
    {
        return $this->parts;
    }

    /**
     * A stored reason; the plain text when there are no parts.
     *
     * @param  mixed  $parts  app_scaling_events.reason_parts
     */
    public static function stored(mixed $parts, string $text): self
    {
        $valid = [];
        foreach (is_array($parts) ? $parts : [] as $part) {
            if (is_array($part) && is_string($part[0] ?? null)) {
                $valid[] = [$part[0], array_filter(is_array($part[1] ?? null) ? $part[1] : [], fn ($v) => is_string($v) || is_int($v) || is_float($v))];
            }
        }

        return $valid === [] ? self::of($text) : new self($valid);
    }

    private function render(?string $locale): string
    {
        return implode(' ', array_map(fn (array $part) => (string) __($part[0], $part[1], $locale), $this->parts));
    }
}
