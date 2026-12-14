<?php

declare(strict_types=1);

namespace Rupirate\Embassy\Tests\Feature;

use Illuminate\Cache\CacheManager;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase;
use Rupirate\Embassy\Claim\CacheClaimStore;
use Rupirate\Embassy\EmbassyManager;
use Rupirate\Embassy\EmbassyServiceProvider;

/**
 * Exercises the real (non-in-memory) claim store against a shared SQL
 * backend, proving a one-time token can only be claimed once across
 * separate store instances.
 */
class SharedClaimStoreTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [EmbassyServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $app['config']->set('cache.default', 'database');
        $app['config']->set('cache.stores.database', [
            'driver' => 'database',
            'connection' => 'testing',
            'table' => 'cache',
            'lock_connection' => 'testing',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::connection('testing')->create('cache', function ($table): void {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration');
        });
    }

    private function store(): CacheClaimStore
    {
        // A fresh CacheManager per store, so the two stores do not share a
        // memoized Repository instance.
        $factory = new CacheManager($this->app);

        return new CacheClaimStore($factory->store('database'), 'database', false);
    }

    public function test_shared_database_store_claims_a_token_only_once_across_instances(): void
    {
        $first = $this->store();
        $second = $this->store();
        $expires = time() + 60;
        $jti = 'shared-'.bin2hex(random_bytes(8));

        $this->assertTrue($first->claim($jti, $expires));
        $this->assertFalse($second->claim($jti, $expires));
    }

    public function test_database_driver_is_trusted_in_production(): void
    {
        $this->app['env'] = 'production';
        $this->app['config']->set('app.env', 'production');

        $store = $this->app->make(EmbassyManager::class)->claimStore();
        $expires = time() + 60;
        $jti = 'prod-'.bin2hex(random_bytes(8));

        $this->assertTrue($store->claim($jti, $expires));
        $this->assertFalse($store->claim($jti, $expires));
    }
}
