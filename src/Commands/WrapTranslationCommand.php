<?php

namespace SMMahfujurRahman\Localization\Commands;

use Illuminate\Console\Command;

class WrapTranslationCommand extends Command
{
    protected $signature = 'localization:wrap {--dry-run : Preview changes without modifying any files}';

    protected $description = 'Wrap static text in Blade files with the __() translation helper';

    private int    $processedFiles = 0;
    private bool   $dryRun        = false;
    private string $backupDir     = '';

    public function handle(): int
    {
        $this->dryRun    = (bool) $this->option('dry-run');
        $bladeDir        = $this->resolveViewsPath();
        $this->backupDir = $this->resolveBackupPath();

        $this->info('');
        $this->info(str_repeat('=', 50));
        $this->info('  LOCALIZATION — WRAP');
        $this->info(str_repeat('=', 50));
        $this->info('');

        if ($this->dryRun) {
            $this->warn('DRY RUN MODE — No files will be modified');
        }

        $this->info('  Scan   : ' . $bladeDir);
        if (!$this->dryRun) {
            $this->info('  Backup : ' . $this->backupDir);
        }
        $this->info('');

        if (!is_dir($bladeDir)) {
            $this->error("Directory {$bladeDir} not found.");
            return self::FAILURE;
        }

        if (!$this->dryRun) {
            $this->createBackup($bladeDir);
        }

        $this->info('Processing blade files...');

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($bladeDir),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );

