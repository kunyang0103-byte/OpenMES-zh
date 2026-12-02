<?php

namespace App\Console\Commands;

use Dompdf\Dompdf;
use Dompdf\Options;
use FontLib\Font;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class RegisterChinesePdfFont extends Command
{
    protected $signature = 'openmes:register-chinese-pdf-font {path : Local TrueType font with Simplified Chinese glyphs}';

    protected $description = 'Register a local font for Simplified Chinese PDF reports and labels';

    public function handle(): int
    {
        $source = realpath($this->argument('path'));
        if (! $source || ! is_file($source) || strtolower(pathinfo($source, PATHINFO_EXTENSION)) !== 'ttf') {
            $this->error('Provide the path to a local .ttf font.');

            return self::FAILURE;
        }

        $directory = storage_path('fonts');
        $filename = 'openmes-chinese';
        File::ensureDirectoryExists($directory);
        $font = Font::load($source);
        if (! $font) {
            $this->error('The font file could not be read.');

            return self::FAILURE;
        }

        $font->parse();
        $font->saveAdobeFontMetrics("$directory/$filename.ufm");
        $font->close();
        File::copy($source, "$directory/$filename.ttf");

        $pdf = new Dompdf(new Options(['fontDir' => $directory, 'fontCache' => $directory]));
        $pdf->getFontMetrics()->setFontFamily('OpenMESChinese', [
            'normal' => $filename,
            'bold' => $filename,
            'italic' => $filename,
            'bold_italic' => $filename,
        ]);

        $this->info('Chinese PDF font registered.');

        return self::SUCCESS;
    }
}
