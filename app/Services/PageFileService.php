<?php

namespace App\Services;

use App\Models\Document;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

class PageFileService
{
    /** Cached JPEG render of one page (created on first view). */
    public function image(Document $doc, int $page): string
    {
        $path = $doc->dir() . '/pages/p' . $page . '.jpg';
        if (!is_file($path)) {
            File::ensureDirectoryExists(dirname($path));
            PythonRunner::run('pdf.py', ['render', '--file', $doc->absolutePath(), '--page', $page,
                '--out', $path, '--dpi', config('archive.view_dpi')], 120);
        }
        return $path;
    }

    /** Word boxes (fractions of the page) for highlighting; computed once per page, then cached as JSON. */
    public function words(Document $doc, int $page): array
    {
        $path = $doc->dir() . '/pages/w' . $page . '.json';
        if (is_file($path)) {
            $cached = json_decode((string) file_get_contents($path), true);
            if (is_array($cached)) {
                return $cached;
            }
        }
        File::ensureDirectoryExists(dirname($path));
        $out = PythonRunner::run('words.py', ['--file', $doc->absolutePath(), '--page', $page,
            '--dpi', config('archive.ocr_dpi', 200), '--lang', config('archive.ocr_languages', 'eng+swa')], 180);
        $words = json_decode($out, true)['words'] ?? [];
        file_put_contents($path, json_encode($words));
        return $words;
    }

    /** New PDF containing only $pages (original order). Caller deletes the temp file after sending. */
    public function pdfForPages(Document $doc, array $pages): string
    {
        $tmpDir = storage_path('app/tmp');
        File::ensureDirectoryExists($tmpDir);
        $out = $tmpDir . '/' . Str::uuid() . '.pdf';
        PythonRunner::run('generate_page.py', ['--file', $doc->absolutePath(), '--pages', implode(',', $pages), '--out', $out], 300);
        return $out;
    }

    public function searchablePath(Document $doc): string
    {
        return $doc->dir() . '/generated/searchable.pdf';
    }
}
