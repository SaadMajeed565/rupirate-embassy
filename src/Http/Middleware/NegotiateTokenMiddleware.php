<?php

namespace Rupirate\Negotiate\Http\Middleware;

use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Rupirate\Negotiate\Core\ActionToken;
use Rupirate\Negotiate\Core\SubmitResponseRenderer;
use Rupirate\Negotiate\NegotiateManager;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces the signed one-time _negotiate_token on agent form submits.
 *
 * Ordering (important): list this AFTER auth and throttle middleware so
 * 401/429 failures happen before the claim and do not burn the token.
 * The claim happens here, at controller entry:
 *
 *   Route::post('/customers/{customer}/payments', ...)
 *       ->name('payments.store')
 *       ->middleware(['auth', 'throttle:60,1', 'negotiate.token:customers.show,payment']);
 *
 * The optional parameters name the NYML page + form owner so a 422 can
 * re-render the form with a fresh token. Without them, validation still
 * returns errors + previous input, but no form block.
 *
 * Outcomes for a request carrying _negotiate_token (never a redirect):
 *   invalid/expired/wrong sub -> generic 403 (no oracle)
 *   already claimed           -> 409 + check-result link when configured
 *   validation failure        -> 422, claim KEPT, fresh token in form
 *   controller redirect       -> 200 + Location header + next-page link
 * Requests without a token pass through untouched (human session CSRF
 * and normal Laravel behaviour apply).
 */
class NegotiateTokenMiddleware
{
    public function __construct(private NegotiateManager $negotiate)
    {
    }

    public function handle(Request $request, Closure $next, ?string $page = null, ?string $form = null): Response
    {
        $token = $request->input('_negotiate_token');
        if (! $token) {
            return $next($request);
        }

        $accept = $request->headers->get('Accept');
        $route = $request->route();
        $payload = ActionToken::decodeUnverified((string) $token);
        $secret = $this->negotiate->secret();

        // Expected binding comes from the actual route, never from the
        // token alone: route name must be this route, params are this
        // route's parameters for the keys the token claims to bind.
        $expectedParams = [];
        if ($payload && $route) {
            foreach (array_keys($payload['params'] ?? []) as $name) {
                $value = $route->parameter($name);
                $expectedParams[$name] = is_object($value)
                    ? (string) $value->getRouteKey()
                    : (string) $value;
            }
        }

        $status = ($payload && $route && $secret
            && ($payload['route'] ?? null) === $route->getName())
            ? ActionToken::claim(
                (string) $token,
                $secret,
                $route->getName(),
                $expectedParams,
                $request->method(),
                $this->negotiate->claimStore(),
                [
                    'user_id' => $this->negotiate->userId($request),
                    'session_id' => $this->negotiate->sessionId($request),
                ]
            )
            : 'invalid';

        if ($status === 'invalid') {
            return $this->agentResponse(SubmitResponseRenderer::render([
                'outcome' => 'invalid',
                'accept' => $accept,
            ]));
        }

        if ($status === 'reused') {
            return $this->agentResponse(SubmitResponseRenderer::render([
                'outcome' => 'reused',
                'accept' => $accept,
                'check_url' => config('negotiate.check_url'),
            ]));
        }

        // Controller/validation should not see the token field.
        $request->request->remove('_negotiate_token');
        $request->query->remove('_negotiate_token');

        try {
            $response = $next($request);
        } catch (ValidationException $e) {
            // Claim is kept (never released); the 422 form carries a
            // fresh token. Old token replay gets 409.
            $resolvedForm = ($page && $form)
                ? $this->negotiate->resolveFormForSubmit($page, $form, $payload)
                : null;

            return $this->agentResponse(SubmitResponseRenderer::render([
                'outcome' => 'validation',
                'accept' => $accept,
                'errors' => $e->errors(),
                'previous_input' => $request->except('_negotiate_token'),
                'form' => $resolvedForm,
                'fresh_token' => $resolvedForm
                    ? $this->negotiate->freshToken($payload, $resolvedForm, $request)
                    : null,
                'base_url' => config('negotiate.base_url') ?: $request->getSchemeAndHttpHost(),
            ]));
        }

        // Laravel's exception handling may already have converted a
        // ValidationException into a redirect-back with errors flashed to
        // the session before it reaches this middleware. Detect that and
        // render the 422 agent response instead of a false success.
        if ($response instanceof RedirectResponse && $request->hasSession()) {
            $errors = $request->session()->get('errors');
            $flashedNow = in_array('errors', $request->session()->get('_flash.new', []), true);
            if ($flashedNow && $errors && method_exists($errors, 'getBag') && $errors->getBag('default')->any()) {
                $resolvedForm = ($page && $form)
                    ? $this->negotiate->resolveFormForSubmit($page, $form, $payload)
                    : null;

                return $this->agentResponse(SubmitResponseRenderer::render([
                    'outcome' => 'validation',
                    'accept' => $accept,
                    'errors' => $errors->getBag('default')->messages(),
                    'previous_input' => $request->except('_negotiate_token'),
                    'form' => $resolvedForm,
                    'fresh_token' => $resolvedForm
                        ? $this->negotiate->freshToken($payload, $resolvedForm, $request)
                        : null,
                    'base_url' => config('negotiate.base_url') ?: $request->getSchemeAndHttpHost(),
                ]));
            }
        }

        if ($response instanceof RedirectResponse) {
            $flash = $request->hasSession()
                ? ($request->session()->get('success') ?? $request->session()->get('status'))
                : null;

            return $this->agentResponse(SubmitResponseRenderer::render([
                'outcome' => 'success',
                'accept' => $accept,
                'flash' => is_string($flash) ? $flash : null,
                'location' => $response->getTargetUrl(),
            ]));
        }

        // Non-redirect controller responses are left untouched.
        return $response;
    }

    private function agentResponse(array $rendered): Response
    {
        return new Response(
            $rendered['body'],
            $rendered['status'],
            $rendered['headers'] ?? [],
        );
    }
}
