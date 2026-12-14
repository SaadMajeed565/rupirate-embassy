<?php

declare(strict_types=1);

namespace Rupirate\Embassy\Core;

/**
 * Submit responses (reference render_submit_response, v0.3).
 *
 * A request carrying _embassy_token gets an agent response — markdown
 * iff Accept includes text/markdown with q > 0, otherwise HTML — and
 * never a redirect. Every response containing a token or private data
 * sends Cache-Control: private, no-store and Vary: Accept, Cookie.
 *
 * Outcomes: "success" (200, flash or "Done.", plus Location header +
 * next-page link when the controller would have redirected),
 * "validation" (422, errors + previous input + form with a FRESH token;
 * the old token's claim is kept, never released), "invalid" (403,
 * generic reason — no oracle), "reused" (409, check-result instruction
 * + link when available).
 *
 * Previous input and messages are escaped as untrusted data and carry
 * the untrusted-data notice. Never echoed: password, file,
 * _embassy_token, _token, OTP/code, card fields, secrets — plus any
 * field defined type: password|file. Array/multi-value previous input
 * is comma-joined. HTML refills fields; password/file never refilled.
 *
 * Options (snake_case; camelCase aliases accepted):
 *   outcome        string  required
 *   accept         ?string Accept header
 *   flash          ?string success message
 *   location       ?string success next-step URL
 *   check_url      ?string reused check-result URL
 *   errors         array<string, string|list<string>>
 *   previous_input array<string, mixed>
 *   form           ?array  resolved form (FormResolver::resolve shape),
 *                  or a form Node when data/routes are also given
 *   fresh_token    ?string token for the 422 form; issued automatically
 *                  when omitted but 'secret' is provided with a form
 *   base_url       ?string for the markdown action block URL
 *   -- form-node / fresh-token issuance extras --
 *   data, routes, strict, filename   to resolve a form Node
 *   secret, now, clock, nonce, nonce_source, nonce_bytes,
 *   user_id, session_id, sub, ttl    to issue the fresh token
 *
 * @return array{status: int, content_type: string, body: string, headers: array<string, string>}
 */
final class SubmitResponseRenderer
{
    /** @var list<string> */
    private const PREVIOUS_INPUT_DENY = [
        'password', 'password_confirmation', 'current_password', 'file',
        Nyml::TOKEN_FIELD, '_token', '_method', 'otp', 'code', 'verification_code',
        'card_number', 'card', 'cvc', 'cvv', 'expiry', 'secret', 'token',
        'api_key', 'apikey', 'access_token', 'refresh_token', 'pin', 'iban', 'ssn',
        'social_security_number', 'auth_code', 'one_time_password',
    ];

    private function __construct() {}

