<?php

declare(strict_types=1);

namespace Rupirate\Negotiate\Core;

/**
 * The two exact agent form wire formats (golden-locked). Input is a
 * resolved form from FormResolver::resolve() plus the signed token.
 */
final class FormRenderer
{
    private function __construct()
    {
    }

    /**
     * text/html form: method, action URL, labelled inputs, select
     * options, submit button, signed token as hidden field. Non-GET/POST
     * methods use method="POST" plus a hidden _method field (Laravel
     * method spoofing); the token still binds the real method.
     * $values refills fields (selected option marked); password and file
     * inputs are never refilled.
     *
     * @param array<string, mixed> $resolved
     * @param array<string, mixed> $values
     */
    public static function html(array $resolved, string $token, array $values = []): string
    {
        $method = (string) $resolved['method'];
        $htmlMethod = in_array($method, ['GET', 'POST'], true) ? $method : 'POST';
        $lines = ['<form method="' . $htmlMethod . '" action="'
            . Escaper::html((string) $resolved['url']) . '">'];
        if ($htmlMethod !== $method) {
            $lines[] = '  <input type="hidden" name="_method" value="' . $method . '">';
        }
        $lines[] = '  <input type="hidden" name="' . Nyml::TOKEN_FIELD . '" value="'
            . Escaper::html($token) . '">';
        foreach ($resolved['fields'] as $field) {
            $name = Escaper::html((string) $field['name']);
            $label = Escaper::html((string) $field['label']);
            $req = ! empty($field['required']) ? ' required' : '';
            $fid = 'field-' . $name;
            if ($field['type'] === 'select') {
                $lines[] = '  <label for="' . $fid . '">' . $label . '</label>';
                $lines[] = '  <select id="' . $fid . '" name="' . $name . '"' . $req . '>';
                // Reference compares str(values.get(name, "")).
                $current = array_key_exists($field['name'], $values)
                    ? Compat::pyStr($values[$field['name']]) : '';
                foreach ($field['options'] ?? [] as $opt) {
                    $selected = $current === (string) $opt['value'] ? ' selected' : '';
                    $lines[] = '    <option value="' . Escaper::html((string) $opt['value']) . '"'
                        . $selected . '>' . Escaper::html((string) $opt['label']) . '</option>';
                }
                $lines[] = '  </select>';
            } else {
                $lines[] = '  <label for="' . $fid . '">' . $label . '</label>';
                $refill = '';
                if (array_key_exists($field['name'], $values)
                    && ! in_array($field['type'], ['password', 'file'], true)) {
                    $refill = ' value="' . Escaper::html(Compat::pyStr($values[$field['name']])) . '"';
                }
                $lines[] = '  <input id="' . $fid . '" name="' . $name . '" type="'
                    . Escaper::html((string) $field['type']) . '"' . $refill . $req . '>';
            }
        }
        $lines[] = '  <button type="submit">' . Escaper::html((string) $resolved['submit']) . '</button>';
        $lines[] = '</form>';

        return implode("\n", $lines);
    }

    /**
     * text/markdown described action block: method, full URL (base URL +
     * resolved route), each field with label/type/required/options,
     * submit text, and the token field name and value.
     *
     * @param array<string, mixed> $resolved
     */
    public static function markdown(array $resolved, string $token, ?string $baseUrl = null): string
    {
        $url = (string) $resolved['url'];
        if ($baseUrl !== null && $baseUrl !== '' && str_starts_with($url, '/')) {
            $url = rtrim($baseUrl, '/') . $url;
        }
        $lines = ['[Action]', 'Method: ' . $resolved['method'], 'URL: ' . $url, 'Fields:'];
        foreach ($resolved['fields'] as $field) {
            $req = ! empty($field['required']) ? 'required' : 'optional';
            $line = '- ' . $field['name'] . ' (' . $field['type'] . ', ' . $req . '): '
                . Escaper::escapeValue((string) $field['label']);
            if (! empty($field['options'])) {
                $opts = [];
                foreach ($field['options'] as $opt) {
                    $opts[] = $opt['value'] . '=' . Escaper::escapeValue((string) $opt['label']);
                }
                $line .= '; options: ' . implode(', ', $opts);
            }
            $lines[] = $line;
        }
        $lines[] = 'Submit: ' . Escaper::escapeValue((string) $resolved['submit']);
        $lines[] = 'Token field: ' . Nyml::TOKEN_FIELD;
        $lines[] = 'Token: ' . $token;
        $lines[] = '[/Action]';

        return implode("\n", $lines);
    }
}
