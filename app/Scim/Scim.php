<?php

namespace App\Scim;

use App\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class Scim
{
    public const string CONTENT_TYPE = 'application/scim+json';

    public const string USER = 'urn:ietf:params:scim:schemas:core:2.0:User';

    public const string GROUP = 'urn:ietf:params:scim:schemas:core:2.0:Group';

    public const string ENTERPRISE_USER = 'urn:ietf:params:scim:schemas:extension:enterprise:2.0:User';

    public const string LIST = 'urn:ietf:params:scim:api:messages:2.0:ListResponse';

    public const string PATCH = 'urn:ietf:params:scim:api:messages:2.0:PatchOp';

    public const string ERROR = 'urn:ietf:params:scim:api:messages:2.0:Error';

    public const string SERVICE_PROVIDER_CONFIG = 'urn:ietf:params:scim:schemas:core:2.0:ServiceProviderConfig';

    public const string RESOURCE_TYPE = 'urn:ietf:params:scim:schemas:core:2.0:ResourceType';

    public const string SCHEMA = 'urn:ietf:params:scim:schemas:core:2.0:Schema';

    public const int MAX_RESULTS = 200;

    public const int RATE_LIMIT = 1200;

    // By id, not slug: the IdP keeps this URL and a slug can change.
    public static function baseUrl(Workspace $workspace): string
    {
        return rtrim((string) config('app.url'), '/').'/scim/v2/'.$workspace->id;
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     */
    public static function json(array $body, int $status = 200, array $headers = []): JsonResponse
    {
        return response()->json($body, $status, ['Content-Type' => self::CONTENT_TYPE, ...$headers], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** @param  array<string, string>  $headers */
    public static function error(int $status, string $detail, ?string $scimType = null, array $headers = []): JsonResponse
    {
        return self::json(array_filter([
            'schemas' => [self::ERROR],
            'status' => (string) $status,
            'scimType' => $scimType,
            'detail' => $detail,
        ], fn ($v) => $v !== null), $status, $headers);
    }

    public static function renderException(Throwable $e, Request $request): ?JsonResponse
    {
        if (! $request->is('scim/*')) {
            return null;
        }

        return match (true) {
            $e instanceof ValidationException => self::error(400, $e->getMessage(), 'invalidValue'),
            $e instanceof HttpExceptionInterface => self::error($e->getStatusCode(), match ($e->getStatusCode()) {
                404 => 'There’s nothing at '.$request->method().' /'.$request->path().'.',
                405 => $request->method().' isn’t allowed on /'.$request->path().'.',
                default => $e->getMessage() ?: 'That didn’t work.',
            }, null, $e->getHeaders()),
            default => self::error(500, config('app.debug')
                ? $e::class.': '.$e->getMessage()
                : 'Something went wrong on our side. Try again in a minute.'),
        };
    }

    public static function bool(mixed $value, bool $default = true): bool
    {
        return match (true) {
            is_bool($value) => $value,
            is_string($value) && in_array(strtolower(trim($value)), ['true', '1'], true) => true,
            is_string($value) && in_array(strtolower(trim($value)), ['false', '0'], true) => false,
            is_int($value) => $value !== 0,
            default => $default,
        };
    }
}
