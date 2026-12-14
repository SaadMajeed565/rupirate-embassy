<?php

namespace Rupirate\Embassy\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Orchestra\Testbench\TestCase;
use Rupirate\Embassy\Core\Parser;
use Rupirate\Embassy\EmbassyServiceProvider;

class MakeNymlCommandTest extends TestCase
{
    private string $path;

    protected function getPackageProviders($app): array
    {
        return [EmbassyServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        $app['config']->set('embassy.path', $this->path);
    }

    protected function defineRoutes($router): void
    {
        $router->post('/payments', fn (): string => 'ok')->name('payments.store');
    }

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir().'/embassy-make-'.bin2hex(random_bytes(6));
        parent::setUp();
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->path);
        parent::tearDown();
    }

    public function test_it_creates_a_page_file_and_text_node(): void
    {
        $exit = Artisan::call('embassy:make', ['key' => 'customers.show']);

        $file = $this->path.'/customers.nyml';
        $this->assertSame(0, $exit);
        $this->assertFileExists($file);
        $this->assertStringContainsString('show:', (string) file_get_contents($file));
        $this->assertArrayHasKey('show', Parser::parse((string) file_get_contents($file))->children);
    }

    public function test_it_creates_nested_files_and_appends_other_page_nodes(): void
    {
        $this->assertSame(0, Artisan::call('embassy:make', ['key' => 'admin.customers.show']));
        $this->assertSame(0, Artisan::call('embassy:make', ['key' => 'admin.customers.index']));

        $root = Parser::parse((string) file_get_contents($this->path.'/admin/customers.nyml'));
        $this->assertSame(['show', 'index'], $root->keys());
    }

    public function test_it_generates_an_agent_form_from_options(): void
    {
        $exit = Artisan::call('embassy:make', [
            'key' => 'customers.show',
            '--form' => 'payment',
            '--route' => 'payments.store',
            '--method' => 'POST',
            '--params' => ['customer=:customer.id'],
            '--field' => ['amount:number:required:Amount', 'method:select:Cash or bank'],
        ]);

        $this->assertSame(0, $exit);
        $source = (string) file_get_contents($this->path.'/customers.nyml');
        $this->assertStringContainsString('route: payments.store', $source);
        $this->assertStringContainsString('customer: :customer.id', $source);
        $this->assertStringContainsString('required: true', $source);
        $this->assertStringContainsString('label: Cash or bank', $source);

        $form = Parser::parse($source)->get('show')?->get('page')?->get('payment')?->get('form');
        $this->assertNotNull($form);
        $this->assertSame('payments.store', $form->childValue('route'));
        $this->assertSame('POST', $form->childValue('method'));
    }

    public function test_generated_form_without_fields_validates(): void
    {
        $this->assertSame(0, Artisan::call('embassy:make', [
            'key' => 'customers.show',
            '--form' => 'payment',
            '--route' => 'payments.store',
        ]));
        $this->assertSame(0, Artisan::call('embassy:validate', ['key' => 'customers.show']));
    }

    public function test_it_refuses_duplicate_pages_and_invalid_input(): void
    {
        $this->assertSame(0, Artisan::call('embassy:make', ['key' => 'customers.show']));
        $this->assertSame(1, Artisan::call('embassy:make', ['key' => 'customers.show']));
        $this->assertSame(1, Artisan::call('embassy:make', ['key' => 'customers']));
        $this->assertSame(1, Artisan::call('embassy:make', ['key' => 'customers.show', '--form' => 'payment']));
        $this->assertSame(1, Artisan::call('embassy:make', [
            'key' => 'customers.other',
            '--form' => 'payment',
            '--route' => 'payments.store',
            '--method' => 'GET',
        ]));
    }

    private function removeDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $entry) {
            $path = $dir.'/'.$entry;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }
}
