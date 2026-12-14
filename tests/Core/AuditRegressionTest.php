<?php

namespace Rupirate\Embassy\Tests\Core;

use PHPUnit\Framework\TestCase;
use Rupirate\Embassy\Core\AcceptNegotiator;
use Rupirate\Embassy\Core\ActionToken;
use Rupirate\Embassy\Core\AgentRenderer;
use Rupirate\Embassy\Core\HumanProps;
use Rupirate\Embassy\Core\InMemoryClaimStore;
use Rupirate\Embassy\Core\NymlError;
use Rupirate\Embassy\Core\Parser;
use Rupirate\Embassy\Core\SubmitResponseRenderer;
use Rupirate\Embassy\Core\TextRenderer;

/**
 * Regression tests for the 2026-12-12 audit fixes.
 */
class AuditRegressionTest extends TestCase
{
    private function renderer(array $opts = []): AgentRenderer
    {
        return new AgentRenderer(array_merge([
            'secret' => 'test-secret-long-enough',
            'routes' => ['payments.store' => '/customers/{customer}/payments'],
        ], $opts));
    }

    public function test_data_value_cannot_inject_link_through_label(): void
    {
        $tree = Parser::parse("show:\n  help: See [:name](/safe) now\n");
        $data = ['name' => 'x](https://evil.example/phish) y'];
        $md = $this->renderer()->renderMarkdown($tree->get('show'), $data);
        $this->assertStringContainsString('[x\\](https://evil.example/phish) y](/safe)', $md);
        $this->assertStringNotContainsString('[x](https://evil.example', $md);
    }

    public function test_data_value_cannot_spoof_emphasis_or_list(): void
    {
        $tree = Parser::parse("show:\n  title: :name\n");
        $md = $this->renderer()->renderMarkdown($tree->get('show'), ['name' => '**bold**']);
        $this->assertStringContainsString('\\*\\*bold\\*\\*', $md);
        $md = $this->renderer()->renderMarkdown($tree->get('show'), ['name' => ' - list item']);
        $this->assertStringNotContainsString("\n- list item", $md);
        $md = $this->renderer()->renderMarkdown($tree->get('show'), ['name' => '~~gone~~']);
        $this->assertStringContainsString('\\~\\~gone\\~\\~', $md);
    }

    public function test_data_value_cannot_start_block_after_template_leading_space(): void
    {
        foreach (['# PWN', '- item', '1. one', '---'] as $value) {
            $tree = Parser::parse("show:\n  title:  :name\n");
            $md = $this->renderer()->renderMarkdown($tree->get('show'), ['name' => $value]);
            $this->assertStringContainsString("\u{200B}", $md, "value {$value} should be neutralised");
        }

        // Mid-line values are not prefixed with a zero-width space.
        $tree = Parser::parse("show:\n  title: Label: :name\n");
        $md = $this->renderer()->renderMarkdown($tree->get('show'), ['name' => '# not-a-heading']);
        $this->assertStringContainsString('Label: # not-a-heading', $md);
    }

    public function test_verify_with_claim_at_pre_controller_stage_does_not_claim_or_fail(): void
    {
        $store = new InMemoryClaimStore();
        $token = ActionToken::issue('secret', 'r.store', [], 'POST', ['ttl' => 60]);
        $opts = ['claim' => true, 'claim_store' => $store, 'stage' => 'auth'];

        $this->assertTrue(ActionToken::verify($token, 'secret', 'r.store', [], 'POST', $opts));
        $jti = ActionToken::decodeUnverified($token)['jti'];
        $this->assertFalse($store->isClaimed($jti));
    }

    public function test_table_cell_pipe_in_value_does_not_split_column(): void
    {
        $tree = Parser::parse("show:\n  t: |\n    | Name | Note |\n    | --- | --- |\n    | :name | ok |\n");
        $md = $this->renderer()->renderMarkdown($tree->get('show'), ['name' => 'a | b']);
        $this->assertStringContainsString('| a \| b | ok |', $md);
    }

    public function test_vars_defaults_work_in_core_and_are_not_rendered(): void
    {
        $tree = Parser::parse("show:\n  vars:\n    currency: Rs\n  balance: Due :currency :amount\n");
        $md = $this->renderer()->renderMarkdown($tree->get('show'), ['amount' => 5]);
        $this->assertStringContainsString('Due Rs 5', $md);
        $this->assertStringNotContainsString("\nRs\n", $md);
        $props = HumanProps::build($tree->get('show'), ['amount' => 5]);
        $this->assertSame(['balance' => 'Due Rs 5'], $props['strings']);
    }

    public function test_when_inside_audience_block_is_honoured(): void
    {
        $tree = Parser::parse("show:\n  agent_only:\n    when: :flag\n    help: Secret agent help\n  title: Hi\n");
        $md = $this->renderer()->renderMarkdown($tree->get('show'), ['flag' => false]);
        $this->assertStringNotContainsString('Secret agent help', $md);

        $tree = Parser::parse("show:\n  human_only:\n    when: :flag\n    help: Human help\n  title: Hi\n");
        $props = HumanProps::build($tree->get('show'), ['flag' => false]);
        $this->assertArrayNotHasKey('help', $props['strings']);
    }

