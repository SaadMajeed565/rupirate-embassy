<?php

declare(strict_types=1);

namespace Rupirate\Embassy\Core;

/**
 * NYML file parser (reference parse()).
 *
 * Indentation nests blocks, exactly 2 spaces per level. Tabs in
 * indentation, odd indentation, indentation jumps, and duplicate keys
 * are errors. First ':' separates key from value; everything after it
 * (and one whitespace character) is raw markdown text. Keys are
 * [a-z_][a-z0-9_]*. '//' lines are comments.
 *
 * `key: |` opens a multi-line block: following lines indented at least
 * key-indent + 2 belong to the block and are dedented by exactly that
 * amount, so extra relative indentation is preserved. Blank lines inside
 * the block are preserved (a trailing blank line is not part of it). The
 * block ends at the first non-blank line indented at or below the key.
 *
 * Audience blocks (human_only:/agent_only:) are validated here.
 */
final class Parser
{
    private function __construct()
    {
    }

    public static function parse(string $source, ?string $filename = null): Node
    {
        $source = str_starts_with($source, "\xEF\xBB\xBF") ? substr($source, 3) : $source;
        $root = Node::block();
        /** @var list<array{0: int, 1: Node}> $stack */
        $stack = [[-2, $root]];
        $lines = preg_split('/\r\n|\r|\n/', $source) ?: [];
        // Python splitlines() drops the final empty segment after a
        // trailing newline; preg_split keeps it. It would be skipped as
        // blank anyway, except inside a multi-line block lookahead, so
        // trim exactly one trailing empty line to match.
        if ($lines !== [] && end($lines) === '' && preg_match('/(\r\n|\r|\n)$/', $source)) {
            array_pop($lines);
        }

        $i = 0;
        $count = count($lines);
        while ($i < $count) {
            $raw = $lines[$i];
            $lineno = $i + 1;
            $i++;

            if (trim($raw) === '' || str_starts_with(ltrim($raw), '//')) {
                continue;
            }
            $leadingWhitespace = substr($raw, 0, strlen($raw) - strlen(ltrim($raw)));
            if (str_contains($leadingWhitespace, "\t")) {
                throw new NymlError(
                    'tabs are not allowed for indentation; use 2 spaces',
                    $lineno,
                    $filename,
                );
            }
            $indent = strlen($raw) - strlen(ltrim($raw, ' '));
            if ($indent % 2 !== 0) {
                throw new NymlError(
                    "indentation must be a multiple of 2 spaces (got {$indent})",
                    $lineno,
                    $filename,
                );
            }
            if (! preg_match('/^([a-z_][a-z0-9_]*):(?:\s(.*))?$/s', trim($raw), $m)) {
                throw new NymlError(
                    "expected 'key: value', got " . Compat::pyRepr(trim($raw)),
                    $lineno,
                    $filename,
                );
            }
            $key = $m[1];
            $value = $m[2] ?? null;

            while ($stack[count($stack) - 1][0] >= $indent) {
                array_pop($stack);
            }
            [$parentIndent, $parent] = $stack[count($stack) - 1];
            if ($indent !== $parentIndent + 2) {
                throw new NymlError(
                    "unexpected indentation jump to {$indent} spaces",
                    $lineno,
                    $filename,
                );
            }
            if ($parent->has($key)) {
                throw new NymlError("duplicate key '{$key}'", $lineno, $filename);
            }

            if ($value === null) {
                $node = Node::block($lineno);
                $parent->children[$key] = $node;
                $stack[] = [$indent, $node];
            } elseif (trim($value) === '|') {
                $blockIndent = $indent + 2;
                $block = [];
                while ($i < $count) {
                    $next = $lines[$i];
                    if (trim($next) === '') {
                        // Blank line belongs to the block only if a later
                        // non-blank line is still inside it.
                        $j = $i + 1;
                        while ($j < $count && trim($lines[$j]) === '') {
                            $j++;
                        }
                        if ($j < $count
                            && (strlen($lines[$j]) - strlen(ltrim($lines[$j], ' '))) >= $blockIndent
                            && ! str_starts_with(ltrim($lines[$j]), '//')) {
                            $block[] = '';
                            $i++;
                            continue;
                        }
                        break;
                    }
                    $nextIndent = strlen($next) - strlen(ltrim($next, ' '));
                    if ($nextIndent < $blockIndent) {
                        break;
                    }
                    $block[] = substr($next, $blockIndent);
                    $i++;
                }
                if ($block === []) {
                    throw new NymlError(
                        "multi-line block '{$key}: |' has no indented content",
                        $lineno,
                        $filename,
                    );
                }
                $parent->children[$key] = Node::leaf(implode("\n", $block), $lineno);
            } else {
                $parent->children[$key] = Node::leaf($value, $lineno);
            }
        }

        AudienceValidator::validate($root, $filename);

        return $root;
    }
}
