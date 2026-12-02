<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        channels: __DIR__ . '/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Deshabilitar CSRF para API
        $middleware->validateCsrfTokens(except: [
            'api/*',
        ]);

        // Registrar alias de middleware
        $middleware->alias([
            'role' => \App\Http\Middleware\RoleMiddleware::class,
            'visor3d.cache' => \App\Http\Middleware\Visor3dCacheHeaders::class,
        ]);

        // CORS para la API
        $middleware->api(prepend: [
            \Illuminate\Http\Middleware\HandleCors::class,
        ]);

        // Throttle global para API (60 requests/min)
        $middleware->api(append: [
            \Illuminate\Routing\Middleware\ThrottleRequests::class . ':60,1',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // API: mensaje claro por estado en vez de "Server Error"; los 5xx llevan una referencia que queda en el log.
        $exceptions->render(function (\Throwable $e, \Illuminate\Http\Request $request) {
            if (!$request->is('api/*') || $e instanceof \Illuminate\Validation\ValidationException) {
                return null;
            }

            $status = match (true) {
                $e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface => $e->getStatusCode(),
                $e instanceof \Illuminate\Database\Eloquent\ModelNotFoundException => 404,
                $e instanceof \Illuminate\Auth\AuthenticationException => 401,
                $e instanceof \Illuminate\Auth\Access\AuthorizationException => 403,
                default => 500,
            };

            // En local se deja la respuesta de depuración de Laravel (trae el error real).
            if ($status >= 500 && config('app.debug')) {
                return null;
            }

            $mensajes = [
                400 => 'La solicitud no es válida.',
                401 => 'Tu sesión expiró o no has iniciado sesión.',
                403 => 'No tienes permiso para hacer esta acción.',
                404 => 'No encontramos lo que buscas.',
                405 => 'Método no permitido para esta ruta.',
                409 => 'La acción choca con el estado actual de los datos.',
                410 => 'Este recurso ya no está disponible.',
                413 => 'El archivo o la información enviada es demasiado grande.',
                419 => 'La sesión expiró. Recarga la página.',
                429 => 'Demasiadas solicitudes. Espera un momento e intenta de nuevo.',
                503 => 'El servicio no está disponible en este momento.',
            ];

            $cuerpo = ['success' => false, 'status' => $status];

            if ($status >= 500) {
                $ref = strtoupper(\Illuminate\Support\Str::random(8));
                \Illuminate\Support\Facades\Log::error("Error API ref {$ref}: " . $e->getMessage(), [
                    'url' => $request->fullUrl(),
                    'exception' => $e,
                ]);
                $cuerpo['message'] = ($mensajes[$status] ?? 'Ocurrió un error interno en el servidor.') . " (ref. {$ref})";
                $cuerpo['ref'] = $ref;
            } else {
                // abort(404, 'texto') conserva su texto; los mensajes por defecto de Symfony (en inglés) se cambian.
                $propio = $e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
                    && !$e instanceof \Symfony\Component\HttpKernel\Exception\NotFoundHttpException
                    && !$e instanceof \Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException
                    ? $e->getMessage() : '';
                $cuerpo['message'] = $propio !== '' ? $propio : ($mensajes[$status] ?? 'No se pudo completar la solicitud.');
            }

            return response()->json($cuerpo, $status, $e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface ? $e->getHeaders() : []);
        });
    })->create();