    /**
     * @param  array<string, mixed>  $opts  see class docblock
     * @return array{status: int, content_type: string, body: string, headers: array<string, string>}
     */
    public static function render(array $opts): array
    {
        $outcome = $opts['outcome'] ?? null;
        $accept = $opts['accept'] ?? null;
        $flash = $opts['flash'] ?? null;
        $location = $opts['location'] ?? null;
        $checkUrl = $opts['check_url'] ?? $opts['checkUrl'] ?? null;
        $errors = $opts['errors'] ?? null;
        $previousInput = $opts['previous_input'] ?? $opts['previousInput'] ?? null;
        $baseUrl = $opts['base_url'] ?? $opts['baseUrl'] ?? null;

        $form = self::resolveFormOption($opts);
        $freshToken = $opts['fresh_token'] ?? $opts['freshToken'] ?? null;
        if (($freshToken === null || $freshToken === '') && $form !== null
            && ! empty($opts['secret'])) {
            $freshToken = ActionToken::issue(
                (string) $opts['secret'],
                (string) $form['route'],
                $form['params'] ?? [],
                (string) ($form['method'] ?? 'POST'),
                [
                    'now' => $opts['now'] ?? null,
                    'clock' => $opts['clock'] ?? null,
                    'ttl' => $opts['ttl'] ?? $form['ttl'] ?? Nyml::DEFAULT_TOKEN_TTL,
                    'sub' => $opts['sub'] ?? null,
                    'user_id' => $opts['user_id'] ?? $opts['userId'] ?? null,
                    'session_id' => $opts['session_id'] ?? $opts['sessionId'] ?? null,
                    'nonce' => $opts['nonce'] ?? null,
                    'nonce_bytes' => $opts['nonce_bytes'] ?? null,
                    'nonce_source' => $opts['nonce_source'] ?? $opts['nonceSource'] ?? null,
                ],
            );
        }

        $fmt = AcceptNegotiator::acceptsMarkdown($accept !== null ? (string) $accept : null)
            ? 'markdown' : 'html';
        $contentType = $fmt === 'markdown'
            ? 'text/markdown; charset=utf-8'
            : 'text/html; charset=utf-8';
        $headers = [
            'Cache-Control' => 'private, no-store',
            'Vary' => 'Accept, Cookie',
            'Content-Type' => $contentType,
        ];
        $prev = self::previousInput(is_array($previousInput) ? $previousInput : null, $form);
        $noticeHtml = '<p data-embassy-notice="untrusted-data">'.Nyml::UNTRUSTED_NOTICE.'</p>';

        if ($outcome === 'success' || $outcome === 'redirected') {
            $status = $outcome === 'redirected' ? 202 : 200;
            $statusLabel = $outcome === 'redirected' ? 'received_unconfirmed' : 'ok';
            $message = ($flash !== null && $flash !== false && $flash !== '')
                ? (string) $flash
                : ($outcome === 'redirected' ? 'Request received. Submission status not confirmed.' : 'Done.');
            if ($location) {
                $headers['Location'] = (string) $location;
            }
            if ($fmt === 'markdown') {
                $body = Nyml::UNTRUSTED_NOTICE."\n\nStatus: {$statusLabel}\n\n".Escaper::escapeValue($message)."\n";
                if ($location) {
                    $body .= "\nNext: [Continue](".SafeUrl::sanitize($location).")\n";
                }
            } else {
                $body = $noticeHtml."\n<p data-embassy-status=\"{$statusLabel}\">".Escaper::html($message)."</p>\n";
                if ($location) {
                    $body .= '<p>Next: <a href="'.Escaper::html(SafeUrl::sanitize($location))
                        .'">Continue</a></p>'."\n";
                }
            }
        } elseif ($outcome === 'validation') {
            $status = 422;
            $errItems = [];
            foreach (($errors ?? []) as $field => $messages) {
                if (is_array($messages)) {
                    foreach ($messages as $message) {
                        $errItems[] = [(string) $field, Compat::pyStr($message)];
                    }
                } else {
                    $errItems[] = [(string) $field, Compat::pyStr($messages)];
                }
            }
            if ($fmt === 'markdown') {
                $lines = [Nyml::UNTRUSTED_NOTICE, '', '## Submission failed', ''];
                foreach ($errItems as [$field, $message]) {
                    $lines[] = '- '.Escaper::escapeValue($field).': '.Escaper::escapeValue($message);
                }
                if ($prev !== []) {
                    $lines[] = '';
                    $lines[] = 'Previous input:';
                    foreach ($prev as $key => $value) {
                        $lines[] = '- '.Escaper::escapeValue((string) $key)
                            .': '.Escaper::escapeValue($value);
                    }
                }
                if ($form !== null && $freshToken) {
                    $lines[] = '';
                    $lines[] = FormRenderer::markdown(
                        $form,
                        (string) $freshToken,
                        $baseUrl !== null ? (string) $baseUrl : null,
                    );
                }
                $body = implode("\n", $lines)."\n";
            } else {
                $lines = [$noticeHtml, '<h2>Submission failed</h2>', '<ul>'];
                foreach ($errItems as [$field, $message]) {
                    $lines[] = '  <li>'.Escaper::html($field).': '.Escaper::html($message).'</li>';
                }
                $lines[] = '</ul>';
                if ($form !== null && $freshToken) {
                    $lines[] = FormRenderer::html($form, (string) $freshToken, $prev);
                }
                $body = implode("\n", $lines)."\n";
            }
        } elseif ($outcome === 'invalid') {
            $status = 403;
            $message = 'This form link is invalid or has expired. Reload the page and try again.';
            $body = $fmt === 'markdown'
                ? $message."\n"
                : '<p>'.Escaper::html($message)."</p>\n";
        } elseif ($outcome === 'reused') {
            $status = 409;
            $message = 'This form was already submitted. Check the result before trying again.';
            if ($fmt === 'markdown') {
                $body = $message."\n";
                if ($checkUrl) {
                    $body .= "\nCheck the result: [View result](".SafeUrl::sanitize($checkUrl).")\n";
                }
            } else {
                $body = '<p>'.Escaper::html($message)."</p>\n";
                if ($checkUrl) {
                    $body .= '<p>Check the result: <a href="'
                        .Escaper::html(SafeUrl::sanitize($checkUrl))
                        .'">View result</a></p>'."\n";
                }
            }
            if ($checkUrl) {
                $headers['Location'] = (string) $checkUrl;
            }
        } else {
            throw new NymlError('unknown submit outcome '.Compat::pyRepr($outcome));
        }

        return [
            'status' => $status,
            'content_type' => $contentType,
            'body' => $body,
            'headers' => $headers,
        ];
    }

