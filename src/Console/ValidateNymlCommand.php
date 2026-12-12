<?php

namespace Rupirate\Embassy\Console;

use Illuminate\Console\Command;
use Rupirate\Embassy\Core\Parser;
use Rupirate\Embassy\EmbassyManager;

class ValidateNymlCommand extends Command
{
    protected $signature = 'embassy:validate {key? : NYML page key, e.g. customers.show} {--manifest : Print page manifest JSON for the key}';

    protected $description = 'Validate NYML definition files.';

    public function handle(EmbassyManager $embassy): int
    {
        $path = rtrim((string) config('embassy.path'), '/');
        if (! is_dir($path)) {
            $this->error("Embassy path not found: {$path}");

            return self::FAILURE;
        }

        $key = $this->argument('key');
        if (is_string($key) && $key !== '') {
            $embassy->loadPageNode($key);
            $this->info("OK: {$key}");
            if ($this->option('manifest')) {
                $this->line(json_encode($embassy->manifest($key), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            }

            return self::SUCCESS;
        }

        $files = glob($path.'/*.nyml') ?: [];
        $count = 0;
        foreach ($files as $file) {
            $source = file_get_contents($file) ?: '';
            Parser::parse($source, basename($file));
            $this->line('OK: '.basename($file));
            $count++;
        }

        $this->info("Validated {$count} NYML file(s).");

        return self::SUCCESS;
    }
}
