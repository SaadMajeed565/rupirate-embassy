<?php

declare(strict_types=1);

namespace Rupirate\Negotiate\Core;

use RuntimeException;
use Throwable;

/**
 * Parse/render error. Message is prefixed exactly like the reference:
 * "customers.nyml:14: placeholder :status not provided", or "line 14: ..."
 * when no filename is known, or "customers.nyml: ..." with no line.
 *
 * The source position is exposed as $sourceLine / $sourceFilename, via
 * line() / filename(), and via magic $error->line / $error->filename
 * (Exception::$line is protected, so it cannot simply be redeclared).
 */
class NymlError extends RuntimeException
{
    public readonly ?int $sourceLine;
    public readonly ?string $sourceFilename;

    public function __construct(
        string $message,
        ?int $line = null,
        ?string $filename = null,
        ?Throwable $previous = null,
    ) {
        $this->sourceLine = $line;
        $this->sourceFilename = $filename;

        if ($filename !== null && $filename !== '' && $line !== null) {
            $prefix = "{$filename}:{$line}: ";
        } elseif ($line !== null) {
            $prefix = "line {$line}: ";
        } elseif ($filename !== null && $filename !== '') {
            $prefix = "{$filename}: ";
        } else {
            $prefix = '';
        }

        parent::__construct($prefix . $message, 0, $previous);
    }

    public function line(): ?int
    {
        return $this->sourceLine;
    }

    public function filename(): ?string
    {
        return $this->sourceFilename;
    }

    public function __get(string $name): mixed
    {
        return match ($name) {
            'line' => $this->sourceLine,
            'filename' => $this->sourceFilename,
            default => null,
        };
    }

    public function __isset(string $name): bool
    {
        return match ($name) {
            'line' => $this->sourceLine !== null,
            'filename' => $this->sourceFilename !== null,
            default => false,
        };
    }
}
