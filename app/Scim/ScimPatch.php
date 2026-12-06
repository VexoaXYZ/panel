<?php

namespace App\Scim;

final class ScimPatch
{
    private const array READ_ONLY = ['id', 'meta', 'schemas', 'groups'];

    /**
     * @param  array<string, mixed>  $resource
     * @param  array<string, mixed>  $body
     * @param  list<string>  $required
     * @return array<string, mixed>
     */
    public static function apply(array $resource, array $body, array $required = []): array
    {
        $operations = ScimFilter::get($body, 'Operations');
        if (! is_array($operations) || ! array_is_list($operations) || $operations === []) {
            throw ScimException::invalidSyntax('A PATCH needs Operations: a list of add, replace and remove operations.');
        }

        foreach ($operations as $n => $operation) {
            if (! is_array($operation)) {
                throw ScimException::invalidSyntax("Operation {$n} isn't an object.");
            }
            $op = strtolower(trim((string) (is_scalar($raw = ScimFilter::get($operation, 'op')) ? $raw : '')));
            if (! in_array($op, ['add', 'replace', 'remove'], true)) {
                throw ScimException::invalidSyntax("Operation {$n} has no op SCIM knows. Use add, replace or remove.");
            }
            $path = ScimFilter::get($operation, 'path');
            $hasValue = ScimFilter::key($operation, 'value') !== null;
            $value = ScimFilter::get($operation, 'value');

            if ($path === null || $path === '') {
                if ($op === 'remove') {
                    throw ScimException::noTarget("Operation {$n} removes without a path. Say which attribute to remove.");
                }
                if (! is_array($value) || (array_is_list($value) && $value !== [])) {
                    throw ScimException::invalidValue("Operation {$n} has no path, so its value has to be an object of attributes.");
                }
                foreach ($value as $name => $attributeValue) {
                    $resource = self::applyNamed($resource, (string) $name, $attributeValue, $op);
                }

                continue;
            }

            if (! is_string($path)) {
                throw ScimException::invalidPath("Operation {$n} has a path that isn't a string.");
            }
            if ($op !== 'remove' && ! $hasValue) {
                throw ScimException::invalidValue("Operation {$n} needs a value.");
            }
            if (self::isSchemaUrn($path) && ! ScimPath::isCore($path)) {
                if ($op === 'remove') {
                    unset($resource[ScimFilter::key($resource, $path) ?? $path]);
                } elseif (is_array($value) && ! array_is_list($value)) {
                    $resource = self::applyNamed($resource, $path, $value, $op);
                } else {
                    throw ScimException::invalidValue("Operation {$n} needs an object of the extension's attributes.");
                }

                continue;
            }
            $parsed = ScimPath::parse($path);
            if (self::readOnly($parsed)) {
                continue;
            }
            if ($op === 'remove' && $parsed->sub === null && $parsed->filter === null
                && array_filter($required, fn (string $name) => $parsed->is($name)) !== []) {
                throw new ScimException(400, "{$parsed->attr} is required, so it can't be removed.", 'mutability');
            }
            $resource = self::at($resource, $parsed, $value, $op);
        }

        return $resource;
    }

    /**
     * @param  array<string, mixed>  $resource
     * @return array<string, mixed>
     */
    private static function applyNamed(array $resource, string $name, mixed $value, string $op): array
    {
        if (self::isSchemaUrn($name) && is_array($value) && ! array_is_list($value)) {
            foreach ($value as $sub => $subValue) {
                $resource = self::applyNamed($resource, ScimPath::isCore($name) ? (string) $sub : $name.':'.$sub, $subValue, $op);
            }

            return $resource;
        }

        $path = ScimPath::parse($name);

        return self::readOnly($path) ? $resource : self::at($resource, $path, $value, $op);
    }

    private static function isSchemaUrn(string $name): bool
    {
        if (! str_starts_with(strtolower($name), 'urn:')) {
            return false;
        }
        if (in_array(strtolower($name), array_map('strtolower', [Scim::USER, Scim::GROUP, Scim::ENTERPRISE_USER]), true)) {
            return true;
        }
        $last = substr($name, (int) strrpos($name, ':') + 1);

        return in_array(strtolower($last), ['user', 'group'], true);
    }

    private static function readOnly(ScimPath $path): bool
    {
        return $path->schema === null && in_array(strtolower($path->attr), self::READ_ONLY, true);
    }

    /**
     * @param  array<string, mixed>  $resource
     * @return array<string, mixed>
     */
    private static function at(array $resource, ScimPath $path, mixed $value, string $op): array
    {
        if ($path->schema === null) {
            return self::in($resource, $path, $value, $op);
        }

        $key = ScimFilter::key($resource, $path->schema) ?? $path->schema;
        $extension = self::in(is_array($resource[$key] ?? null) ? $resource[$key] : [], $path, $value, $op);
        if ($extension === []) {
            unset($resource[$key]);
        } else {
            $resource[$key] = $extension;
        }

        return $resource;
    }

