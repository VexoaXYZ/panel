<?php

namespace App\Scim;

final class ScimFilter
{
    private const array CASE_EXACT = ['id', 'externalid'];

    private const array OPERATORS = ['eq', 'ne', 'co', 'sw', 'ew', 'gt', 'ge', 'lt', 'le'];

    /** @var list<array{0: string, 1: mixed}> */
    private array $tokens = [];

    private int $at = 0;

    /** @return array<string, mixed> */
    public static function parse(string $filter): array
    {
        $parser = new self;
        $parser->tokens = self::tokenize($filter);
        if ($parser->tokens === []) {
            throw ScimException::invalidFilter('The filter is empty.');
        }
        $node = $parser->orExpression();
        if ($parser->peek() !== null) {
            throw ScimException::invalidFilter("The filter didn't make sense after ".json_encode($parser->peek()[1]).'.');
        }

        return $node;
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<array-key, mixed>  $resource
     */
    public static function matches(array $node, array $resource): bool
    {
        return match ($node['type']) {
            'and' => self::matches($node['left'], $resource) && self::matches($node['right'], $resource),
            'or' => self::matches($node['left'], $resource) || self::matches($node['right'], $resource),
            'not' => ! self::matches($node['expr'], $resource),
            'has' => self::values($node['path'], $resource) !== [],
            'pr' => array_filter(self::values($node['path'], $resource), fn ($v) => $v !== null && $v !== '' && $v !== []) !== [],
            default => self::compare($node, $resource),
        };
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    public static function equalities(array $node): array
    {
        if ($node['type'] === 'and') {
            return [...self::equalities($node['left']), ...self::equalities($node['right'])];
        }
        /** @var ScimPath|null $path */
        $path = $node['path'] ?? null;
        if ($node['type'] !== 'cmp' || $node['op'] !== 'eq' || $path === null || $path->schema !== null || $path->filter !== null) {
            return [];
        }

        return [$path->attr.($path->sub !== null ? '.'.$path->sub : '') => $node['value']];
    }

    /** @param  array<string, mixed>  $node */
    public static function equalityOn(array $node, string $attr): mixed
    {
        foreach (self::equalities($node) as $name => $value) {
            if (strcasecmp($name, $attr) === 0) {
                return $value;
            }
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $resource
     * @return list<mixed>
     */
    public static function values(ScimPath $path, array $resource): array
    {
        $container = $path->schema !== null ? self::get($resource, $path->schema) : $resource;
        if (! is_array($container)) {
            return [];
        }
        $value = self::get($container, $path->attr);
        if ($value === null) {
            return [];
        }
        $items = is_array($value) && array_is_list($value) ? $value : [$value];

        if ($path->filter !== null) {
            $items = array_values(array_filter($items, fn ($item) => is_array($item) && self::matches($path->filter, $item)));
            if ($path->filterSub === null) {
                return $items;
            }
            $sub = $path->filterSub;
        } else {
            $sub = $path->sub;
        }

        if ($sub === null) {
            return $items;
        }

        return array_values(array_filter(array_map(fn ($item) => is_array($item) ? self::get($item, $sub) : null, $items), fn ($v) => $v !== null));
    }

    /** @param  array<array-key, mixed>  $data */
    public static function get(array $data, string $name): mixed
    {
        $key = self::key($data, $name);

        return $key === null ? null : $data[$key];
    }

    /** @param  array<array-key, mixed>  $data */
    public static function key(array $data, string $name): ?string
    {
        if (array_key_exists($name, $data)) {
            return $name;
        }
        foreach (array_keys($data) as $key) {
            if (is_string($key) && strcasecmp($key, $name) === 0) {
                return $key;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<array-key, mixed>  $resource
     */
    private static function compare(array $node, array $resource): bool
    {
        /** @var ScimPath $path */
        $path = $node['path'];
        $attr = strtolower($path->filterSub ?? $path->sub ?? $path->attr);
        $exact = in_array($attr, self::CASE_EXACT, true) && $path->sub === null && $path->filterSub === null;
        $want = $node['value'];
        $op = $node['op'];

        $hit = false;
        foreach (self::values($path, $resource) as $have) {
            if (is_array($have)) {
                $have = self::get($have, 'value');
            }
            if ($have === null || is_array($have)) {
                continue;
            }
            if (self::compareOne($have, $op === 'ne' ? 'eq' : $op, $want, $exact)) {
                $hit = true;
                break;
            }
        }

        return $op === 'ne' ? ! $hit : $hit;
    }

    private static function compareOne(mixed $have, string $op, mixed $want, bool $exact): bool
    {
        if (is_bool($want) || $want === null) {
            return $op === 'eq' && ($want === null ? $have === null : Scim::bool($have, ! $want) === $want);
        }
        if (is_bool($have)) {
            $have = $have ? 'true' : 'false';
        }
        if ((is_int($want) || is_float($want)) && is_numeric($have)) {
            $diff = (float) $have <=> (float) $want;
        } else {
            $have = (string) $have;
            $want = (string) $want;
            if (! $exact) {
                $have = mb_strtolower($have);
                $want = mb_strtolower($want);
            }
            $diff = strcmp($have, $want);
        }

        return match ($op) {
            'eq' => $diff === 0,
            'co' => str_contains((string) $have, (string) $want),
            'sw' => str_starts_with((string) $have, (string) $want),
            'ew' => str_ends_with((string) $have, (string) $want),
            'gt' => $diff > 0,
            'ge' => $diff >= 0,
            'lt' => $diff < 0,
            'le' => $diff <= 0,
            default => false,
        };
    }

    /** @return list<array{0: string, 1: mixed}> */
    private static function tokenize(string $filter): array
    {
        $tokens = [];
        $length = strlen($filter);
        $i = 0;
        while ($i < $length) {
            $c = $filter[$i];
            if (ctype_space($c)) {
                $i++;

                continue;
            }
            if (in_array($c, ['(', ')', '[', ']'], true)) {
                $tokens[] = [$c, $c];
                $i++;

                continue;
            }
            if ($c === '"') {
                $j = $i + 1;
                while ($j < $length && $filter[$j] !== '"') {
                    $j += $filter[$j] === '\\' ? 2 : 1;
                }
                if ($j >= $length) {
                    throw ScimException::invalidFilter('A quoted value in the filter is never closed.');
                }
                $value = json_decode(substr($filter, $i, $j - $i + 1));
                if (! is_string($value)) {
                    throw ScimException::invalidFilter('A quoted value in the filter isn\'t valid.');
                }
                $tokens[] = ['string', $value];
                $i = $j + 1;

                continue;
            }
            $j = $i;
            while ($j < $length && ! ctype_space($filter[$j]) && ! in_array($filter[$j], ['(', ')', '[', ']', '"'], true)) {
                $j++;
            }
            $tokens[] = ['word', substr($filter, $i, $j - $i)];
            $i = $j;
        }

        return $tokens;
    }

    /** @return array{0: string, 1: mixed}|null */
    private function peek(): ?array
    {
        return $this->tokens[$this->at] ?? null;
    }

    private function peekWord(string $word): bool
    {
        $token = $this->peek();

        return $token !== null && $token[0] === 'word' && strcasecmp((string) $token[1], $word) === 0;
    }

    /** @return array{0: string, 1: mixed} */
    private function next(string $what): array
    {
        $token = $this->peek();
        if ($token === null) {
            throw ScimException::invalidFilter("The filter ends where {$what} should be.");
        }
        $this->at++;

        return $token;
    }

    private function expect(string $kind): void
    {
        $token = $this->next("a {$kind}");
        if ($token[0] !== $kind) {
            throw ScimException::invalidFilter("Expected {$kind} in the filter, not ".json_encode($token[1]).'.');
        }
    }

    /** @return array<string, mixed> */
    private function orExpression(): array
    {
        $node = $this->andExpression();
        while ($this->peekWord('or')) {
            $this->at++;
            $node = ['type' => 'or', 'left' => $node, 'right' => $this->andExpression()];
        }

        return $node;
    }

    /** @return array<string, mixed> */
    private function andExpression(): array
    {
        $node = $this->unary();
        while ($this->peekWord('and')) {
            $this->at++;
            $node = ['type' => 'and', 'left' => $node, 'right' => $this->unary()];
        }

        return $node;
    }

    /** @return array<string, mixed> */
    private function unary(): array
    {
        if ($this->peekWord('not')) {
            $this->at++;
            $this->expect('(');
            $node = $this->orExpression();
            $this->expect(')');

            return ['type' => 'not', 'expr' => $node];
        }
        if (($this->peek()[0] ?? null) === '(') {
            $this->at++;
            $node = $this->orExpression();
            $this->expect(')');

            return $node;
        }

        return $this->comparison();
    }

    /** @return array<string, mixed> */
    private function comparison(): array
    {
        $token = $this->next('an attribute');
        if ($token[0] !== 'word') {
            throw ScimException::invalidFilter('Expected an attribute in the filter, not '.json_encode($token[1]).'.');
        }
        $head = (string) $token[1];
        $filter = null;
        $filterSub = null;
        if (($this->peek()[0] ?? null) === '[') {
            $this->at++;
            $filter = $this->orExpression();
            $this->expect(']');
            $after = $this->peek();
            if ($after !== null && $after[0] === 'word' && str_starts_with((string) $after[1], '.')) {
                $this->at++;
                $filterSub = substr((string) $after[1], 1);
            }
        }

        try {
            $path = ScimPath::fromParts($head, $filter, $filterSub);
        } catch (ScimException $e) {
            throw ScimException::invalidFilter($e->detail);
        }

        $operator = $this->peek();
        $isWord = $operator !== null && $operator[0] === 'word';
        $op = $isWord ? strtolower((string) $operator[1]) : null;

        if ($filter !== null && $filterSub === null && ($op === null || in_array($op, ['and', 'or'], true))) {
            return ['type' => 'has', 'path' => $path];
        }
        if ($op === 'pr') {
            $this->at++;

            return ['type' => 'pr', 'path' => $path];
        }
        if ($op === null || ! in_array($op, self::OPERATORS, true)) {
            throw ScimException::invalidFilter($op === null
                ? "Expected an operator after {$head}."
                : "{$op} isn't a filter operator. Use eq, ne, co, sw, ew, gt, ge, lt, le or pr.");
        }
        $this->at++;

        $value = $this->next('a value');

        return ['type' => 'cmp', 'path' => $path, 'op' => $op, 'value' => match (true) {
            $value[0] === 'string' => $value[1],
            $value[0] === 'word' && strtolower((string) $value[1]) === 'true' => true,
            $value[0] === 'word' && strtolower((string) $value[1]) === 'false' => false,
            $value[0] === 'word' && strtolower((string) $value[1]) === 'null' => null,
            $value[0] === 'word' && is_numeric($value[1]) => str_contains((string) $value[1], '.') ? (float) $value[1] : (int) $value[1],
            default => throw ScimException::invalidFilter('Values in filters are quoted strings, numbers, true, false or null; not '.json_encode($value[1]).'.'),
        }];
    }
}
