<?php

namespace App\Scim;

use Illuminate\Http\JsonResponse;
use RuntimeException;

final class ScimException extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $detail,
        public readonly ?string $scimType = null,
    ) {
        parent::__construct($detail);
    }

    public static function invalidValue(string $detail): self
    {
        return new self(400, $detail, 'invalidValue');
    }

    public static function invalidSyntax(string $detail): self
    {
        return new self(400, $detail, 'invalidSyntax');
    }

    public static function invalidFilter(string $detail): self
    {
        return new self(400, $detail, 'invalidFilter');
    }

    public static function invalidPath(string $detail): self
    {
        return new self(400, $detail, 'invalidPath');
    }

    public static function noTarget(string $detail): self
    {
        return new self(400, $detail, 'noTarget');
    }

    public static function uniqueness(string $detail): self
    {
        return new self(409, $detail, 'uniqueness');
    }

    public static function notFound(string $detail): self
    {
        return new self(404, $detail);
    }

    public function render(): JsonResponse
    {
        return Scim::error($this->status, $this->detail, $this->scimType);
    }
}