    /**
     * Filter + stringify previous input for echoing. Denylisted fields
     * are never echoed. Values are returned raw; callers escape per
     * format.
     *
     * @param  array<string, mixed>|null  $previous
     * @param  array<string, mixed>|null  $form  resolved form
     * @return array<string, string>
     */
    public static function previousInput(?array $previous, ?array $form = null): array
    {
        // Without a known form schema we cannot safely allowlist fields, so
        // echo nothing (prevents leaking app-specific sensitive/PII fields).
        if ($form === null) {
            return [];
        }

        $allowed = [];
        $deniedFields = [];
        foreach ($form['fields'] ?? [] as $field) {
            $name = (string) ($field['name'] ?? '');
            if ($name !== '') {
                $allowed[strtolower($name)] = true;
            }
            if (in_array($field['type'] ?? null, ['password', 'file'], true)) {
                $deniedFields[] = strtolower($name);
            }
        }

        $out = [];
        foreach (($previous ?? []) as $key => $value) {
            $lower = strtolower((string) $key);
            if (in_array($lower, $deniedFields, true) || self::isSensitiveField($lower)) {
                continue;
            }
            // When form schema is known, echo only declared fields.
            if ($allowed !== null && ! isset($allowed[$lower])) {
                continue;
            }
            if (is_array($value)) {
                if (! array_is_list($value)) {
                    continue; // dict / nested input is never echoed
                }
                $scalars = [];
                $nested = false;
                foreach ($value as $item) {
                    if (! is_scalar($item) && $item !== null) {
                        $nested = true;
                        break;
                    }
                    $scalars[] = Compat::pyStr($item);
                }
                if ($nested) {
                    continue;
                }
                $out[$key] = implode(', ', $scalars);
            } elseif (is_scalar($value)) {
                $out[$key] = Compat::pyStr($value);
            }
        }

        return $out;
    }

    /**
     * Sensitive-field detection by name segments and substrings, so
     * new_password / otp_code / credit_card are denied just like
     * password / otp / card_number. Segment matching avoids false
     * positives like 'shipping' containing 'pin'.
     */
    private static function isSensitiveField(string $lower): bool
    {
        if (in_array($lower, self::PREVIOUS_INPUT_DENY, true)) {
            return true;
        }
        foreach (['password', 'passwd', 'secret', 'token', 'otp', 'cvv', 'cvc',
                  'credit_card', 'card_number', 'api_key', 'apikey', 'iban',
                  'ssn', 'auth_code', 'verification', 'private_key'] as $needle) {
            if (str_contains($lower, $needle)) {
                return true;
            }
        }
        $segments = preg_split('/[^a-z0-9]+/', $lower) ?: [];

        return array_intersect($segments, ['pin', 'code', 'card', 'key']) !== []
            && array_intersect($segments, ['otp', 'auth', 'verification', 'access', 'api', 'secret', 'private', 'credit', 'debit']) !== [];
    }

    /**
     * @param  array<string, mixed>  $opts
     * @return array<string, mixed>|null resolved form
     */
    private static function resolveFormOption(array $opts): ?array
    {
        $form = $opts['form'] ?? $opts['form_node'] ?? $opts['formNode'] ?? null;
        if ($form === null) {
            return null;
        }
        if ($form instanceof Node) {
            return FormResolver::resolve($form, $opts['data'] ?? [], [
                'routes' => $opts['routes'] ?? null,
                'strict' => $opts['strict'] ?? true,
                'filename' => $opts['filename'] ?? null,
                'default_ttl' => $opts['default_ttl'] ?? null,
            ]);
        }

        return is_array($form) ? $form : null;
    }
}
