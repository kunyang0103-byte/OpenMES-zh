<?php

namespace Tests\Feature;

use Tests\TestCase;

class InlineAlertUsageTest extends TestCase
{
    private const SEVERITIES = ['success', 'info', 'warning', 'error'];

    private const TONES = ['ok', 'info', 'warning', 'danger'];

    public function test_inline_alerts_follow_the_imported_components_contract(): void
    {
        $bad = [];

        foreach ($this->jsxFiles() as $file) {
            $source = file_get_contents($file);
            $isLegacy = preg_match('/^import\s*\{[^}]*\bInlineAlert\b[^}]*\}\s*from\s*[\x27"]@openmes\/ui[\x27"]/m', $source);
            $isMes = preg_match('/^import\s+InlineAlert\s+from\s*[\x27"]([^\x27"]*InlineAlert\.jsx)[\x27"]/m', $source, $import)
                && realpath(dirname($file).'/'.$import[1]) === realpath(resource_path('js/mes/components/ui/InlineAlert.jsx'));
            if (! $isLegacy && ! $isMes) {
                continue;
            }
            $property = $isMes ? 'tone' : 'severity';
            $values = $isMes ? self::TONES : self::SEVERITIES;

            // Braced expressions can contain comparisons or nested JSX tags.
            $tags = <<<'REGEX'
                ~<InlineAlert\b((?:[^>{'"`]+|"[^"]*"|'[^']*'|(?&expression))*)>(?(DEFINE)(?<expression>\{(?:[^{}'"`]+|"[^"]*"|'[^']*'|`[^`]*`|(?&expression))*\}))~s
                REGEX;
            preg_match_all($tags, $source, $matches, PREG_OFFSET_CAPTURE);

            foreach ($matches[1] as [$props, $offset]) {
                $line = substr_count(substr($source, 0, $offset), "\n") + 1;
                $short = str_replace(base_path().'/', '', $file);

                if ($isMes && preg_match('/\bseverity\s*=/', $props)) {
                    $bad[] = "{$short}:{$line} — MES alerts use tone";
                }

                if (! preg_match('/\b'.$property.'\s*=\s*(?:([\x27"])(.*?)\1|\{)/s', $props, $m)) {
                    if ($isLegacy) {
                        $bad[] = "{$short}:{$line} — no severity";
                    }

                    continue;
                }

                if (isset($m[2]) && ! in_array($m[2], $values, true)) {
                    $bad[] = "{$short}:{$line} — unknown {$property} \"{$m[2]}\"";
                }
            }
        }

        $this->assertSame([], $bad, "Invalid InlineAlert props:\n".implode("\n", $bad));
    }

    /** @return array<int, string> */
    private function jsxFiles(): array
    {
        $files = [];

        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(resource_path('js'), \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($it as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.jsx')) {
                $files[] = $file->getPathname();
            }
        }

        $this->assertNotEmpty($files, 'Found no JSX to scan.');

        return $files;
    }
}
