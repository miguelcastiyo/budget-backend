<?php

declare(strict_types=1);

namespace App\Http;

final class Request
{
    /** @var array<string, string> */
    private array $headers;

    /** @var array<string, mixed>|null */
    private ?array $json = null;

    private ?string $id = null;

    /** @param array<string, string> $headers */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly string $rawBody,
        public readonly array $query,
        public readonly array $cookies,
        public readonly array $files,
        private readonly array $post,
        array $headers
    ) {
        $normalized = [];
        foreach ($headers as $name => $value) {
            $normalized[strtolower($name)] = $value;
        }
        $this->headers = $normalized;
    }

    public static function capture(): self
    {
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = (string) parse_url($uri, PHP_URL_PATH);

        $headers = function_exists('getallheaders') ? (getallheaders() ?: []) : [];
        if (!is_array($headers)) {
            $headers = [];
        }
        foreach ($_SERVER as $key => $value) {
            if (!is_string($value) || !str_starts_with($key, 'HTTP_')) {
                continue;
            }
            $name = str_replace('_', '-', strtolower(substr($key, 5)));
            if (!isset($headers[$name])) {
                $headers[$name] = $value;
            }
        }

        return new self(
            method: strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            path: $path,
            rawBody: (string) file_get_contents('php://input'),
            query: $_GET,
            cookies: $_COOKIE,
            files: $_FILES,
            post: $_POST,
            headers: $headers
        );
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function userAgentForStorage(): string
    {
        return mb_strcut(mb_scrub($this->header('User-Agent') ?? '', 'UTF-8'), 0, 255, 'UTF-8');
    }

    /**
     * Correlation ID for logs, error reports and the X-Request-ID response
     * header. Echoes a well-formed incoming X-Request-ID, otherwise generates
     * one. Stable for the lifetime of the request.
     */
    public function id(): string
    {
        if ($this->id !== null) {
            return $this->id;
        }

        $incoming = trim((string) ($this->header('X-Request-ID') ?? ''));
        $this->id = preg_match('/^[A-Za-z0-9._:-]{8,128}$/', $incoming) === 1
            ? $incoming
            : 'req_' . bin2hex(random_bytes(12));

        return $this->id;
    }

    public function json(): array
    {
        if ($this->json !== null) {
            return $this->json;
        }

        if ($this->rawBody === '') {
            $this->json = [];
            return $this->json;
        }

        $decoded = json_decode($this->rawBody, true);
        if (!is_array($decoded)) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Invalid JSON body');
        }

        $this->json = $decoded;
        return $this->json;
    }

    public function input(string $key, mixed $default = null): mixed
    {
        if (array_key_exists($key, $this->post)) {
            return $this->post[$key];
        }

        $json = $this->json();
        return $json[$key] ?? $default;
    }
}
