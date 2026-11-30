<?php

namespace App\Console\Commands;

use App\Jobs\ProcessDocument;
use App\Models\Document;
use App\Models\User;
use App\Services\IngestService;
use App\Services\QueueKicker;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;

/**
 * Takes files that were copied straight into the inbox folder and imports them one by one.
 * A new file is only taken when the OCR backlog is small, so big batches (100 GB+) are
 * processed gradually without overloading the server.
 *
 *   php artisan inbox:import            -> import everything in the inbox, then stop
 *   php artisan inbox:import --watch    -> keep running and pick up new files as they arrive
 *   php artisan inbox:import --status   -> show what is waiting
 */
class InboxImport extends Command
{
    protected $signature = 'inbox:import
        {--watch : Keep running and wait for new files when the inbox is empty}
        {--backlog= : Max documents waiting for OCR before the next file is taken (default from INBOX_BACKLOG)}
        {--limit=0 : Stop after this many files (0 = no limit)}
        {--user= : User ID recorded as the uploader (default: first active administrator)}
        {--delete-after : Delete each file after import instead of moving it to _done}
        {--status : Only show what is waiting, then exit}';

    protected $description = 'Import files dropped into the inbox folder, little by little, and queue OCR';

    private const FOLDERS = ['_done', '_duplicates', '_failed', '_unsupported'];

    private string $root;
    private array $warned = [];
    private array $handled = [];            // files already processed in this run (path => size|mtime)
    private ?string $currentDir = null;   // folder being worked on right now

    public function handle(IngestService $ingest): int
    {
        set_time_limit(0);
        $this->root = rtrim((string) config('inbox.path'), '\\/');
        File::ensureDirectoryExists($this->root);
        foreach (self::FOLDERS as $f) {
            File::ensureDirectoryExists($this->root . DIRECTORY_SEPARATOR . $f);
        }

        if ($this->option('status')) {
            return $this->status();
        }

        // Only one importer at a time.
        $lock = fopen(storage_path('framework/inbox-import.lock'), 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            $this->warn('Another inbox import is already running.');
            return self::SUCCESS;
        }

        $userId = $this->option('user') !== null ? (int) $this->option('user') : $this->defaultUserId();
        $backlogMax = max(1, (int) ($this->option('backlog') ?: config('inbox.backlog')));
        $limit = (int) $this->option('limit');
        $maxSize = (int) config('inbox.max_file_size');
        $delete = $this->option('delete-after') || config('inbox.after') === 'delete';
        $idle = max(1, (int) config('inbox.idle_sleep'));
        $defer = (bool) config('inbox.ocr_after_import');   // import everything first, OCR afterwards
        $waitOcr = !$defer && config('inbox.wait_ocr');
        $needOcr = [];

        $this->info('Inbox importer v6 (folder by folder, repeat-safe)');
        $this->info("Inbox: {$this->root}");
        $this->info(($defer ? 'OCR starts after ALL files are imported' : 'OCR backlog limit: ' . $backlogMax) . ' | after import: ' . ($delete ? 'delete' : 'move to _done') . ($this->option('watch') ? ' | watching' : ''));

        $counts = ['imported' => 0, 'duplicate' => 0, 'unsupported' => 0, 'failed' => 0];
        $unstable = [];   // files still being copied: skipped until the next round
        $taken = 0;

        while (true) {
            if ($limit > 0 && $taken >= $limit) {
                break;
            }

            $file = $this->nextFile($unstable);
            if ($file === null) {
                $this->startOcr($needOcr);   // everything is uploaded: now OCR can begin
                if (!$this->option('watch')) {
                    break;
                }
                $unstable = [];
                sleep($idle);
                continue;
            }

            // Folder by folder: a new folder only starts when the previous one is completely done.
            $dir = dirname($file);
            if ($dir !== $this->currentDir) {
                if ($this->currentDir !== null && $waitOcr) {
                    $announced = false;
                    while ($this->backlog() > 0) {
                        if (!$announced) {
                            $this->info('Folder imported, waiting for its OCR to finish: ' . $this->relative($this->currentDir));
                            $announced = true;
                        }
                        QueueKicker::kick();
                        sleep($idle);
                    }
                }
                if ($this->currentDir !== null) {
                    $this->info('Finished folder: ' . $this->relative($this->currentDir));
                }
                $this->currentDir = $dir;
                $this->info('Starting folder: ' . $this->relative($dir));
            }

            // "Little by little": wait until OCR has caught up.
            if (!$defer && $this->backlog() >= $backlogMax) {
                QueueKicker::kick();
                sleep($idle);
                continue;
            }

            // Gone since the scan (moved/deleted by someone): nothing to do.
            clearstatcache(true, $file);
            if (!is_file($file)) {
                $unstable[$file] = true;
                continue;
            }

            // Locked by another program (still copying, antivirus, Explorer): try again next round.
            $h = @fopen($file, 'rb');
            if ($h === false) {
                $this->line('File is locked or unreadable, will retry later: ' . basename($file));
                $unstable[$file] = true;
                continue;
            }
            fclose($h);

            if (!$this->isStable($file)) {
                $this->line('Still being copied, skipping for now: ' . basename($file));
                $unstable[$file] = true;
                continue;
            }

            $taken++;
            $rel = ltrim(substr($file, strlen($this->root)), '\\/');
            $sig = $this->signature($file);
            $status = $this->importOne($ingest, $file, $rel, $userId, $maxSize, $delete, !$defer, $message, $docId);
            clearstatcache(true, $file);
            // Never process the same unchanged file twice in one run, even if something puts it back.
            $this->handled[$file] = $sig;
            if (is_file($file)) {
                $message .= ' [source file left in place - see message above]';
            }
            $counts[$status]++;
            $this->line(sprintf('[%s] %s - %s', strtoupper($status), $rel, $message));

            if ($status === 'imported') {
                if ($defer) {
                    if ($docId) {
                        $needOcr[] = $docId;   // OCR waits until the whole inbox is uploaded
                    }
                } else {
                    QueueKicker::kick();   // make sure the OCR worker is running
                }
            }
        }

        $this->startOcr($needOcr);   // also when stopped by --limit

        $this->info(sprintf('Done. Imported: %d, duplicates: %d, unsupported: %d, failed: %d.',
            $counts['imported'], $counts['duplicate'], $counts['unsupported'], $counts['failed']));

        flock($lock, LOCK_UN);
        fclose($lock);
        return self::SUCCESS;
    }

