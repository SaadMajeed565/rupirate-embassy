<?php

declare(strict_types=1);

namespace Rupirate\Embassy\Core;

/**
 * The exact agent form wire format (golden-locked). Input is a resolved
 * form from FormResolver::resolve() plus the signed token.
 */
final class FormRenderer
{
    private function __construct() {}

    /**
     * text/markdown described action block: method, full URL (base URL +
     * resolved route), each field with label/type/required/options,
     * submit text, and the token field name and value.
     *
     * @param  array<string, mixed>  $resolved
     */
    public static function markdown(array $resolved, string $token, ?string $baseUrl = null): string
    {
        $url = (string) $resolved['url'];
        if ($baseUrl !== null && $baseUrl !== '' && str_starts_with($url, '/')) {
            $url = rtrim($baseUrl, '/').$url;
        }
        $lines = ['[Action]', 'Method: '.$resolved['method'], 'URL: '.$url, 'Fields:'];
        foreach ($resolved['fields'] as $field) {
            $req = ! empty($field['required']) ? 'required' : 'optional';
            $line = '- '.Escaper::escapeValue((string) $field['name'])
                .' ('.Escaper::escapeValue((string) $field['type']).', '.$req.'): '
                .Escaper::escapeValue((string) $field['label']);
            if (! empty($field['options'])) {
                $opts = [];
                foreach ($field['options'] as $opt) {
                    $opts[] = Escaper::escapeValue((string) $opt['value']).'='.Escaper::escapeValue((string) $opt['label']);
                }
                $line .= '; options: '.implode(', ', $opts);
            }
            foreach (['default', 'min', 'max', 'step', 'pattern', 'placeholder', 'autocomplete', 'accept', 'inputmode'] as $attr) {
                if (isset($field[$attr]) && $field[$attr] !== '') {
                    $line .= '; '.$attr.': '.Escaper::escapeValue(Compat::pyStr($field[$attr]));
                }
            }
            if (isset($field['help']) && $field['help'] !== '') {
                $line .= '; help: '.Escaper::escapeValue((string) $field['help']);
            }
            if (($field['type'] ?? null) === 'hidden' && isset($field['default']) && $field['default'] !== '') {
                $line .= '; value: '.Escaper::escapeValue(Compat::pyStr($field['default']));
            }
            $lines[] = $line;
        }
        $lines[] = 'Submit: '.Escaper::escapeValue((string) $resolved['submit']);
        $lines[] = 'Token field: '.Nyml::TOKEN_FIELD;
        $lines[] = 'Token: '.$token;
        $lines[] = '[/Action]';

        return implode("\n", $lines);
    }
}
