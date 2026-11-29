<?php

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class ApiResponse
{
    public static function success(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status);
    }

    public static function renderException(Response $response, Throwable $exception, Request $request): Response
    {
        if (! $request->is('api', 'api/*') || $response->getStatusCode() < 400) {
            return $response;
        }

        $status = $response->getStatusCode();
        $code = match ($status) {
            400 => 'bad_request',
            401 => 'unauthenticated',
            403 => 'forbidden',
            404 => 'not_found',
            405 => 'method_not_allowed',
            409 => 'conflict',
            422 => $exception instanceof ValidationException ? 'validation_failed' : 'unprocessable_content',
            429 => 'too_many_requests',
            500 => 'internal_error',
            503 => 'service_unavailable',
            default => 'http_'.$status,
        };

        $error = [
            'code' => $code,
            'message' => $exception instanceof ValidationException && $status === 422
                ? 'The given data was invalid.'
                : (Response::$statusTexts[$status] ?? 'Request failed'),
        ];

        if ($exception instanceof ValidationException && $status === 422) {
            $error['fields'] = $exception->errors();
        }

        if ($exception instanceof ApiException) {
            $error = ['code' => $exception->errorCode, 'message' => $exception->getMessage()];
        }

        $headers = $response->headers->all();
        unset($headers['content-type'], $headers['content-length']);

        return response()->json(['error' => $error], $status, $headers);
    }
}