        foreach ($files as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $this->processFile($file->getPathname());
            }
        }

        $this->info("Processed {$this->processedFiles} blade files.");
        $this->info(str_repeat('=', 40));

        if (!$this->dryRun) {
            $this->info("Backup location: {$this->backupDir}");
            $this->info("Run 'php artisan localization:extract' to generate JSON translation files.");
        }

        $this->info('');

        return self::SUCCESS;
    }

    private function resolveViewsPath(): string
    {
        $configured = config('localization.views_path');
        return $configured ?: resource_path('views');
    }

    private function resolveBackupPath(): string
    {
        $configured = config('localization.backup_path');
        if ($configured) {
            return rtrim($configured, '\/') . '_' . date('Ymd_His');
        }
        return base_path('blade_backups_' . date('Ymd_His'));
    }

    private function createBackup(string $source): void
    {
        $this->info('Creating backups...');
        mkdir($this->backupDir, 0755, true);
        $this->recursiveCopy($source, $this->backupDir);
        $this->info("Backups saved to: {$this->backupDir}");
        $this->info('');
    }

    private function recursiveCopy(string $src, string $dst): void
    {
        $dir = opendir($src);
        @mkdir($dst);

        while (false !== ($file = readdir($dir))) {
            if ($file !== '.' && $file !== '..') {
                if (is_dir($src . '/' . $file)) {
                    $this->recursiveCopy($src . '/' . $file, $dst . '/' . $file);
                } else {
                    copy($src . '/' . $file, $dst . '/' . $file);
                }
            }
        }

        closedir($dir);
    }

    private function processFile(string $filePath): void
    {
        $content         = file_get_contents($filePath);
        $originalContent = $content;

        $protectedPatterns = [];
        $protectionMarker  = '___PROTECTED_';
        $protectionIndex   = 0;

        // Protect object property/method access inside Blade expressions {{ $obj->prop }}
        // BUT NOT if it has ?? 'fallback' — we want to wrap those
        $content = preg_replace_callback(
            '/\{\{([^}]*)->([^}]+)\}\}/',
            function ($matches) use (&$protectedPatterns, &$protectionIndex, $protectionMarker) {
                $fullMatch = $matches[0];
                if (preg_match('/\?\?\s*[\'"]/', $fullMatch)) {
                    return $fullMatch;
                }
                $marker = $protectionMarker . $protectionIndex . '___';
                $protectedPatterns[$marker] = $fullMatch;
                $protectionIndex++;
                return $marker;
            },
            $content
        );

        // Protect {!! ... !!} expressions (unescaped output)
        // BUT NOT those with ?? 'fallback text'
        $content = preg_replace_callback(
            '/\{!!([^!]+)!!\}/',
            function ($matches) use (&$protectedPatterns, &$protectionIndex, $protectionMarker) {
                $fullMatch = $matches[0];
                if (preg_match('/\?\?\s*[\'"]/', $fullMatch)) {
                    return $fullMatch;
                }
                $marker = $protectionMarker . $protectionIndex . '___';
                $protectedPatterns[$marker] = $fullMatch;
                $protectionIndex++;
                return $marker;
            },
            $content
        );

        // Protect @if, @elseif, @unless, @while, @for, @foreach, @switch, @case conditions
        $content = preg_replace_callback(
            '/@(if|elseif|unless|while|for|foreach|switch|case)\s*\((?:[^()]+|\([^)]*\))*\)/',
            function ($matches) use (&$protectedPatterns, &$protectionIndex, $protectionMarker) {
                $fullMatch = $matches[0];
                $marker = $protectionMarker . $protectionIndex . '___';
                $protectedPatterns[$marker] = $fullMatch;
                $protectionIndex++;
                return $marker;
            },
            $content
        );

        // Protect isset() and empty() calls with object access
        $content = preg_replace_callback(
            '/(isset|empty|!empty)\s*\([^)]+->([^)]+)\)/',
            function ($matches) use (&$protectedPatterns, &$protectionIndex, $protectionMarker) {
                $fullMatch = $matches[0];
                $marker = $protectionMarker . $protectionIndex . '___';
                $protectedPatterns[$marker] = $fullMatch;
                $protectionIndex++;
                return $marker;
            },
            $content
        );

        // Protect function()->method() calls like app()->environment()
        $content = preg_replace_callback(
            '/\b([a-z_]+)\(\)->([a-z_]+)\([^)]*\)/i',
            function ($matches) use (&$protectedPatterns, &$protectionIndex, $protectionMarker) {
                $fullMatch = $matches[0];
                $marker = $protectionMarker . $protectionIndex . '___';
                $protectedPatterns[$marker] = $fullMatch;
                $protectionIndex++;
                return $marker;
            },
            $content
        );

        // Pattern 1: {{ $var }} Text — dynamic variable before static text
        // <span>{{ $typePlural }} Management</span> -> <span>{{ __(':type Management', ['type' => $typePlural]) }}</span>
        $content = preg_replace_callback(
            '/<(span|p|h[1-6])[^>]*>(\s*)\{\{\s*(\$\w+)\s*\}\}\s+([A-Z][A-Za-z\s]{2,50})(\s*)<\/\1>/s',
            function ($matches) {
                $tag          = $matches[1];
                $leadingSpace = $matches[2];
                $variable     = $matches[3];
                $text         = trim($matches[4]);
                $trailingSpace = $matches[5];

                if (strpos($text, '__') !== false) {
                    return $matches[0];
                }

                $translationKey = ":type {$text}";
                $openTag        = substr($matches[0], 0, strpos($matches[0], '>') + 1);

                return "{$openTag}{$leadingSpace}{{ __('{$translationKey}', ['type' => {$variable}]) }}{$trailingSpace}</{$tag}>";
            },
            $content
        );

        // Pattern 2: Static text followed by {{ $var }}
        // <p>Manage all {{ strtolower($var) }}</p> -> <p>{{ __('Manage all :type', ['type' => strtolower($var)]) }}</p>
        $content = preg_replace_callback(
            '/<(span|p|h[1-6]|strong|td)[^>]*>(\s*)([A-Za-z][A-Za-z0-9\s\-:,\.]+?)\s+\{\{\s*([^}]+)\}\}(\s*)<\/\1>/s',
            function ($matches) {
                $tag          = $matches[1];
                $leadingSpace = $matches[2];
                $text         = trim($matches[3]);
                $variable     = trim($matches[4]);
                $trailingSpace = $matches[5];

                if (strpos($text, '__') !== false || strpos($text, '@') !== false) {
                    return $matches[0];
                }

                if (strlen($text) < 2) {
                    return $matches[0];
                }

                $text           = str_replace("'", "\\'", $text);
                $translationKey = "{$text} :type";
                $openTag        = substr($matches[0], 0, strpos($matches[0], '>') + 1);

                return "{$openTag}{$leadingSpace}{{ __('{$translationKey}', ['type' => {$variable}]) }}{$trailingSpace}</{$tag}>";
            },
            $content
        );

        // Pattern 2b: Text fragment before Blade expression (newline/space separated)
        $content = preg_replace_callback(
            '/>(\s*)([A-Za-z][A-Za-z0-9\s\-:,\.]{1,100}?)(\s+)\{\{/s',
            function ($matches) {
                $leadingSpace      = $matches[1];
                $text              = trim($matches[2]);
                $spaceBeforeBlade  = $matches[3];

                if (strpos($text, '__') !== false || strpos($text, '@') !== false || strpos($text, '$') !== false) {
                    return $matches[0];
                }

                if (preg_match('/^(class|id|name|href|src|type|value|style)/', $text)) {
                    return $matches[0];
                }

                if (strlen($text) < 2) {
                    return $matches[0];
                }

                $text = str_replace("'", "\\'", $text);

                return ">{$leadingSpace}{{ __('{$text}') }}{$spaceBeforeBlade}{{";
            },
            $content
        );

        // Pattern 3: Simple static text between tags
        // <p>Dashboard</p> -> <p>{{ __('Dashboard') }}</p>
        $content = preg_replace_callback(
            '/(?<!->)>(\s*)([\x{1F300}-\x{1F9FF}\x{2600}-\x{26FF}\x{2700}-\x{27BF}⚠️✓✗A-Za-z0-9][A-Za-z0-9\s\-\'\.,!?:;\&\(\)\©\®\™\n\r\x{1F300}-\x{1F9FF}\x{2600}-\x{26FF}\x{2700}-\x{27BF}⚠️✓✗→←↑↓★☆♥♦♣♠]{1,200}?)(\s*)</su',
            function ($matches) use ($content) {
                $leadingSpace  = $matches[1];
                $text          = $matches[2];
                $trailingSpace = $matches[3];

                if (strpos($text, '{{') !== false || strpos($text, '__') !== false || strpos($text, '@') !== false || strpos($text, '$') !== false) {
                    return $matches[0];
                }

                if (preg_match('/&[a-z]+;/i', $text)) {
                    return $matches[0];
                }

                if (preg_match('/^[\d\s\-\.]+$/', $text)) {
                    return $matches[0];
                }

                if (preg_match('/\w+\(\)/', $text)) {
                    return $matches[0];
                }

                if (strpos($text, '??') !== false || strpos($text, '->') !== false) {
                    return $matches[0];
                }

                $matchPos = strpos($content, $matches[0]);
                if ($matchPos !== false && $matchPos > 5) {
                    $before = substr($content, max(0, $matchPos - 5), 5);
                    if (strpos($before, '->') !== false) {
                        return $matches[0];
                    }
                }

                $text = preg_replace('/\s+/', ' ', $text);
                $text = trim($text);

                if (empty($text) || strlen($text) < 2) {
                    return $matches[0];
                }

                if (preg_match('/^(class|id|name|href|src|type|value|style)=/', $text)) {
                    return $matches[0];
                }

                $text = str_replace("'", "\\'", $text);

                return ">{$leadingSpace}{{ __('{$text}') }}{$trailingSpace}<";
            },
            $content
        );

        // Pattern 4: Button text with dynamic content
        // <span>Create New {{ $var }}</span> inside a button
        $content = preg_replace_callback(
            '/<button[^>]*>(\s*)<span[^>]*>([A-Z][A-Za-z\s]{5,50})\s+\{\{\s*(\$\w+)\s*\}\}<\/span>(\s*)<\/button>/s',
            function ($matches) {
                $leadingSpace1 = $matches[1];
                $text          = trim($matches[2]);
                $variable      = $matches[3];
                $trailingSpace1 = $matches[4];

                $translationKey = "{$text} :type";
                $buttonTag      = substr($matches[0], 0, strpos($matches[0], '<span'));
                $spanTag        = substr($matches[0], strpos($matches[0], '<span'), strpos($matches[0], '>') - strpos($matches[0], '<span') + 1);

                return "{$buttonTag}{$leadingSpace1}{$spanTag}{{ __('{$translationKey}', ['type' => {$variable}]) }}</span>{$trailingSpace1}</button>";
            },
            $content
        );

        // Pattern 5: Placeholder with dynamic content
        // placeholder="Enter {{ $var }} name" -> placeholder="{{ __('Enter :type name', ['type' => $var]) }}"
        $content = preg_replace_callback(
            '/placeholder="([A-Z][A-Za-z\s]+)\s+\{\{\s*(\$\w+)\s*\}\}\s+([a-z]+)"/',
            function ($matches) {
                $prefix         = trim($matches[1]);
                $variable       = $matches[2];
                $suffix         = trim($matches[3]);
                $translationKey = "{$prefix} :type {$suffix}";

                return "placeholder=\"{{ __('{$translationKey}', ['type' => {$variable}]) }}\"";
            },
            $content
        );

        // Pattern 6: Simple placeholder
        // placeholder="Enter name" -> placeholder="{{ __('Enter name') }}"
        $content = preg_replace_callback(
            '/placeholder="([^"@{]+)"(?!\s*\}\})/',
            function ($matches) {
                $text = $matches[1];
                if (strpos($text, '__') !== false || strpos($text, '$') !== false || strpos($text, '{{') !== false) {
                    return $matches[0];
                }
                $text = str_replace("'", "\\'", $text);
                return 'placeholder="{{ __(\''. $text . '\') }}"';
            },
            $content
        );

        // Pattern 7: Title attributes
        $content = preg_replace_callback(
            '/title="([^"@{]+)"(?!\s*\}\})/',
            function ($matches) {
                $text = $matches[1];
                if (strpos($text, '__') !== false || strpos($text, '$') !== false || strpos($text, '{{') !== false) {
                    return $matches[0];
                }
                $text = str_replace("'", "\\'", $text);
                return 'title="{{ __(\''. $text . '\') }}"';
            },
            $content
        );

        // Pattern 8: Alt attributes
        $content = preg_replace_callback(
            '/alt="([^"@{]+)"(?!\s*\}\})/',
            function ($matches) {
                $text = $matches[1];
                if (strlen($text) < 3 || strpos($text, '__') !== false || strpos($text, '$') !== false || strpos($text, '{{') !== false) {
                    return $matches[0];
                }
                $text = str_replace("'", "\\'", $text);
                return 'alt="{{ __(\''. $text . '\') }}"';
            },
            $content
        );

        // Pattern 9: Button text (multi-line, uppercase and lowercase)
        $content = preg_replace_callback(
            '/<button[^>]*>(\s*)([A-Za-z][A-Za-z0-9\s\-\'\.,!?\&\n\r]{1,100}?)(\s*)<\/button>/s',
            function ($matches) {
                $leadingSpace  = $matches[1];
                $text          = $matches[2];
                $trailingSpace = $matches[3];

                if (strpos($text, '{{') !== false || strpos($text, '__') !== false || strpos($text, '$') !== false || strpos($text, '@') !== false) {
                    return $matches[0];
                }

                $text = preg_replace('/\s+/', ' ', $text);
                $text = trim($text);

                if (empty($text) || strlen($text) < 2) {
                    return $matches[0];
                }

                $text      = str_replace("'", "\\'", $text);
                $buttonTag = substr($matches[0], 0, strpos($matches[0], '>') + 1);

                return "{$buttonTag}{$leadingSpace}{{ __('{$text}') }}{$trailingSpace}</button>";
            },
            $content
        );

        // Pattern 10: Blade component label attributes
        // <x-input label="First Name" /> -> <x-input label="{{ __('First Name') }}" />
        $content = preg_replace_callback(
            '/\slabel="([A-Z][A-Za-z\s]{2,50})"/',
            function ($matches) {
                $text = $matches[1];
                if (strpos($text, '__') !== false || strpos($text, '{{') !== false) {
                    return $matches[0];
                }
                $text = str_replace("'", "\\'", $text);
                return ' label="{{ __(\''. $text . '\') }}"';
            },
            $content
        );

        // Pattern 11: Plain string in {{ 'text' }} — wrap with __()
        // {{ 'not running' }} -> {{ __('not running') }}
        $content = preg_replace_callback(
            '/\{\{\s*\'([A-Za-z][A-Za-z0-9\s\-\',\.!?]{2,100})\'\s*\}\}/',
            function ($matches) {
                $text = $matches[1];
                if (preg_match('/[\(\)\[\]\$]/', $text)) {
                    return $matches[0];
                }
                $text = str_replace("'", "\\'", $text);
                return "{{ __('{$text}') }}";
            },
            $content
        );

        // Pattern 12: Fallback text in ?? operator within {!! !!} (with or without HTML)
        // {!! $var ?? 'Default Text' !!} -> {!! $var ?? __('Default Text') !!}
        $content = preg_replace_callback(
            '/\{!!\s*\$(?:(?!\?\?).)+\?\?\s*\'([^\']+)\'\s*!!\}/',
            function ($matches) {
                $fullExpression = $matches[0];
                $fallbackText   = $matches[1];

                if (strpos($fullExpression, '__') !== false) {
                    return $fullExpression;
                }

                $escapedText = str_replace("'", "\\'", $fallbackText);
                return str_replace("'{$fallbackText}'", "__('{$escapedText}')", $fullExpression);
            },
            $content
        );

        // Pattern 13: Fallback text in ?? operator within {{ }}
        // {{ $var ?? 'Default Text' }} -> {{ $var ?? __('Default Text') }}
        $content = preg_replace_callback(
            '/\{\{\s*\$(?:(?!\?\?).)+\?\?\s*\'([^\']+)\'\s*\}\}/',
            function ($matches) {
                $fullExpression = $matches[0];
                $fallbackText   = $matches[1];

                if (strpos($fullExpression, '__') !== false) {
                    return $fullExpression;
                }

                $escapedText = str_replace("'", "\\'", $fallbackText);
                return str_replace("'{$fallbackText}'", "__('{$escapedText}')", $fullExpression);
            },
            $content
        );

        // Pattern 14: Long text spans (50–500 chars, multi-line)
        $content = preg_replace_callback(
            '/>(\s*)([A-Za-z][A-Za-z0-9\s\-\'\.,!?:;\&\(\)\©\®\™\—\–\n\r]{50,500}?)(\s*)</',
            function ($matches) {
                $leadingSpace  = $matches[1];
                $text          = $matches[2];
                $trailingSpace = $matches[3];

                if (strpos($text, '{{') !== false || strpos($text, '__') !== false || strpos($text, '@') !== false || strpos($text, '$') !== false) {
                    return $matches[0];
                }

                if (preg_match('/<[a-z]+/i', $text)) {
                    return $matches[0];
                }

                $text = preg_replace('/\s+/', ' ', $text);
                $text = trim($text);

                if (strlen($text) < 10) {
                    return $matches[0];
                }

                $text = str_replace("'", "\\'", $text);
                return ">{$leadingSpace}{{ __('{$text}') }}{$trailingSpace}<";
            },
            $content
        );

        // Pattern 15: Parenthetical text in tags
        // <span>( Latest 5 Ride )</span> -> <span>{{ __('( Latest 5 Ride )') }}</span>
        $content = preg_replace_callback(
            '/<(span|div|p)[^>]*>(\s*)\(([A-Za-z0-9\s]{3,50})\)(\s*)<\/\1>/',
            function ($matches) {
                $tag           = $matches[1];
                $leadingSpace  = $matches[2];
                $text          = trim($matches[3]);
                $trailingSpace = $matches[4];

                if (strpos($text, '__') !== false || strpos($text, '{{') !== false) {
                    return $matches[0];
                }

                $translatedText = str_replace("'", "\\'", "( {$text} )");
                $openTag        = substr($matches[0], 0, strpos($matches[0], '>') + 1);

                return "{$openTag}{$leadingSpace}{{ __('{$translatedText}') }}{$trailingSpace}</{$tag}>";
            },
            $content
        );

        // Pattern 16: Standalone text lines (20–300 chars, ending with a period)
        $content = preg_replace_callback(
            '/(\n\s+)([A-Z][A-Za-z0-9\s\-\'\.,!?:;\—\–]{20,300}\.)(?=\s*\n)/',
            function ($matches) {
                $indentation = $matches[1];
                $text        = trim($matches[2]);

                if (strpos($text, '{{') !== false || strpos($text, '__') !== false || strpos($text, '@') !== false) {
                    return $matches[0];
                }

                if (preg_match('/<[a-z]+|[\$\(\)]/', $text)) {
                    return $matches[0];
                }

                $text = str_replace("'", "\\'", $text);
                return "{$indentation}{{ __('{$text}') }}";
            },
            $content
        );

        // Pattern 17: Text fragments between Blade expressions and HTML elements
        $content = preg_replace_callback(
            '/(\}\}\.?\s*\n\s+)([A-Z][A-Za-z0-9\s\-\'\.,!?:;\—\–]{10,200}?)(\s+<)/',
            function ($matches) {
                $before = $matches[1];
                $text   = trim($matches[2]);
                $after  = $matches[3];

                if (strpos($text, '__') !== false || strpos($text, '{{') !== false) {
                    return $matches[0];
                }

                if (preg_match('/[\$\@\(\)]/', $text)) {
                    return $matches[0];
                }

                $text = str_replace("'", "\\'", $text);
                return "{$before}{{ __('{$text}') }}{$after}";
            },
            $content
        );

        // Pattern 18: Fallback with HTML content in {!! !!}
        // {!! $var ?? 'Text <br /> More' !!} -> {!! $var ?? __('Text <br /> More') !!}
        $content = preg_replace_callback(
            '/\{!!\s*\$[\w>-]+\s*\?\?\s*\'([^\']+<[^>]+>[^\']*)\'\s*!!\}/',
            function ($matches) {
                $fullExpression = $matches[0];
                $fallbackText   = $matches[1];
                $escapedText    = str_replace("'", "\\'", $fallbackText);

                return str_replace("'{$fallbackText}'", "__('{$escapedText}')", $fullExpression);
            },
            $content
        );

        // Pattern 19: Text fragment immediately before a Blade expression
        // "Request #{{ $var }}" -> "{{ __('Request #') }}{{ $var }}"
        $content = preg_replace_callback(
            '/(\n\s+|>)([A-Za-z#][A-Za-z0-9\s\-#:]{0,50}?)\s*(\{\{[^}]+\}\})/',
            function ($matches) {
                $before          = $matches[1];
                $text            = trim($matches[2]);
                $bladeExpression = $matches[3];

                if (strpos($text, '__') !== false) {
                    return $matches[0];
                }

                if (strpos($bladeExpression, '__') !== false) {
                    return $matches[0];
                }

                if (preg_match('/[\(\)\[\]]/', $text)) {
                    return $matches[0];
                }

                if (empty($text)) {
                    return $matches[0];
                }

                if (strlen($text) == 1 && $text != '#') {
                    return $matches[0];
                }

                $text = str_replace("'", "\\'", $text);
                return "{$before}{{ __('{$text}') }} {$bladeExpression}";
            },
            $content
        );

        // Pattern 19b: Text fragment immediately AFTER a Blade expression
        // "{{ $var }} text here" -> "{{ $var }} {{ __('text here') }}"
        $content = preg_replace_callback(
            '/(\{\{[^}]+\}\})(\s*[\-#]?\s*[A-Za-z][A-Za-z0-9\s\-]{1,50}?)(<|\n)/',
            function ($matches) {
                $bladeExpression = $matches[1];
                $text            = $matches[2];
                $after           = $matches[3];

                if (strpos($text, '__') !== false || strpos($text, '{{') !== false) {
                    return $matches[0];
                }

                if (strpos($bladeExpression, '__') !== false) {
                    return $matches[0];
                }

                $trimmedText = trim($text);
                if (empty($trimmedText) || strlen($trimmedText) < 2) {
                    return $matches[0];
                }

                if (preg_match('/[\(\)\[\]\$\@]/', $text)) {
                    return $matches[0];
                }

                $text = str_replace("'", "\\'", $text);
                return "{$bladeExpression}{{ __('{$text}') }}{$after}";
            },
            $content
        );

        // Pattern 20: Catch remaining {!! !!} fallback texts
        $content = preg_replace_callback(
            '/\{!!\s*\$[\w>-]+\s*\?\?\s*\'([^\']+)\'\s*!!\}/',
            function ($matches) {
                $fullExpression = $matches[0];
                $fallbackText   = $matches[1];

                if (strpos($fullExpression, '__') !== false) {
                    return $fullExpression;
                }

                $escapedText = str_replace("'", "\\'", $fallbackText);
                return str_replace("'{$fallbackText}'", "__('{$escapedText}')", $fullExpression);
            },
            $content
        );

        // Pattern 21: Text with leading emoji/unicode inside inline tags
        // <strong>⚠️ Important:</strong> -> <strong>{{ __('⚠️ Important:') }}</strong>
        $content = preg_replace_callback(
            '/<(strong|b|span|em)[^>]*>(\s*)([\x{1F300}-\x{1F9FF}\x{2600}-\x{26FF}\x{2700}-\x{27BF}⚠️✓✗→←↑↓★☆♥♦♣♠][A-Za-z0-9\s\-:,\.!?]{1,50})(\s*)<\/\1>/u',
            function ($matches) {
                $tag           = $matches[1];
                $leadingSpace  = $matches[2];
                $text          = trim($matches[3]);
                $trailingSpace = $matches[4];

                if (strpos($text, '__') !== false || strpos($text, '{{') !== false) {
                    return $matches[0];
                }

                $text    = str_replace("'", "\\'", $text);
                $openTag = substr($matches[0], 0, strpos($matches[0], '>') + 1);

                return "{$openTag}{$leadingSpace}{{ __('{$text}') }}{$trailingSpace}</{$tag}>";
            },
            $content
        );

        // Restore all protected patterns
        foreach ($protectedPatterns as $marker => $original) {
            $content = str_replace($marker, $original, $content);
        }

        if ($content !== $originalContent && !$this->dryRun) {
            file_put_contents($filePath, $content);
            $this->line("  ✓ {$filePath}");
            $this->processedFiles++;
        } elseif ($content !== $originalContent) {
            $this->line("  [DRY RUN] Would modify: {$filePath}");
            $this->processedFiles++;
        }
    }
}
