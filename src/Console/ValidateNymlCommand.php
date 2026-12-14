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

        foreach ($validated as $entry) {
            $this->line('OK: '.$entry['key']);
        }
        $this->info('Validated '.count($validated).' NYML page(s).');

        return self::SUCCESS;
    }
}