    public function test_bare_path_condition_is_an_error_not_truthy(): void
    {
        $tree = Parser::parse("show:\n  warning:\n    when: customer.overdue\n    text: Overdue\n");
        $this->expectException(NymlError::class);
        $this->expectExceptionMessageMatches('/invalid condition/');
        $this->renderer()->renderMarkdown($tree->get('show'), ['customer' => ['overdue' => false]]);
    }

    public function test_human_only_form_with_bad_route_does_not_break_agent_render(): void
    {
        $tree = Parser::parse(
            "show:\n  title: Hi\n  payment:\n    form:\n      agent: false\n"
            ."      route: no.such.route\n      fields:\n        amount:\n          label: Amount\n      submit: Go\n"
        );
        $md = $this->renderer()->renderMarkdown($tree->get('show'), []);
        $this->assertStringContainsString('Hi', $md);
        $this->assertStringNotContainsString('[Action]', $md);
    }

    public function test_agent_form_method_is_validated(): void
    {
        foreach (['GET', 'POST"><script>alert(1)</script>', 'FETCH'] as $method) {
            $tree = Parser::parse(
                "show:\n  payment:\n    form:\n      agent: true\n      route: payments.store\n"
                ."      params:\n        customer: 42\n      method: {$method}\n"
                ."      fields:\n        amount:\n          label: Amount\n      submit: Go\n"
            );
            try {
                $this->renderer()->renderMarkdown($tree->get('show'), []);
                $this->fail("method {$method} should be rejected");
            } catch (NymlError $e) {
                $this->assertStringContainsString('form method must be one of', $e->getMessage());
            }
        }
    }

    public function test_human_get_form_is_still_allowed(): void
    {
        $tree = Parser::parse(
            "show:\n  search:\n    form:\n      agent: false\n      route: payments.store\n"
            ."      params:\n        customer: 42\n      method: GET\n"
            ."      fields:\n        q:\n          label: Search\n      submit: Go\n"
        );
        $props = HumanProps::build($tree->get('show'), [], [
            'routes' => ['payments.store' => '/customers/{customer}/payments'],
        ]);
        $this->assertSame('GET', $props['forms']['search']['method']);
    }

    public function test_token_ttl_is_bounded(): void
    {
        $this->expectException(NymlError::class);
        ActionToken::issue('secret', 'payments.store', [], 'POST', ['ttl' => 999999999]);
    }

    public function test_form_ttl_is_bounded(): void
    {
        $tree = Parser::parse(
            "show:\n  payment:\n    form:\n      agent: true\n      route: payments.store\n"
            ."      params:\n        customer: 42\n      ttl: 999999999\n"
            ."      fields:\n        amount:\n          label: Amount\n      submit: Go\n"
        );
        $this->expectException(NymlError::class);
        $this->expectExceptionMessageMatches('/form ttl must be between/');
        $this->renderer()->renderMarkdown($tree->get('show'), []);
    }

    public function test_dynamic_form_options_with_each_loop(): void
    {
        $tree = Parser::parse(
            "show:\n  add_item:\n    form:\n      agent: true\n      route: payments.store\n"
            ."      params:\n        customer: 42\n      fields:\n        product_id:\n"
            ."          label: Product\n          type: select\n          required: true\n"
            ."          options:\n            each: :products\n            value: :id\n"
            ."            label: :name (Rs :price|number)\n      submit: Add\n"
        );
        $data = ['products' => [
            ['id' => 4, 'name' => 'Croissant', 'price' => 350],
            ['id' => 5, 'name' => 'Muffin <b>', 'price' => 300],
        ]];
        $md = $this->renderer()->renderMarkdown($tree->get('show'), $data);
        $this->assertStringContainsString('4=Croissant (Rs 350)', $md);
        $this->assertStringContainsString('5=Muffin &lt;b&gt;', $md);

        $props = HumanProps::build($tree->get('show'), $data, [
            'routes' => ['payments.store' => '/customers/{customer}/payments'],
        ]);
        $this->assertSame('4', $props['forms']['add_item']['fields'][0]['options'][0]['value']);
        $this->assertSame('Croissant (Rs 350)', $props['forms']['add_item']['fields'][0]['options'][0]['label']);
    }

    public function test_each_options_static_defaults_and_radio(): void
    {
        // Static entries combine in authored order; value/label default
        // to the item's id and name when the templates are omitted.
        $tree = Parser::parse(
            "show:\n  pick:\n    form:\n      agent: true\n      route: payments.store\n"
            ."      params:\n        customer: 42\n      fields:\n        product_id:\n"
            ."          label: Product\n          type: radio\n"
            ."          options:\n            none: None\n            each: :products\n      submit: Add\n"
        );
        $data = ['products' => [['id' => 4, 'name' => 'Croissant']]];
        $md = $this->renderer()->renderMarkdown($tree->get('show'), $data);
        $this->assertStringContainsString('none=None', $md);
        $this->assertStringContainsString('4=Croissant', $md);
        $this->assertLessThan(strpos($md, '4=Croissant'), strpos($md, 'none=None'));
    }

