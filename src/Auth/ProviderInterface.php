<?php
declare(strict_types=1);

namespace Reals\Auth;

interface ProviderInterface {
    public function network(): string;

    /** Jsou zadané přihlašovací údaje aplikace? */
    public function isConfigured(): bool;

    /** Má provider používat PKCE? */
    public function usesPkce(): bool;

    public function authorizeUrl(string $state, string $redirectUri, ?string $codeVerifier): string;

    /**
     * Vymění autorizační kód za tokeny a uloží účty.
     * @return int počet uložených účtů
     * @throws OAuthException|\Reals\Network\ApiException
     */
    public function connect(string $code, string $redirectUri, ?string $codeVerifier): int;
}