    /** Import one file and put the source where it belongs. Returns the final status. */
    private function importOne(IngestService $ingest, string $file, string $rel, ?int $userId, int $maxSize, bool $delete, bool $dispatchOcr, ?string &$message, ?int &$docId): string
    {
        $docId = null;
        try {
            $r = $ingest->ingest($file, basename($file), $userId, null, $dispatchOcr, $maxSize);
            if ($r['status'] === 'imported' && $r['document']
                && in_array($r['document']->ocr_status, ['pending', 'processing', 'failed'], true)) {
                $docId = $r['document']->id;
            }
            $status = in_array($r['status'], ['imported', 'duplicate', 'unsupported'], true) ? $r['status'] : 'failed';
            $message = $r['message'];
        } catch (Throwable $e) {
            report($e);
            $status = 'failed';
            $message = substr($e->getMessage(), 0, 300);
        }

        try {
            if ($status === 'imported' || $status === 'duplicate') {
                // The archive already holds this content, so the source is no longer needed.
                if ($delete) {
                    $this->removeSource($file);
                } else {
                    $this->moveTo($file, $status === 'imported' ? '_done' : '_duplicates', $rel);
                }
            } elseif ($status === 'unsupported') {
                $this->moveTo($file, '_unsupported', $rel);
            } else {
                $dest = $this->moveTo($file, '_failed', $rel);
                if ($dest) {
                    @file_put_contents($dest . '.error.txt', $message . PHP_EOL);
                }
            }
        } catch (Throwable $e) {
            $message .= ' (could not move the source file: ' . $e->getMessage() . ')';
        }

        return $status;
    }

