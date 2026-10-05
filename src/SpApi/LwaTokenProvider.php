<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Amazon\SpApi;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Inventoros\Plugins\Amazon\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\Amazon\Kit\Exceptions\RateLimited;
use Inventoros\Plugins\Amazon\Kit\Exceptions\TransientError;
use Inventoros\Plugins\Amazon\Kit\Kit;
use Inventoros\Plugins\Amazon\Kit\Support\RetryAfter;

/**
 * Login with Amazon (LWA) access tokens for one connection.
 *
 * A self-authorized private application holds a long-lived refresh token
 * (issued when the seller authorizes the app in Seller Central) plus the
 * app's LWA client id and secret. Every Selling Partner API call needs a
 * short-lived access token (one hour), obtained by exchanging the refresh
 * token:
 *
 *   POST https://api.amazon.com/auth/o2/token
 *   grant_type=refresh_token&refresh_token=...&client_id=...&client_secret=...
 *   -> {"access_token": "Atza|...", "token_type": "bearer", "expires_in": 3600, ...}
 *
 * The access token is cached (encrypted with the application key, never in
 * plain text) until shortly before it expires, so every worker shares one
 * token per connection instead of refreshing per request. The cache key
 * includes a hash of the credentials, so changing them never reuses a
 * token minted for the old ones. A rejected refresh token or client
 * (invalid_grant, invalid_client, unauthorized_client) is a credentials
 * failure: the connection stops until it is tested again.
 */
class LwaTokenProvider
{
    public const TOKEN_URL = 'https://api.amazon.com/auth/o2/token';

    /** Refresh this long before Amazon's expiry, for clock skew and slow requests. */
    public const SKEW_SECONDS = 60;

    public function __construct(
        private readonly int $connectionId,
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly string $refreshToken,
        private readonly int $timeout = 20,
    ) {}

    public function accessToken(): string
    {
        $cached = $this->cached();

        if ($cached !== null) {
            return $cached;
        }

        return $this->refresh();
    }

    /**
     * Drop the cached token (Amazon said it expired or is invalid).
     */
    public function forget(): void
    {
        Cache::forget($this->cacheKey());
    }

    private function refresh(): string
    {
        try {
            $response = Http::asForm()
                ->acceptJson()
                ->timeout($this->timeout)
                ->connectTimeout(min(10, $this->timeout))
                ->withoutRedirecting()
                ->post(self::TOKEN_URL, [
                    'grant_type' => 'refresh_token',
                    'refresh_token' => $this->refreshToken,
                    'client_id' => $this->clientId,
                    'client_secret' => $this->clientSecret,
                ]);
        } catch (ConnectionException) {
            throw new TransientError('Could not reach Login with Amazon to refresh the access token.');
        }

        $body = $response->json();
        $error = is_array($body) ? (string) ($body['error'] ?? '') : '';
        $description = is_array($body) ? $this->clean((string) ($body['error_description'] ?? '')) : '';
        $detail = $description === '' ? '' : " ({$description})";

        if ($response->status() === 429) {
            throw new RateLimited('Login with Amazon asked Inventoros to slow down.', RetryAfter::seconds($response->header('Retry-After'), 5));
        }

        if ($response->serverError()) {
            throw new TransientError("Login with Amazon had a server error (HTTP {$response->status()}).");
        }

        if (in_array($error, ['invalid_grant', 'invalid_client', 'unauthorized_client'], true) || in_array($response->status(), [400, 401, 403], true)) {
            throw new PermanentError(match ($error) {
                'invalid_grant' => "Login with Amazon refused the refresh token{$detail}. It was revoked, expired or belongs to another app: authorize the app again in Seller Central and paste the new refresh token.",
                'invalid_client', 'unauthorized_client' => "Login with Amazon refused the client id or secret{$detail}. Copy them again from the app's LWA credentials in Developer Central.",
                default => "Login with Amazon refused the credentials (HTTP {$response->status()}){$detail}.",
            }, authentication: true);
        }

        $token = is_array($body) ? (string) ($body['access_token'] ?? '') : '';

        if ($token === '') {
            throw new TransientError('Login with Amazon answered without an access token.');
        }

        $lifetime = is_numeric($body['expires_in'] ?? null) ? (int) $body['expires_in'] : 3600;
        $ttl = max(1, $lifetime - self::SKEW_SECONDS);

        Cache::put($this->cacheKey(), Crypt::encryptString((string) json_encode([
            'token' => $token,
            'expires_at' => now()->addSeconds($ttl)->getTimestamp(),
        ])), now()->addSeconds($ttl));

        return $token;
    }

    private function cached(): ?string
    {
        $stored = Cache::get($this->cacheKey());

        if (! is_string($stored)) {
            return null;
        }

        try {
            $value = json_decode(Crypt::decryptString($stored), true);
        } catch (DecryptException) {
            return null;
        }

        if (! is_array($value) || ! is_string($value['token'] ?? null) || (int) ($value['expires_at'] ?? 0) <= now()->getTimestamp()) {
            return null;
        }

        return $value['token'];
    }

    private function cacheKey(): string
    {
        return Kit::key('lwa', $this->connectionId, substr(hash('sha256', $this->clientId.'|'.$this->refreshToken), 0, 16));
    }

    private function clean(string $message): string
    {
        $message = str_replace([$this->refreshToken, $this->clientSecret, $this->clientId], '[redacted]', $message);

        return mb_substr($message, 0, 300);
    }
}
