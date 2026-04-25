<?php

namespace SMMahfujurRahman\Localization\Commands;

use Illuminate\Console\Command;

class SortTranslationCommand extends Command
{
    protected $signature = 'localization:sort {file : JSON filename inside the lang directory, e.g. en.json or ar.json}';

    protected $description = 'Sort a translation JSON file alphabetically by key';

    public function handle(): int
    {
        $fileName = $this->argument('file');
        $langDir  = $this->resolveLangPath();
        $filePath = $langDir . DIRECTORY_SEPARATOR . $fileName;

        if (!file_exists($filePath)) {
            $this->error("File not found: {$filePath}");
            return self::FAILURE;
        }

        $json = file_get_contents($filePath);
        $data = json_decode($json, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->error('Invalid JSON in ' . $fileName . ': ' . json_last_error_msg());
            return self::FAILURE;
        }

        $before = count($data);
        ksort($data);

        file_put_contents(
            $filePath,
            json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n"
        );

        $this->info("Sorted {$fileName} — {$before} key(s) now in alphabetical order.");

        return self::SUCCESS;
    }

    private function resolveLangPath(): string
    {
        $configured = config('localization.lang_path');
        if ($configured) {
            return $configured;
        }
        // Auto-detect: Laravel 9+ uses /lang, older versions use /resources/lang
        return is_dir(base_path('lang')) ? base_path('lang') : resource_path('lang');
    }
}
