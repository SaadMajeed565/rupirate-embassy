<?php

namespace Rupirate\Embassy\Tests\Feature;

use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\TestCase;
use Rupirate\Embassy;
use Rupirate\Embassy\Core\ActionToken;
use Rupirate\Embassy\EmbassyManager;
use Rupirate\Embassy\EmbassyServiceProvider;
use Rupirate\Embassy\Exceptions\EmbassyConfigException;
use Rupirate\Embassy\Facades\Negotiate;
use Rupirate\Embassy\Http\Middleware\EmbassyFormatMiddleware;
use Rupirate\Embassy\Testing\InteractsWithEmbassy;

/**
 * Regression tests for the 2026-12-12 audit fixes.
 */
class AuditRegressionTest extends TestCase
{
    use InteractsWithEmbassy;

    protected function getPackageProviders($app): array
    {
        return [EmbassyServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        $app['config']->set('embassy.path', __DIR__.'/../fixtures/embassy');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('session.driver', 'array');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->make(\Illuminate\Contracts\Http\Kernel::class)
            ->prependMiddleware(EmbassyFormatMiddleware::class);
    }

    protected function defineRoutes($router): void
    {
        Route::middleware('web')->group(function () {
            Route::get('/customers/{customer}', function (string $customer) {
                $data = [
                    'customer' => ['id' => (int) $customer, 'name' => 'Ahmed', 'balance' => 1500],
                    'invoices' => [],
                ];
                Embassy::provide($data);

                return response()->json($data);
            })->name('customers.show')->middleware('embassy.page:customers.show');

            Route::post('/customers/{customer}/payments', function (Request $request, string $customer) {
                return response()->json(['executed' => true, 'customer' => $customer]);
            })->name('payments.store')->middleware('embassy.token:customers.show,payment');

            Route::post('/customers/{customer}/payments/{payment}/refund', function (string $customer, string $payment) {
                return response()->json(['executed' => true, 'payment' => $payment]);
            })->name('payments.refund')->middleware('embassy.token');

            Route::get('/no-provide/{customer}', function (string $customer) {
                return response()->json(['human_only_secret' => 'HUMAN-ONLY', 'customer' => $customer]);
            })->name('no.provide')->middleware('embassy.page:customers.show');
        });
    }

    private function actingUser(): void
    {
        $user = new class extends User
        {
            protected $guarded = [];

            public $id = 7;
        };
        $this->actingAs($user);
    }

    public function test_query_string_token_does_not_bypass_csrf(): void
    {
        // Real CSRF enforcement (unit-test bypass off).
        $this->app['env'] = 'production';

        $this->post('/customers/42/payments?_embassy_token=bogus', ['amount' => '1500'])
            ->assertStatus(419);
        $this->post('/customers/42/payments', ['amount' => '1500'])
            ->assertStatus(419);
        // Body token exempts CSRF but is then rejected by embassy.token.
        $this->post('/customers/42/payments', ['_embassy_token' => 'bogus', 'amount' => '1500'])
            ->assertStatus(403);
    }

    public function test_token_must_bind_all_route_parameters(): void
    {
        $this->actingUser();
        $secret = app(EmbassyManager::class)->secret();
        $subset = ActionToken::issue(
            $secret, 'payments.refund', ['customer' => '42'], 'POST', ['user_id' => 7]
        );
        $this->post('/customers/42/payments/999/refund', ['_embassy_token' => $subset])
            ->assertStatus(403);

        $extra = ActionToken::issue(
            $secret, 'payments.refund',
            ['customer' => '42', 'payment' => '1', 'extra' => ''], 'POST', ['user_id' => 7]
        );
        $this->post('/customers/42/payments/1/refund', ['_embassy_token' => $extra])
            ->assertStatus(403);

        $exact = ActionToken::issue(
            $secret, 'payments.refund',
            ['customer' => '42', 'payment' => '1'], 'POST', ['user_id' => 7]
        );
        $this->post('/customers/42/payments/1/refund', ['_embassy_token' => $exact])
            ->assertOk();
    }

    public function test_production_claim_store_driver_allowlist(): void
    {
        $this->app['env'] = 'production';
        foreach (['file', 'array', 'null', 'session', 'apc', 'storage', 'failover', 'octane', 'custom'] as $driver) {
            config()->set('cache.stores.probe', ['driver' => $driver]);
            config()->set('cache.default', 'probe');
            try {
                app(EmbassyManager::class)->claimStore();
                $this->fail("driver {$driver} should be rejected in production");
            } catch (EmbassyConfigException) {
                $this->addToAssertionCount(1);
            }
        }
        // Explicitly trusted custom driver passes.
        config()->set('cache.stores.probe', ['driver' => 'array']);
        config()->set('embassy.claim_store_trusted_drivers', ['array']);
        $this->assertNotNull(app(EmbassyManager::class)->claimStore());
    }

    public function test_page_middleware_without_provide_fails_closed_for_agents(): void
    {
        $this->withHeaders(['User-Agent' => 'ChatGPT-User'])->get('/no-provide/42')
            ->assertStatus(406)
            ->assertDontSee('HUMAN-ONLY');
        // Humans are unaffected.
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0', 'Accept' => 'text/html'])
            ->get('/no-provide/42')->assertOk();
    }

    public function test_json_request_without_json_channel_is_406(): void
    {
        Route::middleware('web')->get('/jsonless/{customer}', function (string $customer) {
            return Embassy::page('customers.show', [
                'customer' => ['id' => (int) $customer, 'name' => 'Ahmed', 'balance' => 1],
                'invoices' => [],
            ], ['blade' => 'customer']);
        });
        $this->getJson('/jsonless/42')->assertStatus(406);
    }

    public function test_guest_agent_flow_with_testing_helper(): void
    {
        [$page, $cookies] = $this->embassyAgentGet('/customers/42');
        $page->assertOk();
        $token = $this->embassyToken($page);

        $this->embassyAgentPost('/customers/42/payments', [
            '_embassy_token' => $token, 'amount' => '1500', 'method' => 'cash',
        ], $cookies)->assertOk()->assertJson(['executed' => true]);

        // Replay is one-time.
        $this->embassyAgentPost('/customers/42/payments', [
            '_embassy_token' => $token, 'amount' => '1500', 'method' => 'cash',
        ], $cookies)->assertStatus(409);
    }

    public function test_markdown_action_url_uses_configured_host_not_request_host(): void
    {
        config()->set('app.url', 'https://canonical.example');
        $response = $this->withHeaders(['Accept' => 'text/markdown'])
            ->get('http://attacker.example/customers/42');
        $response->assertOk();
        $response->assertSee('URL: https://canonical.example/customers/42/payments', false);
        $response->assertDontSee('attacker.example', false);
    }

    public function test_secret_is_derived_from_app_key(): void
    {
        $this->assertSame(
            hash_hmac('sha256', 'rupirate-embassy:action-token', (string) config('app.key')),
            app(EmbassyManager::class)->secret(),
        );
    }

    public function test_secret_is_null_without_app_key(): void
    {
        config()->set('app.key', null);
        $this->assertNull(app(EmbassyManager::class)->secret());
    }

    public function test_validate_warns_on_raw_formatter(): void
    {
        $dir = sys_get_temp_dir().'/embassy-raw-'.uniqid();
        mkdir($dir, 0755, true);
        file_put_contents($dir.'/pages.nyml', "show:\n  meta:\n    title: T\n  page:\n    note: :html|raw\n");
        config()->set('embassy.path', $dir);

        try {
            $code = Artisan::call('embassy:validate');
            $this->assertSame(0, $code);
            $this->assertStringContainsString('uses |raw', Artisan::output());
        } finally {
            @unlink($dir.'/pages.nyml');
            @rmdir($dir);
        }
    }

    public function test_validate_accepts_content_formatters_and_nested_each(): void
    {
        $dir = sys_get_temp_dir().'/embassy-content-'.uniqid();
        mkdir($dir, 0755, true);
        file_put_contents($dir.'/pages.nyml', implode("\n", [
            'show:',
            '  meta:',
            '    title: Post',
            '  page:',
            '    body: :post.body|markdown',
            '    rich: :post.html|html',
            '    compiled: :post.blocks|blocks',
            '    blocks:',
            '      each:',
            '        head:',
            '          when: :type = heading',
            '          text: ## :text',
            '        para:',
            '          when: :type = paragraph',
            '          text: :text',
            '',
        ]));
        config()->set('embassy.path', $dir);

        try {
            $code = Artisan::call('embassy:validate');
            $this->assertSame(0, $code, Artisan::output());
            $this->assertStringNotContainsString('uses |raw', Artisan::output());
        } finally {
            @unlink($dir.'/pages.nyml');
            @rmdir($dir);
        }
    }

    public function test_negotiate_facade_alias_still_works(): void
    {
        $this->assertSame('Customers/Show', Negotiate::componentFor('customers.show'));
    }

    public function test_validate_command_recurses_and_checks_forms(): void
    {
        $dir = sys_get_temp_dir().'/embassy-validate-'.uniqid();
        mkdir($dir.'/admin', 0777, true);
        file_put_contents($dir.'/admin/pages.nyml', "show:\n  meta:\n    title: Hi :name\n  page:\n    note: hi\n");
        file_put_contents($dir.'/broken.nyml',
            "show:\n  meta:\n    title: Hi\n  page:\n    payment:\n      form:\n        agent: true\n"
            ."        route: no.such.route\n        fields:\n          amount:\n            label: Amount\n        submit: Go\n");
        config()->set('embassy.path', $dir);

        $code = Artisan::call('embassy:validate');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('unknown route', Artisan::output());

        unlink($dir.'/broken.nyml');
        $code = Artisan::call('embassy:validate');
        $this->assertSame(0, $code);
        $this->assertStringContainsString('admin.pages.show', Artisan::output());

        // Manifest does not require controller data.
        $code = Artisan::call('embassy:validate', ['key' => 'admin.pages.show', '--manifest' => true]);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('"title"', Artisan::output());
    }

    public function test_validate_accepts_parameterized_form_route(): void
    {
        $dir = sys_get_temp_dir().'/embassy-validate-params-'.uniqid();
        mkdir($dir, 0777, true);
        $write = function (string $params) use ($dir): void {
            file_put_contents($dir.'/pages.nyml',
                "show:\n  meta:\n    title: Hi\n  page:\n    payment:\n      form:\n        agent: true\n"
                ."        route: payments.store\n".$params
                ."        fields:\n          amount:\n            label: Amount\n        submit: Go\n");
        };
        config()->set('embassy.path', $dir);

        // Declared param is a placeholder; validation has no controller
        // data, so this must not false-positive as a missing parameter.
        $write("        params:\n          customer: :customer.id\n");
        $this->assertSame(0, Artisan::call('embassy:validate'), Artisan::output());

        // Omitting a required route param still fails.
        $write('');
        $this->assertSame(1, Artisan::call('embassy:validate'));
        $this->assertStringContainsString("needs param 'customer'", Artisan::output());

        // An unknown extra param still fails.
        $write("        params:\n          customer: :customer.id\n          bogus: :bogus.id\n");
        $this->assertSame(1, Artisan::call('embassy:validate'));
        $this->assertStringContainsString('unknown params', Artisan::output());
    }

    public function test_validate_accepts_each_options_and_rejects_removed_keys(): void
    {
        $dir = sys_get_temp_dir().'/embassy-validate-each-'.uniqid();
        mkdir($dir, 0777, true);
        config()->set('embassy.path', $dir);

        $write = function (string $field) use ($dir): void {
            file_put_contents($dir.'/pages.nyml',
                "show:\n  meta:\n    title: Hi\n  page:\n    pick:\n      form:\n        agent: true\n"
                ."        route: payments.store\n        params:\n          customer: :customer.id\n"
                ."        fields:\n          product_id:\n".$field."        submit: Add\n");
        };

        // The general loop inside options: validates without data.
        $write("            label: Product\n            type: select\n"
            ."            options:\n              each: :products\n              value: :id\n"
            ."              label: :name (Rs :price|number)\n");
        $this->assertSame(0, Artisan::call('embassy:validate'), Artisan::output());

        // Removed pre-release keys are unknown field keys now.
        $removed = 'options'.'_from';
        $write("            label: Product\n            type: select\n"
            ."            {$removed}: :products\n");
        $this->assertSame(1, Artisan::call('embassy:validate'));
        $this->assertStringContainsString('unknown field key', Artisan::output());
    }

    public function test_include_inside_multiline_block_is_literal(): void
    {
        $dir = sys_get_temp_dir().'/embassy-include-'.uniqid();
        mkdir($dir, 0777, true);
        file_put_contents($dir.'/pages.nyml',
            "show:\n  meta:\n    title: T\n  page:\n    note: |\n      include: not-a-real-file\n      literal text\n");
        config()->set('embassy.path', $dir);

        [$node] = app(EmbassyManager::class)->loadPageNode('pages.show');
        $content = $node->get('page') ?? $node;
        $this->assertStringContainsString('include: not-a-real-file', (string) $content->childValue('note'));
    }

    public function test_page_key_cannot_traverse_to_sibling_directory(): void
    {
        $base = sys_get_temp_dir().'/embassy-traversal-'.uniqid();
        mkdir($base.'/embassy', 0777, true);
        mkdir($base.'/embassy-evil', 0777, true);
        file_put_contents($base.'/embassy-evil/secret.nyml', "show:\n  title: Secret\n");
        config()->set('embassy.path', $base.'/embassy');

        $this->expectException(EmbassyConfigException::class);
        app(EmbassyManager::class)->loadPageNode('x/../../embassy-evil/secret.show');
    }
}
