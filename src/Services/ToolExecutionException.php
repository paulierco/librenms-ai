<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use RuntimeException;
use Throwable;

/**
 * Typed Tool Execution Error Taxonomy (v2.22.4 — P1 3.5).
 *
 * Distinguishes authorization failures from availability failures so fallback logic
 * NEVER falls back to an alternate backend (e.g. MCP) when access is denied.
 *
 * Error categories:
 *   - UNAUTHORIZED      : Missing/invalid credentials or HTTP 401 (NEVER fall back)
 *   - FORBIDDEN         : RBAC / device / tool permission denied or HTTP 403 (NEVER fall back)
 *   - NOT_FOUND         : Target resource does not exist or HTTP 404 (NEVER fall back)
 *   - TOOL_UNAVAILABLE  : Tool unsupported/not implemented or backend unreachable (FALLBACK ELIGIBLE)
 *   - TIMEOUT           : Transport or query timeout, HTTP 408/504 (FALLBACK ELIGIBLE)
 *   - INVALID_ARGUMENTS : Missing/malformed tool parameters, HTTP 400/422, JSON-RPC -32602 (NEVER fall back)
 *   - INTERNAL_ERROR    : Unexpected server/DB/runtime failure, HTTP 500 (NEVER fall back)
 */
final class ToolExecutionException extends RuntimeException
{
    public const UNAUTHORIZED = 'UNAUTHORIZED';
    public const FORBIDDEN = 'FORBIDDEN';
    public const NOT_FOUND = 'NOT_FOUND';
    public const TOOL_UNAVAILABLE = 'TOOL_UNAVAILABLE';
    public const TIMEOUT = 'TIMEOUT';
    public const INVALID_ARGUMENTS = 'INVALID_ARGUMENTS';
    public const INTERNAL_ERROR = 'INTERNAL_ERROR';

    private readonly string $errorCategory;
    private readonly ?int $httpStatus;

    public function __construct(
        string $errorCategory,
        string $message,
        ?int $httpStatus = null,
        ?Throwable $previous = null
    ) {
        $this->errorCategory = $errorCategory;
        $this->httpStatus = $httpStatus;
        $code = $httpStatus ?? match ($errorCategory) {
            self::UNAUTHORIZED => 401,
            self::FORBIDDEN => 403,
            self::NOT_FOUND => 404,
            self::INVALID_ARGUMENTS => 400,
            self::TIMEOUT => 504,
            self::TOOL_UNAVAILABLE => 503,
            default => 500,
        };
        parent::__construct($message, $code, $previous);
    }

    public function getErrorCategory(): string
    {
        return $this->errorCategory;
    }

    public function getHttpStatus(): ?int
    {
        return $this->httpStatus;
    }

    public function isAuthorizationError(): bool
    {
        return in_array($this->errorCategory, [self::UNAUTHORIZED, self::FORBIDDEN], true);
    }

    /**
     * ONLY availability-related failures (TOOL_UNAVAILABLE, TIMEOUT) permit fallback
     * to another implementation. Authorization, argument, not-found, and internal errors
     * MUST terminate the operation.
     */
    public function isFallbackEligible(): bool
    {
        return in_array($this->errorCategory, [self::TOOL_UNAVAILABLE, self::TIMEOUT], true);
    }

    public static function unauthorized(string $message, ?int $httpStatus = 401, ?Throwable $previous = null): self
    {
        return new self(self::UNAUTHORIZED, $message, $httpStatus, $previous);
    }

    public static function forbidden(string $message, ?int $httpStatus = 403, ?Throwable $previous = null): self
    {
        return new self(self::FORBIDDEN, $message, $httpStatus, $previous);
    }

    public static function notFound(string $message, ?int $httpStatus = 404, ?Throwable $previous = null): self
    {
        return new self(self::NOT_FOUND, $message, $httpStatus, $previous);
    }

    public static function toolUnavailable(string $message, ?int $httpStatus = 503, ?Throwable $previous = null): self
    {
        return new self(self::TOOL_UNAVAILABLE, $message, $httpStatus, $previous);
    }

