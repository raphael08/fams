<?php

namespace App\Console\Commands;

use App\Jobs\ProcessDocument;
use App\Models\Document;
use App\Services\QueueKicker;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Makes sure every document that still needs OCR is in the OCR queue (exactly once):
 *  - "pending"                         -> queued if it is not queued yet
 *  - "processing" with no live worker  -> it was interrupted (crash/restart): reset and queued again
 *  - "failed" (only with --failed)     -> queued again
 * It does not run OCR itself; `php artisan ocr:worker` (or run-ocr.bat) does that.
 */
class OcrResume extends Command
{
    protected $signature = 'ocr:resume {--failed : Also retry documents whose OCR failed}';
    protected $description = 'Queue OCR for every pending / interrupted document that is not queued yet';

    public function handle(): int
    {
        $workerAlive = QueueKicker::workerRunning('default');

        // "processing" but nobody is working: the worker was killed. Safe to start over.
        $reset = 0;
        if (!$workerAlive) {
            $reset = Document::where('ocr_status', 'processing')->update(['ocr_status' => 'pending']);
        }

        $statuses = ['pending'];
        if ($this->option('failed')) {
            $statuses[] = 'failed';
        }

        $queued = $this->queuedDocumentIds();
        $added = 0;
        Document::whereIn('ocr_status', $statuses)->orderBy('id')->select('id', 'ocr_status')->chunkById(500, function ($docs) use (&$added, $queued) {
            foreach ($docs as $doc) {
                if (isset($queued[$doc->id])) {
                    continue;   // already waiting in the queue
                }
                if ($doc->ocr_status === 'failed') {
                    Document::whereKey($doc->id)->update(['ocr_status' => 'pending', 'ocr_error' => null]);
                }
                ProcessDocument::dispatch($doc->id);
                $added++;
            }
        });

        $waiting = DB::table('jobs')->where('queue', 'default')->count();
        $this->info("Reset interrupted: $reset | newly queued: $added | jobs waiting in queue: $waiting" . ($workerAlive ? ' | a worker is already running' : ''));

        return self::SUCCESS;
    }

    /** @return array<int,true> ids of documents that already have a ProcessDocument job waiting or running */
    private function queuedDocumentIds(): array
    {
        $ids = [];
        DB::table('jobs')->where('queue', 'default')->orderBy('id')->select('id', 'payload')->chunkById(1000, function ($rows) use (&$ids) {
            foreach ($rows as $row) {
                $payload = json_decode($row->payload, true);
                if (($payload['displayName'] ?? '') !== ProcessDocument::class) {
                    continue;
                }
                if (preg_match('/"documentId";i:(\d+);/', (string) ($payload['data']['command'] ?? ''), $m)) {
                    $ids[(int) $m[1]] = true;
                }
            }
        });
        return $ids;
    }
}