    /**
     * @param  array<array-key, mixed>  $container
     * @return array<array-key, mixed>
     */
    private static function in(array $container, ScimPath $path, mixed $value, string $op): array
    {
        $key = ScimFilter::key($container, $path->attr) ?? $path->attr;
        $current = $container[$key] ?? null;

        if ($path->filter !== null) {
            $items = self::filtered(is_array($current) ? (array_is_list($current) ? $current : [$current]) : [], $path, $value, $op);
            if ($items === []) {
                unset($container[$key]);
            } else {
                $container[$key] = $items;
            }

            return $container;
        }

        if ($path->sub !== null) {
            $container[$key] = self::sub($current, $path->sub, $value, $op);
            if ($container[$key] === null || $container[$key] === []) {
                unset($container[$key]);
            }

            return $container;
        }

        if ($op === 'remove') {
            if ($value !== null && is_array($current) && array_is_list($current)) {
                $remove = is_array($value) && array_is_list($value) ? $value : [$value];
                $current = array_values(array_filter($current, fn ($item) => self::indexOf($item, $remove) === null));
                if ($current === []) {
                    unset($container[$key]);
                } else {
                    $container[$key] = $current;
                }

                return $container;
            }
            unset($container[$key]);

            return $container;
        }

        if ($op === 'add' && is_array($current) && array_is_list($current) && $current !== []) {
            foreach (is_array($value) && array_is_list($value) ? $value : [$value] as $item) {
                $at = self::indexOf($item, $current);
                $current[$at ?? count($current)] = $at !== null && is_array($item) && is_array($current[$at]) ? self::merge($current[$at], $item) : $item;
            }
            $container[$key] = array_values($current);

            return $container;
        }

        if (is_array($value) && ! array_is_list($value) && is_array($current) && ! array_is_list($current)) {
            $container[$key] = self::merge($current, $value);

            return $container;
        }

        $container[$key] = $value;

        return $container;
    }

    /**
     * @param  list<mixed>  $items
     * @return list<mixed>
     */
    private static function filtered(array $items, ScimPath $path, mixed $value, string $op): array
    {
        $filter = (array) $path->filter;
        $matched = false;
        foreach ($items as $i => $item) {
            if (! is_array($item) || ! ScimFilter::matches($filter, $item)) {
                continue;
            }
            $matched = true;
            if ($op === 'remove') {
                if ($path->filterSub === null) {
                    unset($items[$i]);
                } elseif (($subKey = ScimFilter::key($item, $path->filterSub)) !== null) {
                    unset($items[$i][$subKey]);
                }

                continue;
            }
            $items[$i] = self::into($item, $path, $value);
        }

        if (! $matched && $op !== 'remove') {
            $item = [];
            foreach (ScimFilter::equalities($filter) as $name => $equals) {
                if (! str_contains($name, '.')) {
                    $item[$name] = $equals;
                }
            }
            $items[] = self::into($item, $path, $value);
        }

        return array_values($items);
    }

    /**
     * @param  array<array-key, mixed>  $item
     * @return array<array-key, mixed>
     */
    private static function into(array $item, ScimPath $path, mixed $value): array
    {
        if ($path->filterSub !== null) {
            $item[ScimFilter::key($item, $path->filterSub) ?? $path->filterSub] = $value;

            return $item;
        }
        if (! is_array($value) || array_is_list($value)) {
            throw ScimException::invalidValue("A value for {$path->attr}[…] has to be an object of its sub-attributes.");
        }

        return self::merge($item, $value);
    }

    private static function sub(mixed $current, string $sub, mixed $value, string $op): mixed
    {
        if (is_array($current) && array_is_list($current) && $current !== []) {
            if ($op === 'remove') {
                return array_map(function ($item) use ($sub) {
                    if (is_array($item) && ($key = ScimFilter::key($item, $sub)) !== null) {
                        unset($item[$key]);
                    }

                    return $item;
                }, $current);
            }
            $at = 0;
            foreach ($current as $i => $item) {
                if (is_array($item) && Scim::bool(ScimFilter::get($item, 'primary'), false)) {
                    $at = $i;
                    break;
                }
            }
            $item = is_array($current[$at]) ? $current[$at] : [];
            $item[ScimFilter::key($item, $sub) ?? $sub] = $value;
            $current[$at] = $item;

            return $current;
        }

        $current = is_array($current) ? $current : [];
        $key = ScimFilter::key($current, $sub) ?? $sub;
        if ($op === 'remove') {
            unset($current[$key]);
        } else {
            $current[$key] = $value;
        }

        return $current;
    }

    /** @param  array<array-key, mixed>  $list */
    private static function indexOf(mixed $item, array $list): ?int
    {
        $want = self::valueOf($item);
        foreach (array_values($list) as $i => $existing) {
            if ($want !== null ? self::valueOf($existing) === $want : $existing === $item) {
                return $i;
            }
        }

        return null;
    }

    private static function valueOf(mixed $item): ?string
    {
        $value = is_array($item) ? ScimFilter::get($item, 'value') : $item;

        return is_scalar($value) ? mb_strtolower((string) $value) : null;
    }

    /**
     * @param  array<array-key, mixed>  $into
     * @param  array<array-key, mixed>  $from
     * @return array<array-key, mixed>
     */
    private static function merge(array $into, array $from): array
    {
        foreach ($from as $name => $value) {
            $into[is_string($name) ? (ScimFilter::key($into, $name) ?? $name) : $name] = $value;
        }

        return $into;
    }
}
