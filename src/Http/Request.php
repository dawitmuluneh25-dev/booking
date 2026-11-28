<?php

declare(strict_types=1);

namespace App\Http;

/**
 * Immutable representation of the incoming HTTP request.
 *
 * Nothing here trusts client-supplied authority: role, identity and ownership
 * must always be resolved server-side from the session.
 */
final class Request
{
    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     * @param array<string, mixed> $server
     * @param array<string, mixed> $cookies
     */
    private function __construct(
        public readonly string $method,
        public readonly string $path,
        private readonly array $query,
        private readonly array $body,
        private readonly array $server,
        private readonly array $cookies,
    ) {
    }

    public static function capture(): self
    {
        $rawMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $method = is_string($rawMethod) ? strtoupper($rawMethod) : 'GET';

        $rawUri = $_SERVER['REQUEST_URI'] ?? '/';
        $uri = is_string($rawUri) ? $rawUri : '/';
        $path = parse_url($uri, PHP_URL_PATH);

        return new self(
            $method,
            self::normalizePath(is_string($path) ? $path : '/'),
            $_GET,
            $_POST,
            $_SERVER,
            $_COOKIE,
        );
    }

    /**
     * Build a request without touching PHP superglobals. Used by tests.
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     * @param array<string, mixed> $server
     * @param array<string, mixed> $cookies
     */
    public static function create(
        string $method,
        string $path,
        array $query = [],
        array $body = [],
        array $server = [],
        array $cookies = [],
    ): self {
        return new self(
            strtoupper($method),
            self::normalizePath($path),
            $query,
            $body,
            $server,
            $cookies,
        );
    }

    public static function normalizePath(string $path): string
    {
        $path = '/' . ltrim($path, '/');
        $path = preg_replace('#/+#', '/', $path) ?? '/';

        return $path === '/' ? '/' : rtrim($path, '/');
    }

    public function isPost(): bool
    {
        return $this->method === 'POST';
    }

    /**
     * RFC 9110 §9.3.2: HEAD is GET without the body.
     *
     * Monitors reach for HEAD by default, so a site that answers 405 to HEAD is a
     * site that reports itself down while it is serving every page normally.
     */
    public function isHead(): bool
    {
        return $this->method === 'HEAD';
    }

    /**
     * Read a trimmed string from the body first, then the query string.
     */
    public function input(string $key, ?string $default = null): ?string
    {
        $value = $this->body[$key] ?? $this->query[$key] ?? null;

        if (is_string($value)) {
            $value = trim($value);

            return $value === '' ? $default : $value;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return $default;
    }

    /**
     * Untrimmed value for fields where whitespace is significant (passwords).
     */
    public function raw(string $key): ?string
    {
        $value = $this->body[$key] ?? $this->query[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        return array_merge($this->query, $this->body);
    }

    /**
     * One raw entry from PHP's own upload table.
     *
     * Files are not merged into `body` because they are not input: they are bytes
     * the application must inspect before it trusts a single attribute of them.
     * Returning the raw array keeps that decision with `UploadedFile`, where the
     * validation lives, instead of in the transport object.
     *
     * @return array<string, mixed>
     */
    public function file(string $key): array
    {
        $entry = $_FILES[$key] ?? null;

        return is_array($entry) ? $entry : [];
    }

    public function header(string $name): ?string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        $value = $this->server[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function cookie(string $name): ?string
    {
        $value = $this->cookies[$name] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function ip(): string
    {
        $remote = $this->server['REMOTE_ADDR'] ?? '0.0.0.0';

        return is_string($remote) && $remote !== '' ? $remote : '0.0.0.0';
    }

    /**
     * Whether the request arrived over TLS.
     *
     * `X-Forwarded-Proto` is believed without asking who sent it, because the only decision it
     * feeds is whether the `Strict-Transport-Security` header is emitted — a client that lies
     * about its own transport gains an HSTS header for itself and nothing else.
     *
     * It must stay that way. This answer must never gate an authorisation decision, a redirect to
     * a protected page, or the `Secure` flag on a cookie: those come from configuration
     * (`APP_URL`, `SESSION_SECURE`) or from the server's own `HTTPS` value, none of which a
     * client can set. Routing one of them through this method would turn a spoofable header into
     * an access-control decision.
     */
    public function isSecure(): bool
    {
        $https = $this->server['HTTPS'] ?? null;

        return (is_string($https) && $https !== '' && strtolower($https) !== 'off')
            || $this->header('X-Forwarded-Proto') === 'https';
    }

    public function wantsJson(): bool
    {
        $accept = $this->header('Accept');

        return $accept !== null && str_contains($accept, 'application/json');
    }
}
