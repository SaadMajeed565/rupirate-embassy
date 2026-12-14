<?php

declare(strict_types=1);

namespace Rupirate\Embassy\Core;

use DateTimeInterface;

/**
 * Signed, short-lived, one-time agent form action tokens (v0.3).
 *
 * Token = base64url(payload) + "." + base64url(HMAC-SHA256(secret, payload)).
 * Payload is canonical JSON (sorted keys, params as string values, no
 * whitespace, UTF-8) with fields v=3, route, params, method, sub, jti
 * (128-bit random nonce, base64url), exp. The clock and nonce source are
 * injectable for golden files.
 *
 * sub binding: authenticated user => "user:<id>"; guest with a session =>
 * "session:<sha256(session id) hex>" (the raw session id never appears in
 * the token, and cookie-keeping guests can submit); null only when truly
 * stateless. A stateless (sub: null) token presented with a session
 * cookie fails the sub check.
 *
 * Verification is constant-time and checks signature, canonical form, v
 * (unknown v rejected), expiry, route, params, method, and sub. Callers
 * must not surface which check failed (generic 403, no oracle).
 *
 * The token does not authenticate anyone; normal auth, validation, and
 * throttling still apply.
 */
final class ActionToken
{
    /** Stages before the controller: a failure here (401 auth, 429
     *  throttle) must NOT burn the one-time token. The claim happens at
     *  controller entry. */
    public const PRE_CONTROLLER_STAGES = ['auth', 'throttle', 'pre_controller'];

    /** Longest allowed token lifetime: one-time form tokens are short-lived. */
    public const MAX_TTL = 86400;

    private function __construct()
    {
    }

    /**
     * Token subject binding. $userId may be int|string (0 / "0" count as
     * an authenticated user, as in the reference).
     */
    public static function subFor(mixed $userId = null, ?string $sessionId = null): ?string
    {
        if ($userId !== null) {
            return 'user:' . Compat::pyStr($userId);
        }
        if ($sessionId !== null && $sessionId !== '') {
            return 'session:' . hash('sha256', $sessionId);
        }

        return null;
    }

    /**
     * Issue a token. Options: now (int|DateTimeInterface), clock
     * (callable(): int|DateTimeInterface, overrides now), ttl (seconds,
     * default 900), sub (?string; when non-null it wins over
     * user_id/session_id, as in the reference), user_id, session_id,
     * nonce (base64url string of 16 bytes), nonce_bytes (raw 16 bytes),
     * nonce_source (callable(): base64url string; overrides nonce).
     *
     * @param array<string, mixed> $params route parameters (stringified)
     * @param array<string, mixed> $opts
     */
    public static function issue(string $secret, string $route, array $params, string $method, array $opts = []): string
    {
        if ($secret === '') {
            throw new NymlError('a secret is required to sign agent form tokens');
        }
        $ttl = (int) ($opts['ttl'] ?? Nyml::DEFAULT_TOKEN_TTL);
        if ($ttl <= 0 || $ttl > self::MAX_TTL) {
            throw new NymlError(
                'token ttl must be between 1 and '.self::MAX_TTL." seconds, got {$ttl}"
            );
        }
        $exp = self::nowSeconds($opts) + $ttl;
        $payload = self::canonicalPayload(
            $route,
            $params,
            $method,
            $exp,
            self::resolveSub($opts),
            self::nonceB64($opts),
        );
        $sig = hash_hmac('sha256', $payload, $secret, true);

        return self::b64($payload) . '.' . self::b64($sig);
    }

    /**
     * Boolean verify, mirroring the reference verify_action_token().
     * Options: now, clock, sub, user_id, session_id, plus claim (bool) +
     * claim_store (ClaimStore) + stage to also claim the jti (one-time
     * use); a reused token then verifies false. A valid token at a
     * pre-controller stage (auth/throttle) is still reported as verified
     * but is deliberately not claimed, matching claim()'s "not_claimed".
     *
     * @param array<string, mixed> $params
     * @param array<string, mixed> $opts
     */
    public static function verify(?string $token, ?string $secret, string $route, array $params, string $method, array $opts = []): bool
    {
        if (! empty($opts['claim'])) {
            $store = $opts['claim_store'] ?? $opts['claimStore'] ?? null;
            if (! $store instanceof ClaimStore) {
                return false;
            }

            return in_array(self::claimInternal(
                $token,
                $secret,
                $route,
                $params,
                $method,
                $store,
                $opts,
            ), ['ok', 'not_claimed'], true);
        }

        return self::decodeVerified($token, $secret, $route, $params, $method, $opts) !== null;
    }