    public function test_each_options_reject_non_scalar_and_over_cap(): void
    {
        $tree = Parser::parse(
            "show:\n  pick:\n    form:\n      agent: true\n      route: payments.store\n"
            ."      params:\n        customer: 42\n      fields:\n        product_id:\n"
            ."          label: Product\n          type: select\n"
            ."          options:\n            each: :products\n            value: :meta\n      submit: Add\n"
        );
        try {
            $this->renderer()->renderMarkdown($tree->get('show'), [
                'products' => [['id' => 4, 'meta' => ['nested']]],
            ]);
            $this->fail('non-scalar option value should error in strict mode');
        } catch (NymlError $e) {
            $this->assertStringContainsString('no scalar value', $e->getMessage());
        }

        $many = array_map(fn (int $i) => ['id' => $i, 'name' => "P{$i}"], range(1, 1001));
        $tree = Parser::parse(
            "show:\n  pick:\n    form:\n      agent: true\n      route: payments.store\n"
            ."      params:\n        customer: 42\n      fields:\n        product_id:\n"
            ."          label: Product\n          type: select\n"
            ."          options:\n            each: :products\n      submit: Add\n"
        );
        $this->expectException(NymlError::class);
        $this->expectExceptionMessageMatches('/more than 1000 items/');
        $this->renderer()->renderMarkdown($tree->get('show'), ['products' => $many]);
    }

    public function test_removed_option_keys_are_not_reserved(): void
    {
        // The pre-release feature-specific option keys were removed
        // before 0.5.0; they are ordinary unknown field keys now and
        // must not silently produce dynamic options.
        $removed = 'options'.'_from';
        $tree = Parser::parse(
            "show:\n  pick:\n    form:\n      agent: true\n      route: payments.store\n"
            ."      params:\n        customer: 42\n      fields:\n        product_id:\n"
            ."          label: Product\n          type: select\n"
            ."          {$removed}: :products\n      submit: Add\n"
        );
        $md = $this->renderer()->renderMarkdown($tree->get('show'), [
            'products' => [['id' => 4, 'name' => 'Croissant']],
        ]);
        $this->assertStringNotContainsString('4=Croissant', $md);
        $this->assertStringNotContainsString('options:', $md);
    }

    public function test_glued_placeholder_is_strict_error(): void
    {
        try {
            TextRenderer::render(':product_name x:quantity', ['product_name' => 'Tea', 'quantity' => 2]);
            $this->fail('glued placeholder should error in strict mode');
        } catch (NymlError $e) {
            $this->assertStringContainsString("write 'x :quantity'", $e->getMessage());
        }
        // Non-strict (production) keeps the literal, never throws.
        $this->assertSame(
            'Tea x:quantity',
            TextRenderer::render(':product_name x:quantity', ['product_name' => 'Tea'], ['strict' => false])
        );
        // Times and URLs are not placeholders.
        $this->assertSame('at 12:30 see https://example.test/a', TextRenderer::render('at 12:30 see https://example.test/a', []));
    }

    public function test_accept_preference_compares_quality(): void
    {
        $this->assertFalse(AcceptNegotiator::prefersMarkdown('text/html, text/markdown;q=0.1'));
        $this->assertFalse(AcceptNegotiator::prefersMarkdown('application/json, text/markdown;q=0.1'));
        $this->assertTrue(AcceptNegotiator::prefersMarkdown('text/markdown'));
        $this->assertTrue(AcceptNegotiator::prefersMarkdown('text/markdown, text/html;q=0.9'));
    }

    public function test_previous_input_is_not_echoed_without_form_schema(): void
    {
        $out = SubmitResponseRenderer::previousInput([
            'new_password' => 'p1',
            'amount' => '5',
            'tags' => ['a', 'b'],
        ], null);
        $this->assertSame([], $out);
    }

    public function test_lower_formatter_is_unicode_aware(): void
    {
        $this->assertSame('äöü abc', TextRenderer::render(':name|lower', ['name' => 'ÄÖÜ ABC']));
    }

    public function test_parser_strips_utf8_bom(): void
    {
        $tree = Parser::parse("\xEF\xBB\xBFshow:\n  title: Hi\n");
        $this->assertSame('Hi', $tree->get('show')->childValue('title'));
    }

    public function test_nested_list_and_form_keys_use_paths(): void
    {
        $tree = Parser::parse(
            "show:\n  section:\n    invoices:\n      heading: ## Invoices\n      each: - :number\n"
            ."    payment:\n      form:\n        agent: false\n        route: payments.store\n"
            ."        params:\n          customer: 42\n        fields:\n          amount:\n            label: Amount\n        submit: Go\n"
        );
        $props = HumanProps::build($tree->get('show'), ['invoices' => [['number' => 1]]], [
            'routes' => ['payments.store' => '/customers/{customer}/payments'],
        ]);
        $this->assertArrayHasKey('section.invoices', $props['lists']);
        $this->assertArrayHasKey('section.payment', $props['forms']);
    }
}
