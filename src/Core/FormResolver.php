<?php

declare(strict_types=1);

namespace Rupirate\Embassy\Core;

/**
 * Validate and resolve a form: node (reference _resolve_form).
 *
 * route: is a route name only — literal paths are an error. The caller
 * resolves the name to a URL via options['routes']: either a map
 * name => URL template with {param} placeholders, or a callable
 * resolver fn(string $route, array $params): ?string. Unknown route,
 * missing param, and unknown extra param are clear errors (for the map
 * form; a callable resolver is responsible for its own param checks and
 * signals an unknown route by returning a falsy value).
 *
 * params: values are placeholders or literals, resolved from the same
 * controller data and URL-escaped into the route template.
 *
 * ttl: (optional, seconds) sets this form's action-token lifetime.
 * Default 900 (options['default_ttl'] overrides the default when the
 * form has no ttl: of its own).
 *
 * Resolved shape:
 *   route, params (string map), method, url, agent (bool), ttl (int),
 *   fields (list of name/label/label_template/type/required[/options]),
 *   submit, submit_template.
 * label/submit are placeholder-resolved plain text; the *_template
 * values keep the authored template for the human plain-text/segment
 * payload.
 */
final class FormResolver
{
    private function __construct() {}

    /**
     * @param  array<string, mixed>  $data
     * @param  array{routes?: array<string, string>|callable|null, strict?: bool, filename?: ?string, default_ttl?: ?int}  $options
     * @return array<string, mixed>
     */
    public static function resolve(Node $formNode, array $data, array $options = []): array
    {
        $routes = $options['routes'] ?? null;
        $strict = $options['strict'] ?? true;
        $filename = $options['filename'] ?? null;

        $form = $formNode->toPlain();
        if (! is_array($form)) {
            $form = [];
        }
        $routeNode = $formNode->get('route');
        $route = $routeNode?->value ?? '';
        $routeLine = $routeNode?->line;
        if ($route === '' || str_starts_with($route, '/') || str_contains($route, '://')
            || ! preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.\-]*$/', $route)) {
            throw new NymlError(
                'form route must be a route name (e.g. payments.store), got '
                .Compat::pyRepr($route).'; literal paths are not allowed',
                $routeLine,
                $filename,
            );
        }

        $method = strtoupper(trim(self::scalarString($form['method'] ?? 'POST')));
        $agentForm = strtolower(self::scalarString($form['agent'] ?? '')) === 'true';
        $allowedMethods = $agentForm
            ? ['POST', 'PUT', 'PATCH', 'DELETE']
            : ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE'];
        if (! in_array($method, $allowedMethods, true)) {
            throw new NymlError(
                'form method must be one of '.implode(', ', $allowedMethods)
                .($agentForm ? ' for agent forms (a GET agent form would put the one-time token in the URL)' : '')
                .', got '.Compat::pyRepr($method),
                $formNode->get('method')?->line ?? $routeLine,
                $filename,
            );
        }

        $params = [];
        $paramsNode = $formNode->get('params');
        if ($paramsNode !== null && $paramsNode->isBlock()) {
            foreach ($paramsNode->children as $pname => $pnode) {
                if ($pnode->isBlock()) {
                    throw new NymlError(
                        "form param '{$pname}' must be a placeholder or literal value",
                        $pnode->line,
                        $filename,
                    );
                }
                // Param values are placeholders or literals; resolve unescaped.
                $rendered = TextRenderer::render((string) $pnode->value, $data, [
                    'strict' => $strict,
                    'line' => $pnode->line,
                    'filename' => $filename,
                ]);
                $params[$pname] = str_replace(
                    ['\\|', '\\[', '\\]', '\\`', '\\*', '\\~', '\\\\'],
                    ['|', '[', ']', '`', '*', '~', '\\'],
                    Escaper::unescapeHtml($rendered),
                );
            }
        }