    /**
     * Verify, then (at controller stage) atomically claim the jti.
     * Returns "ok" (verified and claimed), "not_claimed" (verified but a
     * pre-controller stage, e.g. auth/throttle, so the token is not
     * burned), "reused" (already claimed -> 409), or "invalid" (generic
     * 403). There is deliberately no release: validation failure and
     * server error both keep the claim; the 422 response carries a fresh
     * token instead.
     *
     * Options: now, clock, sub, user_id, session_id, stage.
     *
     * @param array<string, mixed> $params
     * @param array<string, mixed> $opts
     */
    public static function claim(
        ?string $token,
        ?string $secret,
        string $route,
        array $params,
        string $method,
        ClaimStore $store,
        array $opts = [],
    ): string {
        return self::claimInternal($token, $secret, $route, $params, $method, $store, $opts);
    }

    /**
     * The verified payload, or null if any check fails. For callers that
     * need the bound route/params after verification (e.g. issuing the
     * fresh token on a 422). Never surface which check failed.
     *
     * @param array<string, mixed> $params
     * @param array<string, mixed> $opts
     * @return array<string, mixed>|null
     */
    public static function verifiedPayload(?string $token, ?string $secret, string $route, array $params, string $method, array $opts = []): ?array
    {
        return self::decodeVerified($token, $secret, $route, $params, $method, $opts);
    }

    /**
     * Decode the payload WITHOUT verifying anything. Only for routing /
     * lookup hints (e.g. which route the token claims to bind); the
     * result must never be trusted until claim()/verify() succeeds
     * against expectations taken from the actual request.
     *
     * @return array<string, mixed>|null
     */
    public static function decodeUnverified(?string $token): ?array
    {
        if ($token === null || $token === '' || ! str_contains($token, '.')) {
            return null;
        }
        $payloadB64 = substr($token, 0, strrpos($token, '.'));
        $payload = self::unb64($payloadB64);
        if ($payload === null) {
            return null;
        }
        $data = json_decode($payload, true);

        return is_array($data) ? $data : null;
    }

    /** Canonical payload JSON: sorted keys, string params, no whitespace. */
    public static function canonicalPayload(
        string $route,
        array $params,
        string $method,
        int $exp,
        ?string $sub,
        string $jti,
    ): string {
        $stringParams = [];
        foreach ($params as $key => $value) {
            $stringParams[(string) $key] = Compat::pyStr($value);
        }
        ksort($stringParams, SORT_STRING);

        // Keys in sorted order: exp, jti, method, params, route, sub, v.
        // Params must encode as a JSON object even when empty ({} not []).
        $payload = [
            'exp' => $exp,
            'jti' => $jti,
            'method' => strtoupper($method),
            'params' => (object) $stringParams,
            'route' => $route,
            'sub' => $sub,
            'v' => Nyml::TOKEN_VERSION,
        ];
        $json = json_encode(
            $payload,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS,
        );
        if ($json === false) {
            throw new NymlError('could not encode action token payload as JSON');
        }

        return $json;
    }

    public static function base64UrlEncode(string $data): string
    {
        return self::b64($data);
    }

    public static function base64UrlDecode(string $text): ?string
    {
        return self::unb64($text);
    }

    // ------------------------------------------------------------------

