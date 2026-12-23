<?php
declare(strict_types=1);

namespace Reals\Network;

/** Chyba při volání externího API (HTTP, Graph API, TikTok). */
final class ApiException extends \RuntimeException {
    public function __construct(
        string $message,
        private int $httpCode = 0,
        private string $apiCode = '',
        private bool $transient = false,
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, $httpCode, $previous);
    }

    public function httpCode(): int { return $this->httpCode; }
    public function apiCode(): string { return $this->apiCode; }

    /** Dočasná chyba (síť, 429, 5xx) – má smysl zkusit znovu později. */
    public function isTransient(): bool { return $this->transient; }

    /** Token je neplatný/odvolaný – je nutné účet připojit znovu. */
    public function isAuthError(): bool {
        return $this->httpCode === 401
            || in_array($this->apiCode, ['190', '102', 'invalid_grant', 'access_token_invalid', 'token_expired'], true);
    }
}
