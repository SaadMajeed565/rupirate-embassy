<?php

declare(strict_types=1);

namespace Rupirate\Negotiate\Tests\Core;

use PHPUnit\Framework\TestCase;
use Rupirate\Negotiate\Core\ActionToken;
use Rupirate\Negotiate\Core\AgentRenderer;
use Rupirate\Negotiate\Core\FormResolver;
use Rupirate\Negotiate\Core\HumanProps;
use Rupirate\Negotiate\Core\Nyml;
use Rupirate\Negotiate\Core\Parser;
use Rupirate\Negotiate\Core\SubmitResponseRenderer;

/**
 * Shared NYML v0.3 golden files, reproduced byte for byte from PHP.
 * Mirrors test_golden_files_byte_for_byte() in test_nyml.py.
 *
 * Golden directory lookup: $NYML_GOLDEN_DIR, then
 * <package>/../negotiate-nyml/golden (the reference workspace layout),
 * then <package>/golden.
 */
class GoldenTest extends TestCase
{
    private string $base;

    /** @var array<string, mixed> */
    private array $config;

    /** @var array<string, mixed> */
    private array $data;

    protected function setUp(): void
    {
        $packageRoot = dirname(__DIR__, 2);
        $candidates = array_filter([
            getenv('NYML_GOLDEN_DIR') ?: null,
            $packageRoot . '/../negotiate-nyml/golden',
            $packageRoot . '/golden',
        ]);
        foreach ($candidates as $candidate) {
            if (is_file($candidate . '/customers.nyml')) {
                $this->base = $candidate;
                break;
            }
        }
        if (! isset($this->base)) {
            $this->markTestSkipped(
                'NYML golden files not found (set NYML_GOLDEN_DIR); tried: '
                . implode(', ', $candidates),
            );
        }
        $this->config = json_decode(
            file_get_contents($this->base . '/customers.config.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $this->data = json_decode(
            file_get_contents($this->base . '/customers.data.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
    }

    private function golden(string $name): string
    {
        return file_get_contents($this->base . '/' . $name);
    }

    public function testGoldenFilesByteForByte(): void
    {
        $this->assertSame(Nyml::SPEC_VERSION, trim($this->golden('VERSION')));

        $cfg = $this->config;
        $tree = Parser::parse($this->golden('customers.nyml'), 'customers.nyml');
        // Renderers/props take the PAGE node, as in the reference:
        // render_agent_html(tree["show"], ...) / human_props(tree["show"], ...).
        $page = $tree->get('show');
        $this->assertNotNull($page);

        $renderer = new AgentRenderer([
            'secret' => $cfg['secret'],
            'routes' => $cfg['routes'],
            'base_url' => $cfg['base_url'],
            'now' => $cfg['now'],
            'user_id' => $cfg['user_id'],
            'nonce' => $cfg['nonce'],
        ]);
        $this->assertSame(
            $this->golden('customers.agent.html'),
            $renderer->renderHtml($page, $this->data),
        );
        $this->assertSame(
            $this->golden('customers.agent.md'),
            $renderer->renderMarkdown($page, $this->data),
        );

        // Human JSON: decoded structure must match exactly (key order
        // included), and the 2-space pretty encoding the Python test
        // uses (json.dumps(..., ensure_ascii=False, indent=2) + "\n")
        // must match byte for byte. PHP's JSON_PRETTY_PRINT indents by
        // 4 spaces, so a small Python-compatible encoder is used here.
        $props = HumanProps::build($page, $this->data, ['routes' => $cfg['routes']]);
        $expectedHuman = $this->golden('customers.human.json');
        $this->assertSame(
            json_decode($expectedHuman, true, flags: JSON_THROW_ON_ERROR),
            $props,
        );
        $this->assertSame($expectedHuman, self::pythonJson($props) . "\n");
    }

    public function testGoldenSubmitResponsesByteForByte(): void
    {
        $cfg = $this->config;
        $tree = Parser::parse($this->golden('customers.nyml'), 'customers.nyml');
        $page = $tree->get('show');
        $form = FormResolver::resolve(
            $page->get('payment')->get('form'),
            $this->data,
            ['routes' => $cfg['routes']],
        );
        $fresh = ActionToken::issue(
            $cfg['secret'],
            $form['route'],
            $form['params'],
            $form['method'],
            [
                'now' => $cfg['now'],
                'ttl' => $form['ttl'],
                'user_id' => $cfg['user_id'],
                'nonce' => $cfg['fresh_nonce'],
            ],
        );

        $cases = [
            'customers.submit-success.md' => SubmitResponseRenderer::render([
                'outcome' => 'success',
                'accept' => 'text/markdown',
                'flash' => $cfg['flash'],
                'location' => $cfg['location'],
            ]),
            'customers.submit-success.html' => SubmitResponseRenderer::render([
                'outcome' => 'success',
                'accept' => 'text/html',
                'flash' => $cfg['flash'],
                'location' => $cfg['location'],
            ]),
            'customers.submit-validation.md' => SubmitResponseRenderer::render([
                'outcome' => 'validation',
                'accept' => 'text/markdown',
                'errors' => $cfg['errors'],
                'previous_input' => $cfg['previous_input'],
                'form' => $form,
                'fresh_token' => $fresh,
                'base_url' => $cfg['base_url'],
            ]),
            'customers.submit-validation.html' => SubmitResponseRenderer::render([
                'outcome' => 'validation',
                'accept' => 'text/html',
                'errors' => $cfg['errors'],
                'previous_input' => $cfg['previous_input'],
                'form' => $form,
                'fresh_token' => $fresh,
                'base_url' => $cfg['base_url'],
            ]),
        ];

        foreach ($cases as $name => $resp) {
            $this->assertSame($this->golden($name), $resp['body'], $name);
            $this->assertSame('private, no-store', $resp['headers']['Cache-Control'], $name);
        }
        $this->assertSame(200, $cases['customers.submit-success.md']['status']);
        $this->assertSame(422, $cases['customers.submit-validation.md']['status']);
    }

    /**
     * json.dumps(value, ensure_ascii=False, indent=2) equivalent for the
     * human-props shape (assoc arrays are objects, lists are arrays).
     * Note: an empty PHP array encodes as [] — the golden props contain
     * no empty containers, and the decoded comparison above is the
     * structural check.
     */
    private static function pythonJson(mixed $value, int $depth = 0): string
    {
        $indent = str_repeat('  ', $depth);
        $childIndent = str_repeat('  ', $depth + 1);
        if (is_array($value)) {
            if ($value === []) {
                return '[]';
            }
            if (array_is_list($value)) {
                $items = array_map(
                    static fn (mixed $item): string => $childIndent . self::pythonJson($item, $depth + 1),
                    $value,
                );

                return "[\n" . implode(",\n", $items) . "\n" . $indent . ']';
            }
            $items = [];
            foreach ($value as $key => $item) {
                $items[] = $childIndent . self::pythonJson((string) $key, $depth + 1)
                    . ': ' . self::pythonJson($item, $depth + 1);
            }

            return "{\n" . implode(",\n", $items) . "\n" . $indent . '}';
        }

        return json_encode(
            $value,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS
                | JSON_THROW_ON_ERROR,
        );
    }
}
