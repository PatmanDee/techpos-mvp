<?php

namespace App\Support\Http;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Context;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * RFC 9457 problem details (application/problem+json) for every API error
 * (ADR 0007). Each document carries the request id so support can find the
 * matching log lines.
 */
final class ProblemDetails
{
    public const string CONTENT_TYPE = 'application/problem+json';

    public const string TYPE_BASE = 'https://zimorbit.co.zw/problems/';

    /**
     * @param  array<string, mixed>  $extra  Extension members, added at the top level.
     * @param  array<string, string>  $headers
     */
    public static function response(
        int $status,
        ?string $title = null,
        ?string $detail = null,
        string $type = 'about:blank',
        array $extra = [],
        array $headers = [],
    ): JsonResponse {
        $body = array_filter([
            'type' => $type,
            'title' => $title ?? self::statusText($status),
            'status' => $status,
            'detail' => $detail,
            'request_id' => Context::get('request_id'),
        ], fn (mixed $value): bool => $value !== null);

        return new JsonResponse(
            $body + $extra,
            $status,
            ['Content-Type' => self::CONTENT_TYPE] + $headers,
        );
    }

    public static function fromThrowable(Throwable $e, bool $debug): JsonResponse
    {
        return match (true) {
            $e instanceof ValidationException => self::response(
                status: $e->status,
                title: __('problems.validation'),
                type: self::TYPE_BASE.'validation',
                extra: ['errors' => $e->errors()],
            ),
            $e instanceof AuthenticationException => self::response(Response::HTTP_UNAUTHORIZED),
            $e instanceof HttpExceptionInterface && $e instanceof HasProblemType => self::response(
                status: $e->getStatusCode(),
                title: $e->problemTitle(),
                detail: self::httpDetail($e, $debug),
                type: self::TYPE_BASE.$e->problemType(),
            ),
            $e instanceof HttpExceptionInterface => self::response(
                status: $e->getStatusCode(),
                detail: self::httpDetail($e, $debug),
                headers: self::stringHeaders($e->getHeaders()),
            ),
            default => self::response(
                status: Response::HTTP_INTERNAL_SERVER_ERROR,
                detail: $debug ? $e::class.': '.$e->getMessage() : null,
            ),
        };
    }

    private static function httpDetail(HttpExceptionInterface $e, bool $debug): ?string
    {
        $message = $e->getMessage();

        if ($message === '' || ($e->getStatusCode() >= 500 && ! $debug)) {
            return null;
        }

        return $message;
    }

    /**
     * @param  array<array-key, mixed>  $headers
     * @return array<string, string>
     */
    private static function stringHeaders(array $headers): array
    {
        $result = [];

        foreach ($headers as $name => $value) {
            if (is_string($name) && (is_string($value) || is_int($value))) {
                $result[$name] = (string) $value;
            }
        }

        return $result;
    }

    private static function statusText(int $status): string
    {
        return Response::$statusTexts[$status] ?? 'Error';
    }
}
