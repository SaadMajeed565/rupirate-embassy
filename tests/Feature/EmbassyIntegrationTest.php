<?php

namespace Rupirate\Embassy\Tests\Feature;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\ServiceProvider;
use Orchestra\Testbench\TestCase;
use Rupirate\Embassy;
use Rupirate\Embassy\Claim\CacheClaimStore;
use Rupirate\Embassy\Core\ActionToken;
use Rupirate\Embassy\EmbassyManager;
use Rupirate\Embassy\EmbassyServiceProvider;
use Rupirate\Embassy\Exceptions\EmbassyConfigException;
use Rupirate\Embassy\Http\Middleware\EmbassyFormatMiddleware;

class EmbassyIntegrationTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [ServiceProvider::class, EmbassyServiceProvider::class];
    }

    protected function getPackageAliases($app): array
    {
        return ['Embassy' => Embassy::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        $app['config']->set('embassy.path', __DIR__.'/../fixtures/embassy');
        $app['config']->set('app.url', 'https://example.test');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('session.driver', 'array');
        $app['config']->set('view.paths', [__DIR__.'/../fixtures/views']);
        Inertia::setRootView('app');
    }

    protected function setUp(): void
    {
        parent::setUp();
        // .md stripping must run before routing, as in a real app
        // (global prepend in bootstrap/app.php).
        $this->app->make(Kernel::class)->prependMiddleware(EmbassyFormatMiddleware::class);
    }

    protected function defineRoutes($router): void
    {

        Route::middleware('web')->group(function () {
            Route::get('/customers/{customer}', function (string $customer) {
                return Embassy::page('customers.show', [
                    'customer' => ['id' => (int) $customer, 'name' => 'Ahmed', 'balance' => 1500],
                    'invoices' => [
                        ['number' => 1042, 'amount' => 1500, 'status' => 'unpaid'],
                    ],
                ]);
            })->name('customers.show');

            Route::post('/customers/{customer}/payments', function (Request $request, string $customer) {
                $request->validate([
                    'amount' => ['required', 'numeric'],
                    'method' => ['required', 'in:cash,bank'],
                ]);

                return redirect('/customers/'.$customer)
                    ->with('success', 'Payment recorded.');
            })->name('payments.store')
                ->middleware('embassy.token:customers.show,payment');

            Route::get('/files/readme.md', fn () => response('explicit markdown file'))
                ->name('files.readme');
        });
    }

    public function test_human_gets_inertia_props(): void
    {
        $response = $this->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => ''])
            ->get('/customers/42');

        $response->assertOk();
        $page = $response->json();
        $this->assertSame('Customers/Show', $page['component']);
        $this->assertSame('Customer: Ahmed', $page['props']['embassy']['strings']['title']);
        $this->assertSame('Ahmed', $page['props']['customer']['name']); // raw data alongside
        $this->assertArrayHasKey('payment', $page['props']['embassy']['forms']);
        $this->assertStringNotContainsString('_embassy_token', $response->getContent());
    }

    public function test_ai_user_agent_gets_agent_markdown_with_token_action(): void
    {
        $response = $this->withHeaders(['User-Agent' => 'ChatGPT-User/1.0'])->get('/customers/42');

        $response->assertOk();
        $response->assertHeader('Content-Type', 'text/markdown; charset=utf-8');
        $cacheControl = $response->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringContainsString('no-store', $cacheControl);
        $response->assertSee('To record a payment, use the action below', false);
        $response->assertDontSee('Click a row', false);
        $response->assertSee('[Action]', false);
        $response->assertSee('URL: https://example.test/customers/42/payments', false);
        $response->assertSee('Token field: _embassy_token', false);
        $response->assertSee('Token: ', false);
    }

    public function test_accept_markdown_gets_agent_markdown(): void
    {
        $response = $this->withHeaders(['Accept' => 'text/markdown'])->get('/customers/42');

        $response->assertOk();
        $response->assertHeader('Content-Type', 'text/markdown; charset=utf-8');
        $response->assertSee('[Action]', false);
        $response->assertSee('URL: https://example.test/customers/42/payments', false);
        $response->assertSee('Token field: _embassy_token', false);
    }

    public function test_md_suffix_reaches_same_controller_as_markdown_in_local(): void
    {
        $this->app['env'] = 'local';
        $this->app['config']->set('app.env', 'local');

        $response = $this->get('/customers/42.md');

        $response->assertOk();
        $response->assertHeader('Content-Type', 'text/markdown; charset=utf-8');
        $response->assertSee('RUPIRATE EMBASSY', false);
        $response->assertSee('┌─ Customer: Ahmed', false);
        $response->assertSee('POST', false);
        $response->assertSee('amount', false);
        $response->assertSee('Token field', false);
        $response->assertDontSee('[Action]', false);
    }

    public function test_md_suffix_is_not_available_outside_local(): void
    {
        // Testbench runs as "testing", i.e. not Laravel's local environment.
        $this->get('/customers/42.md')->assertNotFound();
    }

    public function test_md_suffix_is_not_available_in_production(): void
    {
        $this->app['env'] = 'production';
        $this->app['config']->set('app.env', 'production');

        $this->get('/customers/42.md')->assertNotFound();
    }

    public function test_explicit_md_route_still_works_when_suffix_is_disabled(): void
    {
        $this->app['env'] = 'production';
        $this->app['config']->set('app.env', 'production');

        $this->get('/files/readme.md')
            ->assertOk()
            ->assertSee('explicit markdown file', false);
    }

    /** @return array{0:string,1:string,2:string} token + session cookie (cookie-keeping guest agent) */
    private function agentToken(): array
    {
        $response = $this->withHeaders(['Accept' => 'text/markdown', 'User-Agent' => 'Claude-User'])->get('/customers/42');
        preg_match('/^Token: (\S+)$/m', $response->getContent(), $m);
        $this->assertNotEmpty($m[1] ?? null, 'agent page should carry a token');
        foreach ($response->headers->getCookies() as $cookie) {
            if (str_contains($cookie->getName(), 'session')) {
                return [$m[1], $cookie->getName(), $cookie->getValue()];
            }
        }
        $this->fail('agent page should set a session cookie');
    }

    private function postAsAgent(string $uri, array $data, array $sessionCookie)
    {
        return $this->withHeaders(['Accept' => 'text/markdown'])
            ->withUnencryptedCookie($sessionCookie[0], $sessionCookie[1])
            ->post($uri, $data);
    }

    public function test_agent_submit_success_converts_redirect_to_200_location(): void
    {
        [$token, $cookieName, $cookieValue] = $this->agentToken();

        $response = $this->postAsAgent('/customers/42/payments', [
            '_embassy_token' => $token,
            'amount' => '1500',
            'method' => 'cash',
        ], [$cookieName, $cookieValue]);

        $response->assertStatus(200);
        $response->assertHeader('Location', 'http://localhost/customers/42');
        $response->assertSee('Payment recorded.', false);
        $response->assertSee('Next: [Continue]', false);
    }

    public function test_agent_submit_validation_422_fresh_token_old_token_replay_409(): void
    {
        [$token, $cookieName, $cookieValue] = $this->agentToken();

        $response = $this->postAsAgent('/customers/42/payments', [
            '_embassy_token' => $token,
            'amount' => 'abc',
            'method' => 'cash',
            'password' => 'secret123',
        ], [$cookieName, $cookieValue]);

        $response->assertStatus(422);
        $response->assertSee('## Submission failed', false);
        $response->assertSee('- amount: abc', false);
        $response->assertDontSee('secret123', false);
        preg_match('/^Token: (\S+)$/m', $response->getContent(), $m);
        $fresh = $m[1] ?? null;
        $this->assertNotEmpty($fresh);
        $this->assertNotSame($token, $fresh);

        // Old token is consumed even though validation failed.
        $replay = $this->postAsAgent('/customers/42/payments', [
            '_embassy_token' => $token,
            'amount' => '1500',
            'method' => 'cash',
        ], [$cookieName, $cookieValue]);
        $replay->assertStatus(409);

        // Fresh token works.
        $retry = $this->postAsAgent('/customers/42/payments', [
            '_embassy_token' => $fresh,
            'amount' => '1500',
            'method' => 'cash',
        ], [$cookieName, $cookieValue]);
        $retry->assertStatus(200);
    }

    public function test_invalid_token_gets_generic_403(): void
    {
        $response = $this->withHeaders(['Accept' => 'text/markdown'])
            ->post('/customers/42/payments', [
                '_embassy_token' => 'not-a-token',
                'amount' => '1500',
                'method' => 'cash',
            ]);

        $response->assertStatus(403);
        $response->assertSee('This form link is invalid or has expired.', false);
    }

    public function test_token_for_another_customer_is_rejected(): void
    {
        // Stateless token bound to customer 99, presented to customer 42.
        $token = ActionToken::issue(app(EmbassyManager::class)->secret(), 'payments.store', ['customer' => '99'], 'POST');

        $response = $this->withHeaders(['Accept' => 'text/markdown'])
            ->post('/customers/42/payments', [
                '_embassy_token' => $token,
                'amount' => '1500',
                'method' => 'cash',
            ]);

        $response->assertStatus(403);
    }

    public function test_config_is_publishable_and_aliases_registered(): void
    {
        $paths = \Illuminate\Support\ServiceProvider::pathsToPublish(
            EmbassyServiceProvider::class, 'embassy-config');
        $this->assertNotEmpty($paths);
        $router = $this->app->make('router');
        $this->assertArrayHasKey('embassy.token', $router->getMiddleware());
        $this->assertArrayHasKey('embassy.format', $router->getMiddleware());
        $this->assertSame('Customers/Show', Embassy::componentFor('customers.show'));
    }

    public function test_production_claim_store_rejects_file_driver(): void
    {
        $store = new CacheClaimStore(
            $this->app->make('cache')->store('array'), 'file', true);
        $this->expectException(EmbassyConfigException::class);
        $store->claim('jti', time() + 60);
    }

    public function test_browser_post_with_session_csrf_still_works_on_token_protected_route(): void
    {
        $this->startSession();

        $response = $this->withSession([])
            ->post('/customers/42/payments', [
                '_token' => csrf_token(),
                'amount' => '1500',
                'method' => 'cash',
            ]);

        $response->assertRedirect('http://localhost/customers/42');
    }

    public function test_json_channel_returns_json_for_api_clients(): void
    {
        Route::middleware('web')->get('/api-customers/{customer}', function (string $customer) {
            return Embassy::page('customers.show', [
                'customer' => ['id' => (int) $customer, 'name' => 'Ahmed', 'balance' => 1500],
                'invoices' => [],
            ], [
                'json' => fn (array $data) => response()->json(['id' => $data['customer']['id'], 'name' => $data['customer']['name']]),
            ]);
        });

        $response = $this->getJson('/api-customers/42');
        $response->assertOk();
        $response->assertExactJson(['id' => 42, 'name' => 'Ahmed']);
    }

    public function test_json_channel_still_returns_markdown_for_agents(): void
    {
        Route::middleware('web')->get('/api-customers-md/{customer}', function (string $customer) {
            return Embassy::page('customers.show', [
                'customer' => ['id' => (int) $customer, 'name' => 'Ahmed', 'balance' => 1500],
                'invoices' => [],
            ], [
                'json' => fn (array $data) => response()->json($data['customer']),
            ]);
        });

        $response = $this->withHeaders(['Accept' => 'text/markdown'])->get('/api-customers-md/42');
        $response->assertOk();
        $response->assertHeader('Content-Type', 'text/markdown; charset=utf-8');
        $response->assertSee('# Customer: Ahmed', false);
    }

    public function test_blade_channel_renders_view_with_embassy_props(): void
    {
        Route::middleware('web')->get('/blade-customers/{customer}', function (string $customer) {
            return Embassy::page('customers.show', [
                'customer' => ['id' => (int) $customer, 'name' => 'Ahmed', 'balance' => 1500],
                'invoices' => [],
            ], [
                'blade' => 'customer',
            ]);
        });

        $response = $this->get('/blade-customers/42');
        $response->assertOk();
        $response->assertSee('Customer: Ahmed', false);
    }

    public function test_paginator_is_normalized_for_nyml_lists(): void
    {
        $paginator = new LengthAwarePaginator(
            [['number' => 'INV-1', 'amount' => 100, 'status' => 'unpaid']],
            1, 10, 1, ['path' => '/customers/42']
        );

        Route::middleware('web')->get('/paged/{customer}', function () use ($paginator) {
            return Embassy::page('customers.show', [
                'customer' => ['id' => 42, 'name' => 'Ahmed', 'balance' => 100],
                'invoices' => $paginator,
            ], ['json' => true]);
        });

        $md = $this->withHeaders(['Accept' => 'text/markdown'])->get('/paged/42');
        $md->assertOk();
        $md->assertSee('INV-1', false);
    }

    public function test_vars_and_include_are_supported(): void
    {
        $dir = sys_get_temp_dir().'/embassy-test-'.uniqid();
        mkdir($dir, 0777, true);
        file_put_contents($dir.'/_part.nyml', "    note: Hello :name\n");
        file_put_contents($dir.'/pages.nyml', "show:\n  meta:\n    title: T\n  page:\n    vars:\n      name: World\n    include: _part\n");

        config()->set('embassy.path', $dir);

        $resp = $this->withHeaders(['Accept' => 'text/markdown'])->get('/customers/42');
        // route uses customers.show fixture key; just validate parser/manifest path directly
        $node = app(EmbassyManager::class)->manifest('pages.show', []);
        $this->assertContains('note', $node['strings']);
    }

    public function test_page_middleware_selects_json_and_markdown(): void
    {
        Route::middleware(['web', 'embassy.page:customers.show'])->get('/mw-customers/{customer}', function (string $customer) {
            $data = [
                'customer' => ['id' => (int) $customer, 'name' => 'Ahmed', 'balance' => 1500],
                'invoices' => [],
            ];
            Embassy::provide($data);

            return response()->json($data);
        });

        $json = $this->getJson('/mw-customers/42');
        $json->assertOk();
        $json->assertExactJson([
            'customer' => ['id' => 42, 'name' => 'Ahmed', 'balance' => 1500],
            'invoices' => [],
        ]);

        $md = $this->withHeaders(['Accept' => 'text/markdown'])->get('/mw-customers/42');
        $md->assertOk();
        $md->assertHeader('Content-Type', 'text/markdown; charset=utf-8');
        $md->assertSee('# Customer: Ahmed', false);
    }

    public function test_agent_token_submit_does_not_require_session_csrf_token(): void
    {
        [$token, $cookieName, $cookieValue] = $this->agentToken();

        $response = $this->withHeaders(['Accept' => 'text/markdown'])
            ->withUnencryptedCookie($cookieName, $cookieValue)
            ->post('/customers/42/payments', [
                '_embassy_token' => $token,
                'amount' => '1500',
                'method' => 'cash',
            ]);

        $response->assertStatus(200);
        $response->assertSee('Payment recorded.', false);
    }
}