    /** Move a file into one of the status folders, keeping its sub-folder path. Returns the new path. */
    private function moveTo(string $file, string $folder, string $rel): ?string
    {
        if (!is_file($file)) {
            return null;
        }
        $dest = $this->root . DIRECTORY_SEPARATOR . $folder . DIRECTORY_SEPARATOR . $rel;
        File::ensureDirectoryExists(dirname($dest));
        if (file_exists($dest)) {
            $info = pathinfo($dest);
            $dest = $info['dirname'] . DIRECTORY_SEPARATOR . $info['filename'] . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(2))
                . (isset($info['extension']) ? '.' . $info['extension'] : '');
        }
        if (!@rename($file, $dest)) {            // different drive, read-only or locked: copy then remove
            if (!copy($file, $dest)) {
                throw new \RuntimeException('could not copy to ' . $folder . ': ' . (error_get_last()['message'] ?? 'unknown error'));
            }
            $this->removeSource($file);
        }
        return $dest;
    }

    /** Delete the source file and make sure it is really gone (Windows can refuse silently). */
    private function removeSource(string $file): void
    {
        if (@unlink($file) || !file_exists($file)) {
            return;
        }
        @chmod($file, 0666);   // read-only attribute
        if (@unlink($file) || !file_exists($file)) {
            return;
        }
        throw new \RuntimeException('could not remove source file (locked or no permission): ' . (error_get_last()['message'] ?? 'unknown error'));
    }

    private function signature(string $file): string
    {
        clearstatcache(true, $file);
        return @filesize($file) . '|' . @filemtime($file);
    }

    /**
     * Next file to import, working folder by folder: keep taking files from the current folder
     * until it is empty, then move to the next folder (alphabetical). Status folders (_done ...),
     * hidden/temp files and files marked unstable are ignored.
     */
    private function nextFile(array $skip): ?string
    {
        $byDir = [];
        foreach ($this->waitingFiles() as $path) {
            if (isset($skip[$path])) {
                continue;
            }
            if (isset($this->handled[$path]) && $this->handled[$path] === $this->signature($path)) {
                if (empty($this->warned[$path])) {
                    $this->warned[$path] = true;
                    $this->warn('Already processed and still in the inbox, skipping: ' . $this->relative(dirname($path)) . DIRECTORY_SEPARATOR . basename($path));
                }
                continue;
            }
            $byDir[dirname($path)][] = $path;
        }
        if (!$byDir) {
            return null;
        }

        if ($this->currentDir !== null && isset($byDir[$this->currentDir])) {
            $dir = $this->currentDir;
        } else {
            $dirs = array_keys($byDir);
            sort($dirs, SORT_NATURAL | SORT_FLAG_CASE);
            $dir = $dirs[0];
        }

        $files = $byDir[$dir];
        sort($files, SORT_NATURAL | SORT_FLAG_CASE);
        return $files[0];
    }

    /** Queue OCR for every document imported in this batch, then make sure the OCR worker is running. */
    private function startOcr(array &$ids): void
    {
        if (!$ids) {
            return;
        }
        foreach ($ids as $id) {
            ProcessDocument::dispatch($id);
        }
        $this->info('All files uploaded. OCR queued for ' . count($ids) . ' document(s).');
        $ids = [];
        QueueKicker::kick();
    }

    private function relative(string $dir): string
    {
        $rel = ltrim(substr($dir, strlen($this->root)), '\\/');
        return $rel === '' ? '(inbox root)' : $rel;
    }

    /** @return \Generator<string> */
    private function waitingFiles(): \Generator
    {
        $dirs = new RecursiveDirectoryIterator($this->root, RecursiveDirectoryIterator::SKIP_DOTS);
        $filter = new RecursiveCallbackFilterIterator($dirs, function ($current) {
            $name = $current->getFilename();
            if ($name === '' || $name[0] === '_' || $name[0] === '.') {
                return false;   // _done, _failed, ... and hidden files / folders
            }
            return true;
        });
        foreach (new RecursiveIteratorIterator($filter) as $f) {
            if (!$f->isFile()) {
                continue;
            }
            $name = strtolower($f->getFilename());
            if (preg_match('/\.(tmp|part|crdownload|partial|filepart)$/', $name) || in_array($name, ['thumbs.db', 'desktop.ini'], true)) {
                continue;
            }
            yield $f->getPathname();
        }
    }

    /** A file touched in the last minute might still be copying: check that its size stops changing. */
    private function isStable(string $file): bool
    {
        clearstatcache(true, $file);
        $recent = time() - max((int) @filemtime($file), (int) @filectime($file)) < 60;
        if (!$recent) {
            return true;
        }
        $a = @filesize($file);
        sleep(max(1, (int) config('inbox.settle')));
        clearstatcache(true, $file);
        return $a !== false && $a === @filesize($file);
    }

    private function backlog(): int
    {
        return Document::whereIn('ocr_status', ['pending', 'processing'])->count();
    }

    private function defaultUserId(): ?int
    {
        return User::where('role', 'admin')->where('is_active', true)->orderBy('id')->value('id')
            ?? User::orderBy('id')->value('id');
    }

    private function status(): int
    {
        $n = 0;
        $bytes = 0;
        foreach ($this->waitingFiles() as $p) {
            $n++;
            $bytes += (int) @filesize($p);
        }
        $this->info("Inbox: {$this->root}");
        $this->line("Waiting to be imported: $n file(s), " . round($bytes / 1073741824, 2) . ' GB');
        $this->line('Documents waiting for OCR / in OCR: ' . $this->backlog());
        foreach (self::FOLDERS as $f) {
            $c = count(File::allFiles($this->root . DIRECTORY_SEPARATOR . $f));
            $this->line(sprintf('%-13s %d file(s)', $f, $c));
        }
        return self::SUCCESS;
    }
}
