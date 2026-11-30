FOLDER IMPORT (copy files straight to the server, OCR little by little)

1. Copy these files into your project (same paths). Nothing else is overwritten except
   app/Services/IngestService.php (adds an optional size-limit argument).
2. Optional .env settings:
     INBOX_PATH=D:\fams_inbox      # default: storage/app/inbox
     INBOX_BACKLOG=3               # documents allowed to wait for OCR before the next file is taken
     INBOX_MAX_FILE_SIZE=0         # MB per file, 0 = no limit
     INBOX_AFTER=move              # move (to _done) or delete (saves disk space)
     INBOX_OCR_AFTER_IMPORT=true   # import everything first; OCR starts only when the inbox is empty
     INBOX_WAIT_OCR=true           # finish a folder's OCR before starting the next folder
   Then run: php artisan config:clear
3. Copy your files/folders into the inbox folder (sub-folders are fine).
4. Start the importer:
     Windows:  double-click run-inbox-import.bat   (leave it open)
     Linux:    nohup ./run-inbox-import.sh &
   One-off run:  php artisan inbox:import
   Check progress:  php artisan inbox:import --status

Result folders inside the inbox: _done, _duplicates, _unsupported, _failed (with a .error.txt).
Files starting with "_" or "." and *.tmp/*.part are ignored.
