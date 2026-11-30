<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessZipImport;
use App\Models\ZipImport;
use App\Services\AuditService;
use App\Services\IngestService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

class UploadController extends Controller
{
    public function form()
    {
        return view('upload.document');
    }

    public function store(Request $request, IngestService $ingest)
    {
        $request->validate([
            'files'   => 'required|array|min:1',
            'files.*' => 'file',
        ]);

        $results = [];
        $lastImported = null;

        foreach ($request->file('files') as $file) {
            $name = $file->getClientOriginalName();

            if (!$file->isValid()) {
                $results[] = ['name' => $name, 'status' => 'failed', 'message' => 'Upload failed (file too large for server limits or interrupted).', 'url' => null];
                continue;
            }

            try {
                $r = $ingest->ingest($file->getRealPath(), $name, $request->user()->id);
            } catch (\Throwable $e) {
                report($e);
                $results[] = ['name' => $name, 'status' => 'failed', 'message' => 'Unexpected error while processing this file.', 'url' => null];
                continue;
            }

            if ($r['status'] === 'imported') {
                $lastImported = $r['document'];
            }

            $results[] = [
                'name'    => $name,
                'status'  => $r['status'],
                'message' => $r['message'],
                'url'     => $r['document'] ? route('documents.show', $r['document']) : null,
            ];
        }

        // Single successful file: keep the old behaviour and open the document.
        if (count($results) === 1 && $lastImported) {
            return redirect()->route('documents.show', $lastImported)->with('success', $results[0]['message']);
        }

        $imported = collect($results)->where('status', 'imported')->count();

        return redirect()->route('upload')
            ->with($imported > 0 ? 'success' : 'error', "$imported of " . count($results) . ' file(s) uploaded. OCR has been queued for the new documents.')
            ->with('upload_results', $results);
    }

    public function zipForm()
    {
        return view('upload.zip', ['imports' => ZipImport::latest()->limit(15)->get()]);
    }

    public function zipStore(Request $request)
    {
        $request->validate(['zip' => 'required|file|mimes:zip|max:' . intdiv(config('archive.max_zip_size'), 1024)]);
        $file = $request->file('zip');

        $uuid = (string) Str::uuid();
        $rel = "zip_imports/$uuid.zip";
        File::ensureDirectoryExists(storage_path('app/zip_imports'));
        $file->move(storage_path('app/zip_imports'), "$uuid.zip");

        $zip = ZipImport::create([
            'uuid' => $uuid, 'original_filename' => $file->getClientOriginalName(), 'zip_path' => $rel,
            'status' => 'queued', 'created_by' => $request->user()->id,
        ]);
        AuditService::log('ZIP_IMPORT', null, null, 'ZIP queued: ' . $zip->original_filename);
        ProcessZipImport::dispatch($zip->id);

        return redirect()->route('zip.show', $zip);
    }

    public function zipShow(ZipImport $zip)
    {
        return view('upload.zip-show', ['zip' => $zip, 'report' => json_decode($zip->report ?? '[]', true)]);
    }

    public function zipStatus(ZipImport $zip)
    {
        return response()->json([
            'total' => $zip->total_files, 'processed' => $zip->processed_files, 'imported' => $zip->imported_files,
            'duplicates' => $zip->duplicate_files, 'unsupported' => $zip->unsupported_files, 'failed' => $zip->failed_files,
            'status' => $zip->status, 'label' => $zip->statusLabel(), 'finished' => $zip->isFinished(), 'message' => $zip->message,
        ]);
    }
}