        if ($routes === null) {
            throw new NymlError(
                "no route resolver provided to resolve route '{$route}'",
                $routeLine,
                $filename,
            );
        }
        if (is_callable($routes)) {
            $url = $routes($route, $params);
            if (! $url) {
                throw new NymlError("unknown route '{$route}'", $routeLine, $filename);
            }
            $url = (string) $url;
        } else {
            $template = $routes[$route] ?? null;
            if ($template === null) {
                throw new NymlError("unknown route '{$route}'", $routeLine, $filename);
            }
            preg_match_all('/\{([a-zA-Z0-9_]+)\}/', (string) $template, $matches);
            $needed = $matches[1];
            foreach ($needed as $name) {
                if (! array_key_exists($name, $params)) {
                    throw new NymlError(
                        "route '{$route}' needs param '{$name}'",
                        $routeLine,
                        $filename,
                    );
                }
            }
            $extra = array_values(array_diff(array_keys($params), $needed));
            if ($extra !== []) {
                sort($extra, SORT_STRING);
                throw new NymlError(
                    "route '{$route}' got unknown params ".Compat::pyRepr($extra),
                    $routeLine,
                    $filename,
                );
            }
            $url = (string) $template;
            foreach ($needed as $name) {
                $url = str_replace('{'.$name.'}', Compat::quote((string) $params[$name]), $url);
            }
        }

        $ttlRaw = $form['ttl'] ?? null;
        if ($ttlRaw === null) {
            $ttl = isset($options['default_ttl']) && $options['default_ttl'] !== null
                ? (int) $options['default_ttl']
                : Nyml::DEFAULT_TOKEN_TTL;
            if ($ttl <= 0 || $ttl > ActionToken::MAX_TTL) {
                throw new NymlError(
                    'default token ttl must be between 1 and '.ActionToken::MAX_TTL
                    ." seconds, got {$ttl} (check embassy.token_ttl / EMBASSY_TOKEN_TTL)",
                    $routeLine,
                    $filename,
                );
            }
        } else {
            $ttlString = self::scalarString($ttlRaw);
            if (! preg_match('/^\s*[+-]?\d+\s*$/', $ttlString)) {
                throw new NymlError(
                    'form ttl must be seconds (integer), got '.Compat::pyRepr($ttlString),
                    $routeLine,
                    $filename,
                );
            }
            $ttl = (int) trim($ttlString);
            if ($ttl <= 0 || $ttl > ActionToken::MAX_TTL) {
                throw new NymlError(
                    'form ttl must be between 1 and '.ActionToken::MAX_TTL.' seconds',
                    $routeLine,
                    $filename,
                );
            }
        }

        $plain = static fn (string $template): string => TextRenderer::render($template, $data, [
            'strict' => $strict,
            'filename' => $filename,
            'escape_values' => false,
        ]);

        $fields = [];
        $fieldsPlain = is_array($form['fields'] ?? null) ? $form['fields'] : [];
        foreach ($fieldsPlain as $fname => $fnode) {
            $fnode = is_array($fnode) ? $fnode : [];
            $labelTemplate = self::scalarString($fnode['label'] ?? $fname);
            $type = self::scalarString($fnode['type'] ?? 'text');
            $field = [
                'name' => (string) $fname,
                'label' => $plain($labelTemplate),
                'label_template' => $labelTemplate,
                'type' => $type,
                'required' => self::boolish($fnode['required'] ?? false),
            ];
            foreach (['placeholder', 'default', 'help', 'min', 'max', 'step', 'rows', 'cols', 'pattern', 'autocomplete', 'accept', 'inputmode'] as $attr) {
                if (array_key_exists($attr, $fnode) && $fnode[$attr] !== null && $fnode[$attr] !== '') {
                    $field[$attr] = self::scalarString($fnode[$attr]);
                }
            }
            if (isset($field['help'])) {
                $field['help_template'] = $field['help'];
                $field['help'] = $plain($field['help']);
            }
            if (isset($field['placeholder'])) {
                $field['placeholder_template'] = $field['placeholder'];
                $field['placeholder'] = $plain($field['placeholder']);
            }
            if (isset($field['default']) && str_contains((string) $field['default'], ':')) {
                $field['default_template'] = $field['default'];
                $field['default'] = $plain($field['default']);
            }
            if (isset($fnode['options']) && is_array($fnode['options'])) {
                $field['options'] = self::resolveOptions($fnode['options'], $data, $strict, $filename, $plain);
            }
            $fields[] = $field;
        }

