<?php

declare(strict_types=1);

namespace Rupirate\Embassy\Http\Middleware;

use Closure;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Rupirate\Embassy\Core\ActionToken;
use Rupirate\Embassy\Core\SubmitResponseRenderer;
use Rupirate\Embassy\EmbassyManager;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces the signed one-time _embassy_token on agent form submits.
 *
 * Ordering (important): list this AFTER auth and throttle middleware so
 * 401/429 failures happen before the claim and do not burn the token.
 * The claim happens here, at controller entry:
 *
 *   Route::post('/customers/{customer}/payments', ...)
 *       ->name('payments.store')
 *       ->middleware(['auth', 'throttle:60,1', 'embassy.token:customers.show,payment']);
 *
 * The optional parameters name the NYML page + form owner so a 422 can
 * re-render the form with a fresh token. Without them, validation still
 * returns errors + previous input, but no form block.
 *
 * Outcomes for a request carrying _embassy_token (never a redirect):
 *   invalid/expired/wrong sub -> generic 403 (no oracle)
 *   already claimed           -> 409 + check-result link when configured
 *   validation failure        -> 422, claim KEPT, fresh token in form
 *   controller redirect       -> 200 + Location header + next-page link
 * Requests without a token pass through untouched (human session CSRF
 * and normal Laravel behaviour apply).
 */
class EmbassyTokenMiddleware
{
    public function __construct(private EmbassyManager $embassy, private Config $config) {}

    public function handle(Request $request, Closure $next, ?string $page = null, ?string $form = null, ?string $checkUrl = null): Response
    {
        $rawToken = $request->request->get('_embassy_token');
        if ($rawToken === null || $rawToken === '') {
            return $next($request);
        }
        if (! is_string($rawToken)) {
            return $this->agentResponse(SubmitResponseRenderer::render([
                'outcome' => 'invalid',
                'accept' => $request->headers->get('Accept'),
            ]));
        }
        $token = $rawToken;

        $accept = $request->headers->get('Accept');
        $route = $request->route();
        $payload = ActionToken::decodeUnverified($token);
        $secret = $this->embassy->secret();

        // Expected binding comes from the actual route, never from the
        // token alone: route name must be this route, and params are
        // ALL of this route's URI parameters. Building the expected set
        // from the keys the token claims to bind would let a token bound
        // to a subset of the parameters (or with extra empty params)
        // pass for any value of the remaining parameters.
        $expectedParams = [];
        if ($payload && $route) {
            foreach ($route->parameterNames() as $name) {
                $value = $route->parameter($name);
                $expectedParams[$name] = is_object($value) && method_exists($value, 'getRouteKey')
                    ? (string) $value->getRouteKey()
                    : (is_scalar($value) || $value === null ? (string) $value : '');
            }
        }

        $status = ($payload && $route && $secret
            && is_string($payload['route'] ?? null)
            && ($payload['route'] ?? null) === $route->getName())
            ? ActionToken::claim(
                $token,
                $secret,
                $route->getName(),
                $expectedParams,
                $request->method(),
                $this->embassy->claimStore(),
                [
                    'user_id' => $this->embassy->userId($request),
                    'session_id' => $this->embassy->sessionId($request),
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
                'check_url' => $checkUrl ?: $this->config->get('embassy.check_url'),
            ]));
        }

        // Controller/validation should not see the token field.
        $request->request->remove('_embassy_token');
        $request->query->remove('_embassy_token');

        try {
            $response = $next($request);
        } catch (ValidationException $e) {
            // Claim is kept (never released); the 422 form carries a
            // fresh token. Old token replay gets 409.
            $resolvedForm = ($page && $form)
                ? $this->embassy->resolveFormForSubmit($page, $form, $payload)
                : null;

            return $this->agentResponse(SubmitResponseRenderer::render([
                'outcome' => 'validation',
                'accept' => $accept,
                'errors' => $e->errors(),
                'previous_input' => $request->except(['_embassy_token']),
                'form' => $resolvedForm,
                'fresh_token' => $resolvedForm
                    ? $this->embassy->freshToken($payload, $resolvedForm, $request)
                    : null,
                'base_url' => $this->config->get('embassy.base_url') ?: $request->getSchemeAndHttpHost(),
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
                    ? $this->embassy->resolveFormForSubmit($page, $form, $payload)
                    : null;

                return $this->agentResponse(SubmitResponseRenderer::render([
                    'outcome' => 'validation',
                    'accept' => $accept,
                    'errors' => $errors->getBag('default')->messages(),
                    'previous_input' => $request->except(['_embassy_token']),
                    'form' => $resolvedForm,
                    'fresh_token' => $resolvedForm
                        ? $this->embassy->freshToken($payload, $resolvedForm, $request)
                        : null,
                    'base_url' => $this->config->get('embassy.base_url') ?: $request->getSchemeAndHttpHost(),
                ]));
            }
        }

        if ($response instanceof RedirectResponse) {
            $flash = $request->hasSession()
                ? ($request->session()->get('success') ?? $request->session()->get('status'))
                : null;
            $hasErrors = $request->hasSession() && $request->session()->has('errors');

            if (is_string($flash) && $flash !== '') {
                return $this->agentResponse(SubmitResponseRenderer::render([
                    'outcome' => 'success',
                    'accept' => $accept,
                    'flash' => $flash,
                    'location' => $response->getTargetUrl(),
                ]));
            }

            if ($hasErrors) {
                $resolvedForm = ($page && $form)
                    ? $this->embassy->resolveFormForSubmit($page, $form, $payload)
                    : null;

                return $this->agentResponse(SubmitResponseRenderer::render([
                    'outcome' => 'validation',
                    'accept' => $accept,
                    'errors' => ['form' => ['Submission could not be completed.']],
                    'previous_input' => $request->except(['_embassy_token']),
                    'form' => $resolvedForm,
                    'fresh_token' => $resolvedForm
                        ? $this->embassy->freshToken($payload, $resolvedForm, $request)
                        : null,
                    'base_url' => $this->config->get('embassy.base_url') ?: $request->getSchemeAndHttpHost(),
                ]));
            }

            // Ambiguous redirect (no explicit success flash) — return a safe generic
            // response with next location, but do not claim domain success.
            return $this->agentResponse(SubmitResponseRenderer::render([
                'outcome' => 'redirected',
                'accept' => $accept,
                'flash' => 'Request received. Submission status not confirmed.',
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
