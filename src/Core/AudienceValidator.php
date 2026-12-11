<?php

declare(strict_types=1);

namespace Rupirate\Negotiate\Core;

/**
 * Audience-block rules (v0.3). Content is shared by default;
 * human_only:/agent_only: narrow it without changing key paths.
 *
 * - Allowed at any block level except inside a form: definition (incl.
 *   fields:) or inside an each: list block; never nested in each other.
 * - At one logical level, a key may be shared, human-only, agent-only,
 *   or the one legal pair human+agent. Shared+human, shared+agent, and
 *   duplicate-within-one-audience are errors (filename + line).
 * - A form inside human_only: with agent: true is a strict error:
 *   audience wins over the opt-in, so the combination can only be a
 *   developer mistake. (Without agent: true it is a normal human form.)
 */
final class AudienceValidator
{
    private function __construct()
    {
    }

    public static function validate(Node $node, ?string $filename = null): void
    {
        self::validateNode($node, $filename, null, false, false);
    }

    private static function validateNode(
        Node $node,
        ?string $filename,
        ?string $audience,
        bool $inForm,
        bool $inList,
    ): void {
        if ($node->isLeaf()) {
            return;
        }

        /** @var list<array{0: string, 1: Node, 2: ?string}> $entries */
        $entries = [];
        foreach ($node->children as $key => $child) {
            if (isset(Nyml::AUDIENCE_BLOCKS[$key])) {
                if ($audience !== null) {
                    throw new NymlError(
                        "audience block '{$key}:' cannot be nested inside another audience block",
                        $child->line,
                        $filename,
                    );
                }
                if ($inForm) {
                    throw new NymlError(
                        "audience block '{$key}:' is not allowed inside a form: definition",
                        $child->line,
                        $filename,
                    );
                }
                if ($inList) {
                    throw new NymlError(
                        "audience block '{$key}:' is not allowed inside an each: list block",
                        $child->line,
                        $filename,
                    );
                }
                if ($child->isLeaf()) {
                    throw new NymlError(
                        "audience block '{$key}:' must be a block, not a value",
                        $child->line,
                        $filename,
                    );
                }
                foreach ($child->children as $subKey => $subChild) {
                    $entries[] = [$subKey, $subChild, Nyml::AUDIENCE_BLOCKS[$key]];
                }
            } else {
                $entries[] = [$key, $child, $audience];
            }
        }

        /** @var array<string, ?string> $seen */
        $seen = [];
        foreach ($entries as [$key, $child, $entryAudience]) {
            if (array_key_exists($key, $seen)) {
                $prevAudience = $seen[$key];
                $pair = [$prevAudience, $entryAudience];
                sort($pair);
                if ($pair === ['agent', 'human']) {
                    continue; // the one legal pair: same key, one per audience
                }
                throw new NymlError(
                    "duplicate key '{$key}': a key may be shared, human-only, "
                    . 'agent-only, or once for each audience, but not shared '
                    . 'plus audience-specific or twice for one audience',
                    $child->line,
                    $filename,
                );
            }
            $seen[$key] = $entryAudience;
        }

        foreach ($entries as [$key, $child, $entryAudience]) {
            if (isset(Nyml::AUDIENCE_BLOCKS[$key]) && $entryAudience !== null) {
                throw new NymlError(
                    "audience block '{$key}:' cannot be nested inside another audience block",
                    $child->line,
                    $filename,
                );
            }
            if ($child->isLeaf()) {
                continue;
            }
            if ($key === 'form' && $entryAudience === 'human') {
                $agentNode = $child->get('agent');
                if ($agentNode !== null && $agentNode->isLeaf()
                    && strtolower((string) $agentNode->value) === 'true') {
                    throw new NymlError(
                        'form inside human_only: cannot set agent: true; '
                        . 'audience wins over the agent opt-in, so this form '
                        . 'could never reach agents',
                        $agentNode->line,
                        $filename,
                    );
                }
            }
            self::validateNode(
                $child,
                $filename,
                $entryAudience,
                $inForm || $key === 'form',
                $inList || $child->has('each'),
            );
        }
    }
}