        $submitTemplate = self::scalarString($form['submit'] ?? 'Submit');

        return [
            'route' => $route,
            'params' => $params,
            'method' => $method,
            'url' => $url,
            'agent' => strtolower(self::scalarString($form['agent'] ?? '')) === 'true',
            'ttl' => $ttl,
            'fields' => $fields,
            'submit' => $plain($submitTemplate),
            'submit_template' => $submitTemplate,
        ];
    }

    /** Alias matching the reference public wrapper name. */
    public static function resolveForm(Node $formNode, array $data, array $options = []): array
    {
        return self::resolve($formNode, $data, $options);
    }

    /**
     * Resolve an options: block. Plain entries are static value => label
     * options. An `each:` entry repeats over controller data using the
     * language's general loop concept, with `value:` / `label:` as the
     * per-item templates:
     *
     *   options:
     *     each: :products
     *     value: :id
     *     label: :name (Rs :price|number)
     *
     * Static entries combine with the loop in authored order (static
     * entries written before `each:` come first). `value:` defaults to
     * the item's `id`, then `value` field; `label:` defaults to the
     * item's `name`/`label`/`title`, then the value itself. Without an
     * `each:` entry every entry is static, exactly as before.
     *
     * @param  array<string, mixed>  $optionsNode
     * @param  array<string, mixed>  $data
     * @return list<array{value: string, label: string, label_template: string, dynamic?: bool}>
     */
    private static function resolveOptions(array $optionsNode, array $data, bool $strict, ?string $filename, callable $plain): array
    {
        if (! array_key_exists('each', $optionsNode)) {
            $options = [];
            foreach ($optionsNode as $value => $label) {
                $optionTemplate = self::scalarString($label);
                $options[] = [
                    'value' => (string) $value,
                    'label' => $plain($optionTemplate),
                    'label_template' => $optionTemplate,
                ];
            }

            return $options;
        }

        foreach (['each', 'value', 'label'] as $key) {
            if (isset($optionsNode[$key]) && is_array($optionsNode[$key])) {
                throw new NymlError(
                    "options {$key} must be a placeholder or literal value",
                    null,
                    $filename,
                );
            }
        }

        $options = [];
        foreach ($optionsNode as $value => $label) {
            if ($value === 'value' || $value === 'label') {
                continue; // per-item templates for the loop, not options
            }
            if ($value === 'each') {
                $options = array_merge(
                    $options,
                    self::eachOptions($optionsNode, $data, $strict, $filename),
                );
                continue;
            }
            $optionTemplate = self::scalarString($label);
            $options[] = [
                'value' => (string) $value,
                'label' => $plain($optionTemplate),
                'label_template' => $optionTemplate,
            ];
        }

        return $options;
    }

    /**
     * The `each:` loop inside an options: block (see resolveOptions).
     * Value and label stay separate structured fields; data values are
     * escaped by the renderers, never interpolated into markup here.
     *
     * @param  array<string, mixed>  $optionsNode
     * @param  array<string, mixed>  $data
     * @return list<array{value: string, label: string, label_template: string, dynamic: bool}>
     */
    private static function eachOptions(array $optionsNode, array $data, bool $strict, ?string $filename): array
    {
        $from = trim(self::scalarString($optionsNode['each']));
        $path = str_starts_with($from, ':') ? substr($from, 1) : $from;
        if (! preg_match('/^[a-z_][a-z0-9_]*(?:\.(?:[a-z0-9_]+|[0-9]+))*$/', $path)) {
            throw new NymlError(
                "options each must be a data path like :products, got '{$from}'",
                null,
                $filename,
            );
        }
        $items = TextRenderer::resolve($path, [$data], null, $strict, $filename);
        if ($items === null) {
            return [];
        }
        $items = HumanProps::items($items);
        if (count($items) > 1000) {
            throw new NymlError(
                "options each :{$path} has more than 1000 items; paginate or filter the data first",
                null,
                $filename,
            );
        }
        $valueTemplate = isset($optionsNode['value'])
            ? self::scalarString($optionsNode['value'])
            : null;
        $labelTemplate = isset($optionsNode['label'])
            ? self::scalarString($optionsNode['label'])
            : null;

        $options = [];
        foreach ($items as $item) {
            $value = self::eachOptionValue($valueTemplate, $item, $data, $path, $strict, $filename);
            if ($value === null) {
                continue; // non-strict: skip items with no scalar value
            }
            if ($labelTemplate !== null) {
                $label = TextRenderer::render($labelTemplate, $data, [
                    'item' => $item,
                    'strict' => $strict,
                    'filename' => $filename,
                    'escape_values' => false,
                ]);
                $template = $labelTemplate;
            } else {
                $label = null;
                foreach (['name', 'label', 'title'] as $key) {
                    if (Compat::scopeHas($item, $key)) {
                        $label = Compat::scopeGet($item, $key);
                        break;
                    }
                }
                $label = $label === null ? $value : Compat::pyStr($label);
                $template = $label;
            }
            $options[] = [
                'value' => $value,
                'label' => $label,
                'label_template' => $template,
                // Label already resolved per item; human props must not
                // re-render it against page data.
                'dynamic' => true,
            ];
        }

        return $options;
    }

    /**
     * Per-item option value: the `value:` template rendered against the
     * item, or the item's `id`/`value` field when no template is given.
     * A single-placeholder template must resolve to a scalar; anything
     * else is an error in strict mode and skips the item otherwise.
     */
    private static function eachOptionValue(?string $valueTemplate, mixed $item, array $data, string $path, bool $strict, ?string $filename): ?string
    {
        if ($valueTemplate === null) {
            $value = null;
            foreach (['id', 'value'] as $key) {
                if (Compat::scopeHas($item, $key)) {
                    $value = Compat::scopeGet($item, $key);
                    break;
                }
            }
            if ($value === null || is_array($value) || is_object($value)) {
                if ($strict) {
                    throw new NymlError(
                        "options each :{$path} item has no scalar 'id' value",
                        null,
                        $filename,
                    );
                }

                return null;
            }

            return Compat::pyStr($value);
        }

        if (preg_match('/^:([a-z_][a-z0-9_]*(?:\.(?:[a-z0-9_]+|[0-9]+))*)$/', trim($valueTemplate), $m)) {
            $value = TextRenderer::resolve($m[1], [$item, $data], null, $strict, $filename);
            if ($value === null || is_array($value) || is_object($value)) {
                if ($strict) {
                    throw new NymlError(
                        "options each :{$path} item has no scalar value for ':{$m[1]}'",
                        null,
                        $filename,
                    );
                }

                return null;
            }

            return Compat::pyStr($value);
        }

        return TextRenderer::render($valueTemplate, $data, [
            'item' => $item,
            'strict' => $strict,
            'filename' => $filename,
            'escape_values' => false,
        ]);
    }

    private static function scalarString(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return is_array($value) ? Compat::pyRepr($value) : Compat::pyStr($value);
    }

    private static function boolish(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        $v = strtolower(trim(self::scalarString($value)));

        return in_array($v, ['true', '1', 'yes', 'on'], true);
    }
}
