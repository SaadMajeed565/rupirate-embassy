<?php

declare(strict_types=1);

namespace Rupirate\Embassy;

use Illuminate\Http\Request;
use Rupirate\Embassy\Core\AcceptNegotiator;

/**
 * Decides the output format for a request.
 *
 * Formats: agent_markdown, agent_html, json, human.
 * Detection chooses format only — never authorization.
 */
class VisitorDetector
{
    /** @param string[] $aiUserAgents */
    public function __construct(private array $aiUserAgents = []) {}

    public function format(Request $request): string
    {
        if ($request->attributes->get('embassy_format') === 'agent_markdown') {
            return 'agent_markdown';
        }

        if (AcceptNegotiator::prefersMarkdown($request->headers->get('Accept'))) {
            return 'agent_markdown';
        }

        $accept = $request->headers->get('Accept');
        $prefersJson = AcceptNegotiator::prefersJson($accept);
        $isInertia = $request->headers->has('X-Inertia');
        $wantsJson = $prefersJson || ($request->expectsJson() && ! $isInertia);

        if ($wantsJson && ! $isInertia) {
            return 'json';
        }

        if ($this->isAiUserAgent($request->userAgent())) {
            return 'agent_html';
        }

        return 'human';
    }

    public function isAgent(Request $request): bool
    {
        return in_array($this->format($request), ['agent_markdown', 'agent_html'], true);
    }

    public function isAiUserAgent(?string $userAgent): bool
    {
        if (! $userAgent) {
            return false;
        }
        foreach ($this->aiUserAgents as $needle) {
            if ($needle !== '' && stripos($userAgent, $needle) !== false) {
                return true;
            }
        }

        return false;
    }
}
