<?php

declare(strict_types=1);

namespace Rupirate\Embassy\Core;

/**
 * The two exact agent form wire formats (golden-locked). Input is a
 * resolved form from FormResolver::resolve() plus the signed token.
 */
final class FormRenderer
{
    private function __construct() {}

    /**
     * text/html form: method, action URL, labelled inputs, select
     * options, submit button, signed token as hidden field. Non-GET/POST
     * methods use method="POST" plus a hidden _method field (Laravel
     * method spoofing); the token still binds the real method.
     * $values refills fields (selected option marked); password and file
     * inputs are never refilled.
     *
     * @param  array<string, mixed>  $resolved
     * @param  array<string, mixed>  $values
     */
    public static function html(array $resolved, string $token, array $values = []): string
    {
        $method = (string) $resolved['method'];
        $htmlMethod = in_array($method, ['GET', 'POST'], true) ? $method : 'POST';
        $hasFile = false;
        foreach (($resolved['fields'] ?? []) as $f) {
            if (($f['type'] ?? '') === 'file') {
                $hasFile = true;
                break;
            }
        }
        $enctype = $hasFile ? ' enctype="multipart/form-data"' : '';
        $lines = ['<form method="'.$htmlMethod.'" action="'
            .Escaper::html((string) $resolved['url']).'"'.$enctype.'>'];
        if ($htmlMethod !== $method) {
            $lines[] = '  <input type="hidden" name="_method" value="'.Escaper::html($method).'">';
        }
        $lines[] = '  <input type="hidden" name="'.Nyml::TOKEN_FIELD.'" value="'
            .Escaper::html($token).'">';
        foreach ($resolved['fields'] as $field) {
            $name = Escaper::html((string) $field['name']);
            $label = Escaper::html((string) $field['label']);
            $req = ! empty($field['required']) ? ' required' : '';
            $fid = 'field-'.$name;
            $type = (string) ($field['type'] ?? 'text');
            $help = isset($field['help']) ? '<p class="help">'.Escaper::html((string) $field['help']).'</p>' : '';
            $attrs = '';
            foreach (['placeholder', 'min', 'max', 'step', 'rows', 'cols', 'pattern', 'autocomplete', 'accept', 'inputmode'] as $attr) {
                if (isset($field[$attr]) && $field[$attr] !== '') {
                    $attrs .= ' '.$attr.'="'.Escaper::html((string) $field[$attr]).'"';
                }
            }
            $current = array_key_exists($field['name'], $values)
                ? $values[$field['name']]
                : ($field['default'] ?? null);

            if ($type === 'select') {
                $lines[] = '  <label for="'.$fid.'">'.$label.'</label>';
                $lines[] = '  <select id="'.$fid.'" name="'.$name.'"'.$req.$attrs.'>';
                $currentStr = $current === null ? '' : Compat::pyStr($current);
                foreach ($field['options'] ?? [] as $opt) {
                    $selected = $currentStr === (string) $opt['value'] ? ' selected' : '';
                    $lines[] = '    <option value="'.Escaper::html((string) $opt['value']).'"'.$selected.'>'.Escaper::html((string) $opt['label']).'</option>';
                }
                $lines[] = '  </select>';
                if ($help) {
                    $lines[] = '  '.$help;
                }
            } elseif ($type === 'textarea') {
                $lines[] = '  <label for="'.$fid.'">'.$label.'</label>';
                $value = ($current === null || $type === 'password') ? '' : Escaper::html(Compat::pyStr($current));
                $lines[] = '  <textarea id="'.$fid.'" name="'.$name.'"'.$req.$attrs.'>'.$value.'</textarea>';
                if ($help) {
                    $lines[] = '  '.$help;
                }
            } elseif (in_array($type, ['checkbox', 'radio'], true) && ! empty($field['options'])) {
                $lines[] = '  <fieldset>';
                $lines[] = '    <legend>'.$label.'</legend>';
                $selectedValues = is_array($current) ? array_map(static fn ($v) => Compat::pyStr($v), $current) : ($current === null ? [] : [Compat::pyStr($current)]);
                foreach ($field['options'] as $i => $opt) {
                    $oid = $fid.'-'.$i;
                    $checked = in_array((string) $opt['value'], $selectedValues, true) ? ' checked' : '';
                    $inputName = $type === 'checkbox' ? $name.'[]' : $name;
                    $lines[] = '    <label for="'.$oid.'"><input id="'.$oid.'" type="'.$type.'" name="'.Escaper::html($inputName).'" value="'.Escaper::html((string) $opt['value']).'"'.$checked.'> '.Escaper::html((string) $opt['label']).'</label>';
                }
                $lines[] = '  </fieldset>';
                if ($help) {
                    $lines[] = '  '.$help;
                }
            } elseif ($type === 'checkbox') {
                $checked = ! empty($current) && $current !== 'false' && $current !== '0' ? ' checked' : '';
                $lines[] = '  <label for="'.$fid.'"><input id="'.$fid.'" name="'.$name.'" type="checkbox" value="1"'.$checked.$req.$attrs.'> '.$label.'</label>';
                if ($help) {
                    $lines[] = '  '.$help;
                }
            } elseif ($type === 'hidden') {
                $value = $current === null ? '' : Escaper::html(Compat::pyStr($current));
                $lines[] = '  <input id="'.$fid.'" name="'.$name.'" type="hidden" value="'.$value.'">';
            } else {
                $lines[] = '  <label for="'.$fid.'">'.$label.'</label>';
                $refill = '';
                if ($current !== null && ! in_array($type, ['password', 'file'], true)) {
                    $refill = ' value="'.Escaper::html(Compat::pyStr($current)).'"';
                }
                $lines[] = '  <input id="'.$fid.'" name="'.$name.'" type="'.Escaper::html($type).'"'.$refill.$req.$attrs.'>';
                if ($help) {
                    $lines[] = '  '.$help;
                }
            }
        }
        $lines[] = '  <button type="submit">'.Escaper::html((string) $resolved['submit']).'</button>';
        $lines[] = '</form>';

        return implode("\n", $lines);
    }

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
