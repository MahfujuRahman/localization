<?php

namespace SMMahfujurRahman\Localization\Commands;

use Illuminate\Console\Command;
use Stichoza\GoogleTranslate\GoogleTranslate;

class ExtractTranslationCommand extends Command
{
    protected $signature = 'localization:extract {lang? : Target language code, e.g. fr, ar, bn, de}';

    protected $description = 'Extract __() and @lang() keys from Blade files and optionally auto-translate via Google Translate';

    private array $translations   = [];
    private int   $processedFiles = 0;

    public function handle(): int
    {
        $lang     = $this->argument('lang') ? strtolower($this->argument('lang')) : null;
        $bladeDir = $this->resolveViewsPath();
        $langDir  = $this->resolveLangPath();

        $this->info('');
        $this->info(str_repeat('=', 50));
        $this->info('  LOCALIZATION — EXTRACT');
        $this->info('  Target : ' . ($lang ? strtoupper($lang) : 'TEMPLATE (empty values)'));
        $this->info('  Scan   : ' . $bladeDir);
        $this->info('  Output : ' . $langDir);
        $this->info(str_repeat('=', 50));
        $this->info('');

        if (!is_dir($bladeDir)) {
            $this->error("Views directory not found: {$bladeDir}");
            $this->info("Tip: publish the config and set 'views_path' in config/localization.php");
            return self::FAILURE;
        }

        if (!is_dir($langDir)) {
            mkdir($langDir, 0755, true);
            $this->line("Created lang directory: {$langDir}");
        }

        $this->info('Scanning Blade files...');

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($bladeDir),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );

        foreach ($files as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $this->extractFromFile($file->getPathname());
            }
        }

        $this->info("Scanned {$this->processedFiles} file(s), found " . count($this->translations) . ' unique key(s).');

        ksort($this->translations);

        $templateFilename = config('localization.template_filename', 'template_empty.json');
        $filename         = $lang ? "{$lang}.json" : $templateFilename;
        $output           = $langDir . DIRECTORY_SEPARATOR . $filename;

        $finalData = [];

        if ($lang) {
            $this->info("Translating to [" . strtoupper($lang) . "]...");

            // Load existing file — preserve manual edits and previous runs
            $existing = file_exists($output)
                ? (json_decode(file_get_contents($output), true) ?? [])
                : [];

            $sourceLang = config('localization.source_language', 'en');
            $delay      = (int) config('localization.translate_delay', 100000);

            $tr = new GoogleTranslate($lang);
            if ($sourceLang) {
                $tr->setSource($sourceLang);
            }

            $newCount  = 0;
            $keepCount = 0;

            foreach ($this->translations as $key => $val) {
                if (isset($existing[$key]) && $existing[$key] !== '') {
                    $finalData[$key] = $existing[$key];
                    $keepCount++;
                } else {
                    try {
                        usleep($delay);
                        $translated      = $tr->translate($key);
                        $finalData[$key] = $translated;
                        $this->line("  <comment>[{$lang}]</comment> {$key}  <info>→</info>  {$translated}");
                        $newCount++;
                    } catch (\Exception $e) {
                        $finalData[$key] = '';
                        $this->warn("  Failed: \"{$key}\" — " . $e->getMessage());
                    }
                }
            }

            $this->info('');
            $this->info("Kept {$keepCount} existing translation(s), translated {$newCount} new key(s).");
        } else {
            $this->info('Creating empty template...');
            foreach ($this->translations as $key => $val) {
                $finalData[$key] = '';
            }
        }

        file_put_contents(
            $output,
            json_encode($finalData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n"
        );

        $this->info('');
        $this->info("Saved → {$output}");
        $this->info(str_repeat('=', 50));
        $this->info('Completed: ' . count($finalData) . ' key(s) processed.');
        $this->info(str_repeat('=', 50));
        $this->info('');

        return self::SUCCESS;
    }

    private function resolveViewsPath(): string
    {
        $configured = config('localization.views_path');
        return $configured ?: resource_path('views');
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

    private function extractFromFile(string $filePath): void
    {
        $content = file_get_contents($filePath);
        $this->processedFiles++;

        $patterns = [
            "/__\('((?:[^'\\\\]|\\\\.)*)'\)/",
            '/__\("((?:[^"\\\\]|\\\\.)*)"\)/',
            "/__\('((?:[^'\\\\]|\\\\.)*)',\s*\[/",
            '/__\("((?:[^"\\\\]|\\\\.)*)",\s*\[/',
            "/@lang\('((?:[^'\\\\]|\\\\.)*)'\)/",
            '/@lang\("((?:[^"\\\\]|\\\\.)*)"\)/',
        ];

        foreach ($patterns as $pattern) {
            preg_match_all($pattern, $content, $matches);
            foreach ($matches[1] as $text) {
                $text = str_replace(["\\'", '\\"'], ["'", '"'], $text);
                $text = trim($text);
                if (!empty($text) && !isset($this->translations[$text])) {
                    $this->translations[$text] = $text;
                }
            }
        }
    }
}
