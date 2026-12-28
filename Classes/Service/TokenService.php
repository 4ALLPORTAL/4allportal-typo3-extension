<?php

declare(strict_types=1);

namespace Fourallportal\Fourallportalext\Service;

/**
 * Issues and validates stateless bearer tokens for the file API.
 *
 * A token is a base64url-encoded JSON payload (fe_user uid, expiry timestamp
 * and a fingerprint of the user's password hash) signed with an HMAC-SHA256
 * based on the TYPO3 encryption key. TYPO3's HashService is not used because it
 * is limited to SHA-1 in v13.4. No server-side session state is required; the
 * connector re-authenticates automatically on 401/403.
 */
final class TokenService
{
    public const DEFAULT_TTL_SECONDS = 3600;
    private const SIGNATURE_CONTEXT = 'fourallportal-api-token-signature';
    private const FINGERPRINT_CONTEXT = 'fourallportal-api-token';
    private const SIGNATURE_LENGTH = 64;

    /**
     * @param string $passwordHash the fe_user's stored password hash, bound
     *                             into the token so it expires on password change
     */
    public function issue(
        int $frontendUserUid,
        string $passwordHash,
        int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
    ): string {
        $payload = (string) json_encode([
            'uid' => $frontendUserUid,
            'exp' => time() + $ttlSeconds,
            'pwf' => $this->passwordFingerprint($passwordHash),
        ]);

        $encodedPayload = $this->base64UrlEncode($payload);

        return $encodedPayload.$this->hmac($encodedPayload, self::SIGNATURE_CONTEXT);
    }

    /**
     * Returns the token payload (`uid` and password fingerprint `pwf`) for a
     * valid token, or null if it is tampered with, malformed or expired.
     *
     * @return array{uid: int, pwf: string}|null
     */
    public function validate(string $token): ?array
    {
        $encodedPayload = substr($token, 0, -self::SIGNATURE_LENGTH);
        $signature = substr($token, -self::SIGNATURE_LENGTH);

        if (!hash_equals($this->hmac($encodedPayload, self::SIGNATURE_CONTEXT), $signature)) {
            return null;
        }

        $payload = json_decode($this->base64UrlDecode($encodedPayload), true, 3);

        if (!is_array($payload)) {
            return null;
        }

        $uid = (int) ($payload['uid'] ?? 0);
        $expiresAt = (int) ($payload['exp'] ?? 0);
        $fingerprint = (string) ($payload['pwf'] ?? '');

        if ($uid <= 0 || '' === $fingerprint || $expiresAt < time()) {
            return null;
        }

        return ['uid' => $uid, 'pwf' => $fingerprint];
    }

    /**
     * Whether the token was issued for the given (current) password hash.
     * A password change rotates the hash and thus invalidates old tokens.
     *
     * @param array<string, mixed> $payload
     */
    public function matchesPassword(array $payload, string $currentPasswordHash): bool
    {
        return hash_equals($this->passwordFingerprint($currentPasswordHash), (string) ($payload['pwf'] ?? ''));
    }

    private function passwordFingerprint(string $passwordHash): string
    {
        // keyed HMAC (encryption key + context) so the fingerprint in the
        // readable token payload leaks nothing about the stored password hash
        return substr($this->hmac($passwordHash, self::FINGERPRINT_CONTEXT), 0, 32);
    }

    private function hmac(string $value, string $context): string
    {
        $secret = ($GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] ?? '').$context;

        return hash_hmac('sha256', $value, $secret);
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $value): string
    {
        return base64_decode(strtr($value, '-_', '+/'), true) ?: '';
    }
}
