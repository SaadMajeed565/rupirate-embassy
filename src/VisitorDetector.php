<?php

namespace Rupirate\Negotiate;

use Illuminate\Http\Request;
use Rupirate\Negotiate\Core\AcceptNegotiator;

/**
 * Decides the output FORMAT for a request: 'human', 'agent_html' or
 * 'agent_markdown'.
 *
 * Visitor detection chooses the output format only. It must never change
 * what data a visitor is allowed to see or what actions they are allowed
 * to take. A request claiming to be a known AI bot gets the same
 * authorization as any other request from the same session.
 */
class VisitorDetector
{
    /** @param string[] $aiUserAgents */
    public function __construct(private array $aiUserAgents = [])
    {
    }

    public function format(Request $request): string
    {
        // Set by NegotiateFormatMiddleware when the URL ended in .md.
        if ($request->attributes->get('embassy_format') === 'agent_markdown'
            || $request->attributes->get('negotiate_format') === 'agent_markdown') {
            return 'agent_markdown';
        }

        if (AcceptNegotiator::acceptsMarkdown($request->headers->get('Accept'))) {
            return 'agent_markdown';
        }

        if ($this->isAiUserAgent($request->userAgent())) {
            return 'agent_html';
        }

        return 'human';
    }

    public function isAgent(Request $request): bool
    {
        return $this->format($request) !== 'human';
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
