<?php

declare(strict_types=1);

namespace Rupirate\Embassy\Testing;

use Illuminate\Testing\TestResponse;

/**
 * Feature-test helper for the guest agent flow.
 *
 * Guest action tokens are bound to the session, so an agent submit in
 * a test must carry the session cookie set by the page response —
 * exactly like a real agent with a cookie jar. Laravel's test client
 * does not persist cookies across requests by itself, which makes
 * guest submits fail with a generic 403. This trait carries the
 * cookies for you:
 *
 *   use InteractsWithEmbassy;
 *
 *   [$page, $cookies] = $this->embassyAgentGet('/tables/1.md');
 *   $token = $this->embassyToken($page);
 *   $this->embassyAgentPost('/tables/1/items', [
 *       '_embassy_token' => $token, 'product_id' => 4, 'quantity' => 1,
 *   ], $cookies)->assertOk();
 *
 * Authenticated flows do not need this: actingAs() user-bound tokens
 * work with the normal test client.
 */
trait InteractsWithEmbassy
{
    /**
     * GET a page as an agent (markdown by default).
     *
     * @return array{0: TestResponse, 1: array<string, string>} response + cookies to carry
     */
    protected function embassyAgentGet(string $uri, array $headers = []): array
    {
        $response = $this->withHeaders(array_merge(
            ['Accept' => 'text/markdown'],
            $headers,
        ))->get($uri);

        return [$response, $this->embassyCookies($response)];
    }

    /**
     * POST an agent form submit, carrying the page cookies.
     *
     * @param array<string, string> $cookies from embassyAgentGet()
     */
    protected function embassyAgentPost(string $uri, array $data, array $cookies = [], array $headers = []): TestResponse
    {
        $request = $this->withHeaders(array_merge(
            ['Accept' => 'text/markdown'],
            $headers,
        ));
        foreach ($cookies as $name => $value) {
            $request = $request->withUnencryptedCookie($name, $value);
        }

        return $request->post($uri, $data);
    }

    /** Extract the first _embassy_token from an agent page response. */
    protected function embassyToken(TestResponse $response): string
    {
        $content = (string) $response->getContent();
        if (preg_match('/^Token: (\S+)$/m', $content, $m)
            || preg_match('/name="_embassy_token" value="([^"]+)"/', $content, $m)) {
            return $m[1];
        }

        throw new \RuntimeException('No _embassy_token found in the agent response.');
    }

    /** @return array<string, string> cookie name => value */
    protected function embassyCookies(TestResponse $response): array
    {
        $cookies = [];
        foreach ($response->headers->getCookies() as $cookie) {
            $cookies[$cookie->getName()] = (string) $cookie->getValue();
        }

        return $cookies;
    }
}
