<?php

declare(strict_types=1);

namespace Rupirate\Embassy\Console;

use Illuminate\Console\Command;
use Rupirate\Embassy\EmbassyManager;

class ValidateNymlCommand extends Command
{
    protected $signature = 'embassy:validate {key? : NYML page key, e.g. customers.show} {--manifest : Print page manifest JSON for the key}';

    protected $description = 'Validate NYML definition files (syntax, placeholders, conditions, forms, routes).';

    public function handle(EmbassyManager $embassy): int
    {
        $key = $this->argument('key');

        try {
            if (is_string($key) && $key !== '') {
                $embassy->validateDefinitions($key);
                $this->warnOnRawFormatters();
                $this->info("OK: {$key}");
                if ($this->option('manifest')) {
                    $this->line(json_encode(
                        $embassy->manifest($key),
                        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
                    ));
                }

                return self::SUCCESS;
            }

            $validated = $embassy->validateDefinitions();
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->warnOnRawFormatters();

        foreach ($validated as $entry) {
            $this->line('OK: '.$entry['key']);
        }
        $this->info('Validated '.count($validated).' NYML page(s).');

        return self::SUCCESS;
    }

    /**
     * Soft guard: |raw disables value escaping, so it is safe only for
     * trusted (developer-authored or sanitized) values. Warn (do not
     * fail) so authors notice before shipping.
     */
    private function warnOnRawFormatters(): void
    {
        $base = rtrim((string) config('embassy.path'), '/');
        if ($base === '' || ! is_dir($base)) {
            return;
        }
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.nyml')) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        foreach ($files as $path) {
            $source = @file_get_contents($path);
            if ($source !== false && preg_match('/(?<!\\\\)\|raw\b/', $source) === 1) {
                $this->warn(
                    "warning: {$path} uses |raw; it disables value escaping, "
                    .'so only use it with trusted data.'
                );
            }
        }
    }
}
