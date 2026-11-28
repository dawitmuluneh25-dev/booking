<?php

declare(strict_types=1);

namespace App\Http;

use App\Support\Logger;
use App\Support\View;
use Throwable;

/**
 * Turns a Request into a Response and guarantees a safe error path.
 */
final class Kernel
{
    /**
     * @param string $templateRoot Absolute path to the template directory.
     *
     * The kernel needs it to choose between `errors/404` and `errors/500`, and it used to work
     * that path out with `dirname(__DIR__, 2)`. That made the HTTP layer depend on where the file
     * happens to sit in the tree: the class could not be used outside this layout, and a test
     * that wanted a different template directory had to fake the filesystem. Passing it in keeps
     * the dependency visible in the constructor, next to `View`, which already takes the same
     * directory.
     */
    public function __construct(
        private readonly Router $router,
        private readonly View $view,
        private readonly Logger $logger,
        private readonly string $templateRoot,
        private readonly bool $debug = false,
        private readonly string $requestId = '',
    ) {
    }

    public function handle(Request $request): Response
    {
        // Bound before anything is dispatched, so a log line written by a controller, a repository
        // or the unhandled-exception path below all carry the same id — and that id is the one the
        // response returns. A correlation id that is only written on the error path cannot correlate
        // anything; it has to be on every record to be worth the header.
        if ($this->requestId !== '') {
            $this->logger->withRequestId($this->requestId);
        }

        try {
            $response = $this->router->dispatch($request);
        } catch (HttpException $exception) {
            $response = $this->errorResponse(
                $exception->status,
                $exception->getMessage(),
                $exception->headers,
            );
        } catch (Throwable $exception) {
            $this->logger->error('unhandled_exception', [
                'type' => $exception::class,
                'message' => $exception->getMessage(),
                'location' => $exception->getFile() . ':' . $exception->getLine(),
            ]);

            $response = $this->errorResponse(
                500,
                $this->debug ? $exception->getMessage() : 'Something went wrong. Please try again later.',
            );
        }

        $response = $this->withSecurityHeaders($response, $request->isSecure());

        // Returned on every response, including the 500. The person reporting a problem reads this
        // value off the page or the network tab, and it is the only thing that turns "it broke
        // yesterday" into one specific log record.
        if ($this->requestId !== '') {
            $response = $response->withHeader('X-Request-Id', $this->requestId);
        }

        // Stripped here rather than in the router so that every response — the
        // health check, a rendered page, a 404, a 500 — obeys the same rule.
        if ($request->isHead()) {
            return $response->withoutBody();
        }

        return $response;
    }

    /** @param array<string, string> $headers */
    private function errorResponse(int $status, string $message, array $headers = []): Response
    {
        $template = 'errors/' . $status;
        if (!is_file($this->templateRoot . '/' . $template . '.php')) {
            $template = 'errors/500';
        }

        $html = $this->view->render($template, [
            'title' => $status . ' — ' . $this->title($status),
            'status' => $status,
            'message' => $message,
        ]);

        return Response::html($html, $status, $headers);
    }

    private function title(int $status): string
    {
        return match ($status) {
            400 => 'Bad request',
            403 => 'Forbidden',
            404 => 'Not found',
            405 => 'Method not allowed',
            419 => 'Session expired',
            429 => 'Too many requests',
            503 => 'Temporarily unavailable',
            default => 'Server error',
        };
    }

    private function withSecurityHeaders(Response $response, bool $secure): Response
    {
        $policy = implode('; ', [
            "default-src 'self'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'none'",
            "img-src 'self' data:",
            "style-src 'self'",
            "script-src 'self'",
            "connect-src 'self'",
            "manifest-src 'self'",
            "worker-src 'self'",
        ]);

        $response = $response
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->withHeader('Permissions-Policy', 'geolocation=(), microphone=(), camera=()')
            ->withHeader('Cross-Origin-Opener-Policy', 'same-origin')
            ->withHeader('Content-Security-Policy', $policy);

        if ($secure) {
            $response = $response->withHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }
}