    public static function timeout(string $message, ?int $httpStatus = 504, ?Throwable $previous = null): self
    {
        return new self(self::TIMEOUT, $message, $httpStatus, $previous);
    }

    public static function invalidArguments(string $message, ?int $httpStatus = 400, ?Throwable $previous = null): self
    {
        return new self(self::INVALID_ARGUMENTS, $message, $httpStatus, $previous);
    }

    public static function internalError(string $message, ?int $httpStatus = 500, ?Throwable $previous = null): self
    {
        return new self(self::INTERNAL_ERROR, $message, $httpStatus, $previous);
    }

    /**
     * Classifies an HTTP status code into a typed ToolExecutionException.
     */
    public static function fromHttpStatus(int $status, string $message): self
    {
        return match (true) {
            $status === 401 => self::unauthorized($message, 401),
            $status === 403 => self::forbidden($message, 403),
            $status === 404 => self::notFound($message, 404),
            $status === 400 || $status === 422 => self::invalidArguments($message, $status),
            $status === 408 || $status === 504 => self::timeout($message, $status),
            $status === 501 || $status === 502 || $status === 503 => self::toolUnavailable($message, $status),
            default => self::internalError($message, $status),
        };
    }

    /**
     * Classifies a JSON-RPC / MCP error object into a typed ToolExecutionException.
     *
     * @param array<string, mixed> $errorObj
     */
    public static function fromMcpError(array $errorObj, string $method = ''): self
    {
        $code = (int) ($errorObj['code'] ?? 0);
        $msg = (string) ($errorObj['message'] ?? json_encode($errorObj));
        $data = is_array($errorObj['data'] ?? null) ? $errorObj['data'] : [];
        $dataStatus = isset($data['http_status']) ? (int) $data['http_status'] : (isset($data['status']) ? (int) $data['status'] : null);
        $dataCode = strtoupper(trim((string) ($data['error_code'] ?? $data['code'] ?? '')));
        $prefix = $method !== '' ? "MCP error ({$method}): " : 'MCP error: ';

        if ($dataCode === self::UNAUTHORIZED || $dataStatus === 401 || $code === 401 || $code === -32001) {
            return self::unauthorized($prefix.$msg, 401);
        }
        if ($dataCode === self::FORBIDDEN || $dataStatus === 403 || $code === 403 || $code === -32003) {
            return self::forbidden($prefix.$msg, 403);
        }
        if ($dataCode === self::NOT_FOUND || $dataStatus === 404 || $code === 404) {
            return self::notFound($prefix.$msg, 404);
        }
        if ($code === -32601 || $dataCode === self::TOOL_UNAVAILABLE || $dataStatus === 503) {
            return self::toolUnavailable($prefix.$msg, $dataStatus ?? 503);
        }
        if ($code === -32602 || $dataCode === self::INVALID_ARGUMENTS || $dataStatus === 400 || $dataStatus === 422) {
            return self::invalidArguments($prefix.$msg, $dataStatus ?? 400);
        }
        if ($dataCode === self::TIMEOUT || $dataStatus === 504 || $dataStatus === 408) {
            return self::timeout($prefix.$msg, $dataStatus ?? 504);
        }

        // Fallback check on structured error message for auth denials
        if (self::messageIndicatesAuthFailure($msg, 'unauthorized')) {
            return self::unauthorized($prefix.$msg, 401);
        }
        if (self::messageIndicatesAuthFailure($msg, 'forbidden')) {
            return self::forbidden($prefix.$msg, 403);
        }

        return self::internalError($prefix.$msg, $dataStatus ?? 500);
    }

