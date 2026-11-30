<?php

/**
 * Folder import ("inbox"): copy big batches of files straight onto the server and let
 * `php artisan inbox:import --watch` pull them in little by little.
 * Everything can be changed in .env.
 */
return [
    // Folder to watch. May be on another drive, e.g. INBOX_PATH=D:\fams_inbox
    'path' => env('INBOX_PATH', storage_path('app/inbox')),

    // How many documents may be waiting for OCR before the next file is taken in.
    // Small number = gentle on the server ("kidogo kidogo"); bigger = faster.
    'backlog' => (int) env('INBOX_BACKLOG', 3),

    // Per-file size limit in MB for the folder import. 0 = no limit.
    'max_file_size' => (int) env('INBOX_MAX_FILE_SIZE', 0) * 1048576,

    // What to do with a file once it is safely in the archive:
    //   move   -> move it to the "_done" folder inside the inbox (safe, but uses extra disk space)
    //   delete -> delete it (saves disk space; the archive keeps its own copy)
    'after' => env('INBOX_AFTER', 'move'),

    // true  = import ALL files first (no OCR while uploading); OCR starts only when the inbox is empty.
    // false = OCR runs while importing, throttled by INBOX_BACKLOG / INBOX_WAIT_OCR.
    // While true, INBOX_BACKLOG and INBOX_WAIT_OCR are ignored.
    'ocr_after_import' => filter_var(env('INBOX_OCR_AFTER_IMPORT', true), FILTER_VALIDATE_BOOLEAN),

    // Folder by folder: when a folder's files are all imported, wait until its OCR has finished
    // before starting the next folder. Set INBOX_WAIT_OCR=false to start the next folder right away.
    'wait_ocr' => filter_var(env('INBOX_WAIT_OCR', true), FILTER_VALIDATE_BOOLEAN),

    // Seconds to wait when the inbox is empty / OCR is busy, before looking again.
    'idle_sleep' => (int) env('INBOX_IDLE_SLEEP', 30),

    // A file that changed in the last minute is checked twice this many seconds apart,
    // to make sure it has finished copying before it is imported.
    'settle' => (int) env('INBOX_SETTLE', 5),
];
