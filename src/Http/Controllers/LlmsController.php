<?php

declare(strict_types=1);

namespace Rupirate\Embassy\Http\Controllers;

use Illuminate\Http\Response;
use Illuminate\Routing\Controller;

class LlmsController extends Controller
{
    public function __invoke(): Response
    {
        $appName = str_replace(["\r", "\n"], ' ', (string) config('app.name', 'Laravel'));
        $lines = ['# '.$appName, ''];
        $lines[] = '> Agent-readable pages provided by Embassy.';
        $lines[] = '';

        $pages = config('embassy.llms.pages', []);
        foreach ($pages as $name => $url) {
            if (is_int($name)) {
                $name = $url;
            }
            // Config values are developer-supplied, but never let one
            // inject extra llms.txt lines/structure.
            $name = str_replace(["\r", "\n"], ' ', (string) $name);
            $url = str_replace(["\r", "\n", ' '], '', (string) $url);
            $lines[] = "- {$name}: {$url}";
        }

        if ($pages === []) {
            $lines[] = '- Configure `embassy.llms.pages` to list agent-readable endpoints.';
        }

        return new Response(implode("\n", $lines)."\n", 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'public, max-age=300',
        ]);
    }
}