    /**
     * Inspects a successful (HTTP 200) tool/MCP response payload for embedded authorization
     * errors (e.g. `isError: true` or JSON body containing 401/403/FORBIDDEN/UNAUTHORIZED).
     *
     * @param array<string, mixed> $result
     */
    public static function inspectToolResult(array $result): ?self
    {
        $text = trim((string) ($result['text'] ?? ''));
        $isError = ! empty($result['isError']);
        if ($text === '') {
            return null;
        }

        // Check structured JSON payload inside text
        $decoded = json_decode($text, true);
        if (is_array($decoded)) {
            $errCode = strtoupper(trim((string) ($decoded['error_code'] ?? $decoded['code'] ?? '')));
            $status = isset($decoded['status']) && is_numeric($decoded['status']) ? (int) $decoded['status']
                : (isset($decoded['http_status']) && is_numeric($decoded['http_status']) ? (int) $decoded['http_status'] : null);
            $errText = (string) ($decoded['error'] ?? $decoded['message'] ?? $text);

            if ($errCode === self::UNAUTHORIZED || $status === 401) {
                return self::unauthorized($errText, 401);
            }
            if ($errCode === self::FORBIDDEN || $status === 403) {
                return self::forbidden($errText, 403);
            }
        }

        if ($isError) {
            if (self::messageIndicatesAuthFailure($text, 'unauthorized')) {
                return self::unauthorized($text, 401);
            }
            if (self::messageIndicatesAuthFailure($text, 'forbidden')) {
                return self::forbidden($text, 403);
            }
        }

        return null;
    }

    /**
     * Classifies any Throwable into a typed ToolExecutionException.
     */
    public static function classify(Throwable $e): self
    {
        if ($e instanceof self) {
            return $e;
        }

        // Detect Laravel / Symfony typed authorization/permission exceptions by class name
        $cls = strtolower($e::class);
        if (str_contains($cls, 'authenticationexception') || str_contains($cls, 'unauthorized')) {
            return self::unauthorized($e->getMessage(), 401, $e);
        }
        if (str_contains($cls, 'authorizationexception') || str_contains($cls, 'accessdenied') || str_contains($cls, 'forbidden') || str_contains($cls, 'permission')) {
            return self::forbidden($e->getMessage(), 403, $e);
        }

        $code = (int) $e->getCode();
        $msg = $e->getMessage();

        if ($code === 401 || self::messageIndicatesAuthFailure($msg, 'unauthorized')) {
            return self::unauthorized($msg, 401, $e);
        }
        if ($code === 403 || self::messageIndicatesAuthFailure($msg, 'forbidden')) {
            return self::forbidden($msg, 403, $e);
        }
        if ($code === 404 || preg_match('/\bnot\s+found\b/i', $msg) === 1) {
            return self::notFound($msg, 404, $e);
        }
        if ($code === 408 || $code === 504 || preg_match('/\b(?:timed?\s*out|timeout|deadline\s+exceeded)\b/i', $msg) === 1) {
            return self::timeout($msg, $code ?: 504, $e);
        }
        if ($code === 501 || $code === 502 || $code === 503 || preg_match('/\b(?:unsupported\s+native\s+tool|not\s+available|unavailable|connection\s+failed|could\s+not\s+connect)\b/i', $msg) === 1) {
            return self::toolUnavailable($msg, $code ?: 503, $e);
        }
        if ($code === 400 || $code === 422 || preg_match('/\b(?:requires\s+a?\s*valid|is\s+required|invalid\s+argument)\b/i', $msg) === 1) {
            return self::invalidArguments($msg, $code ?: 400, $e);
        }

        return self::internalError($msg, $code >= 400 && $code < 600 ? $code : 500, $e);
    }

    private static function messageIndicatesAuthFailure(string $msg, string $kind): bool
    {
        if ($kind === 'unauthorized') {
            return preg_match('/\b(?:401|unauthorized|unauthenticated|invalid\s+(?:token|api\s*key|credentials)|authentication\s+required)\b/i', $msg) === 1;
        }

        return preg_match('/\b(?:403|forbidden|access\s+denied|permission\s+denied|insufficient\s+(?:permissions|privileges|scope)|not\s+authorized)\b/i', $msg) === 1;
    }
}
