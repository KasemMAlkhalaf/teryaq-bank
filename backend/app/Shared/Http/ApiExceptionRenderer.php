<?php

namespace App\Shared\Http;

use App\Shared\Exceptions\DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Turns any exception thrown under /api into the standard error shape:
 * {"error": {"code", "message", "details"}}. Codes are stable strings the
 * apps can switch on; messages are Arabic and safe to show to users.
 * Internal details (traces, SQL) never leave the server outside debug mode.
 */
final class ApiExceptionRenderer
{
    public function __invoke(Throwable $e, Request $request): ?JsonResponse
    {
        if (! $request->is('api/*')) {
            return null;
        }

        [$status, $code, $message, $details] = match (true) {
            $e instanceof ValidationException => [422, 'validation_failed', 'البيانات المدخلة غير صحيحة.', $e->errors()],
            $e instanceof AuthenticationException => [401, 'unauthenticated', 'يجب تسجيل الدخول.', null],
            $e instanceof AuthorizationException,
            $e instanceof AccessDeniedHttpException => [403, 'forbidden', 'ليس لديك صلاحية لهذا الإجراء.', null],
            $e instanceof ModelNotFoundException,
            $e instanceof NotFoundHttpException => [404, 'not_found', 'العنصر المطلوب غير موجود.', null],
            $e instanceof ThrottleRequestsException => [429, 'too_many_requests', 'طلبات كثيرة، حاول بعد قليل.', null],
            $e instanceof DomainException => [$e->status, $e->errorCode, $e->getMessage(), $e->details],
            $e instanceof HttpExceptionInterface => [$e->getStatusCode(), 'http_error', $e->getMessage() ?: 'تعذّر تنفيذ الطلب.', null],
            default => [500, 'server_error', 'حدث خطأ غير متوقع.', null],
        };

        $body = ['code' => $code, 'message' => $message];
        if ($details !== null && $details !== []) {
            $body['details'] = $details;
        }
        if ($status === 500 && config('app.debug')) {
            $body['debug'] = ['exception' => $e::class, 'message' => $e->getMessage()];
        }

        $headers = $e instanceof HttpExceptionInterface ? $e->getHeaders() : [];

        return response()->json(['error' => $body], $status, $headers, ApiResponse::JSON_FLAGS);
    }
}
