<?php

namespace App\Domain\Print;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Turns an HTML page into a PDF with Gotenberg's headless Chromium (plan Day 51). The page
 * must be self-contained (inline CSS, SVG and images), since Gotenberg gets one file.
 */
class Gotenberg
{
    public static function htmlToPdf(string $html, float $widthMm, float $heightMm): string
    {
        $inch = fn (float $mm) => (string) round($mm / 25.4, 4);
        $response = Http::timeout(90)
            ->attach('files', $html, 'index.html', ['Content-Type' => 'text/html'])
            ->post(rtrim((string) config('services.gotenberg.url'), '/').'/forms/chromium/convert/html', [
                'paperWidth' => $inch($widthMm),
                'paperHeight' => $inch($heightMm),
                'marginTop' => '0',
                'marginBottom' => '0',
                'marginLeft' => '0',
                'marginRight' => '0',
                'printBackground' => 'true',
                'preferCssPageSize' => 'true',
            ]);
        if (! $response->successful() || ! str_starts_with($response->body(), '%PDF')) {
            throw new RuntimeException('The PDF service did not answer ('.$response->status().'). Try again in a minute.');
        }

        return $response->body();
    }
}