    /** @param array<string, mixed> $opts */
    private static function claimInternal(
        ?string $token,
        ?string $secret,
        string $route,
        array $params,
        string $method,
        ?ClaimStore $store,
        array $opts,
    ): string {
        $data = self::decodeVerified($token, $secret, $route, $params, $method, $opts);
        if ($data === null) {
            return 'invalid';
        }
        $stage = $opts['stage'] ?? 'controller';
        if (in_array($stage, self::PRE_CONTROLLER_STAGES, true)) {
            return 'not_claimed';
        }
        if ($store === null) {
            throw new NymlError('a shared atomic claim store is required to claim tokens');
        }
        $won = $store->claim((string) $data['jti'], (int) $data['exp'], self::nowSeconds($opts));

        return $won ? 'ok' : 'reused';
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $opts
     * @return array<string, mixed>|null payload if every check passes
     */
    private static function decodeVerified(
        ?string $token,
        ?string $secret,
        string $route,
        array $params,
        string $method,
        array $opts,
    ): ?array {
        if ($token === null || $token === '' || $secret === null || $secret === ''
            || ! str_contains($token, '.')) {
            return null;
        }
        $dot = strrpos($token, '.');
        $payload = self::unb64(substr($token, 0, $dot));
        $sig = self::unb64(substr($token, $dot + 1));
        if ($payload === null || $sig === null) {
            return null;
        }
        $data = json_decode($payload, true);
        if (! is_array($data) || ($data['v'] ?? null) !== Nyml::TOKEN_VERSION) {
            return null; // unknown token version is rejected
        }
        $expected = hash_hmac('sha256', $payload, $secret, true);
        if (! hash_equals($expected, $sig)) {
            return null;
        }
        // Canonical-form check: re-encoding the payload must reproduce it
        // exactly (also rejects extra/mistyped fields).
        if (! isset($data['route'], $data['params'], $data['method'], $data['exp'], $data['jti'])
            || ! is_string($data['route']) || ! is_array($data['params'])
            || ! is_string($data['method'])
            || ! is_string($data['jti'])
            || preg_match('/^[A-Za-z0-9_-]{22}$/', $data['jti']) !== 1
            || ! (is_int($data['exp']) || is_float($data['exp']))
            || ! (array_key_exists('sub', $data) && ($data['sub'] === null || is_string($data['sub'])))) {
            return null;
        }
        foreach ($data['params'] as $value) {
            if (! is_string($value)) {
                return null;
            }
        }
        try {
            $canonical = self::canonicalPayload(
                $data['route'],
                $data['params'],
                $data['method'],
                (int) $data['exp'],
                $data['sub'],
                $data['jti'],
            );
        } catch (\Throwable) {
            return null;
        }
        if (! hash_equals($canonical, $payload)) {
            return null;
        }
        if ((int) $data['exp'] < self::nowSeconds($opts)) {
            return null;
        }
        $expectedParams = [];
        foreach ($params as $key => $value) {
            $expectedParams[(string) $key] = Compat::pyStr($value);
        }
        $actualParams = [];
        foreach ($data['params'] as $key => $value) {
            $actualParams[(string) $key] = $value;
        }
        ksort($expectedParams, SORT_STRING);
        ksort($actualParams, SORT_STRING);
        if ($data['route'] !== $route
            || $data['method'] !== strtoupper($method)
            || $actualParams !== $expectedParams
            || $data['sub'] !== self::resolveSub($opts)) {
            return null;
        }

        return $data;
    }

    /** @param array<string, mixed> $opts */
    private static function resolveSub(array $opts): ?string
    {
        $sub = $opts['sub'] ?? null;
        if ($sub !== null) {
            return (string) $sub;
        }
        $userId = array_key_exists('user_id', $opts) ? $opts['user_id'] : ($opts['userId'] ?? null);
        $sessionId = $opts['session_id'] ?? $opts['sessionId'] ?? null;

        return self::subFor($userId, $sessionId !== null ? (string) $sessionId : null);
    }

    /** @param array<string, mixed> $opts */
    private static function nowSeconds(array $opts): int
    {
        $now = $opts['now'] ?? null;
        $clock = $opts['clock'] ?? null;
        if ($clock !== null) {
            $now = $clock();
        }
        if ($now === null) {
            return time();
        }
        if ($now instanceof DateTimeInterface) {
            return $now->getTimestamp();
        }

        return (int) $now;
    }

    /** @param array<string, mixed> $opts */
    private static function nonceB64(array $opts): string
    {
        $nonceSource = $opts['nonce_source'] ?? $opts['nonceSource'] ?? null;
        if ($nonceSource !== null) {
            $nonce = $nonceSource();
            if (is_string($nonce) && strlen($nonce) === 16 && self::unb64($nonce) === null) {
                // A raw-bytes nonce source is accepted as a convenience;
                // the documented contract is a base64url string.
                return self::b64($nonce);
            }

            return self::checkedNonceB64($nonce);
        }
        if (isset($opts['nonce_bytes'])) {
            $raw = (string) $opts['nonce_bytes'];
            if (strlen($raw) !== 16) {
                throw new NymlError('token nonce must be 128-bit (16 bytes)');
            }

            return self::b64($raw);
        }
        $nonce = $opts['nonce'] ?? null;
        if ($nonce === null) {
            return self::b64(random_bytes(16)); // 128-bit
        }

        return self::checkedNonceB64($nonce);
    }

    private static function checkedNonceB64(mixed $nonce): string
    {
        // A pre-encoded base64url string (golden files inject a fixed one).
        $raw = is_string($nonce) ? self::unb64($nonce) : null;
        if ($raw === null || strlen($raw) !== 16) {
            throw new NymlError('token nonce must be 128-bit (16 bytes)');
        }

        return self::b64($raw);
    }

    private static function b64(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function unb64(string $text): ?string
    {
        if ($text === '' || preg_match('/^[A-Za-z0-9\-_]+={0,2}$/', $text) !== 1) {
            return null;
        }
        $unpadded = rtrim($text, '=');
        if (strlen($unpadded) % 4 === 1) {
            return null;
        }
        $padded = strtr($unpadded, '-_', '+/')
            . str_repeat('=', (4 - strlen($unpadded) % 4) % 4);
        $decoded = base64_decode($padded, true);

        return $decoded === false ? null : $decoded;
    }
}
