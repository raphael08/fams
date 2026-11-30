@echo off
REM Automatic OCR: keeps queuing every pending / interrupted document and runs the OCR worker.
REM Leave this window open. Safe to start more than once (only one worker runs at a time).
cd /d "%~dp0"

REM --- Which PHP to use? The project needs PHP 8.3 or newer. ---------------------------------
REM If auto-detect picks the wrong one, set the full path yourself, for example:
REM   set "PHP_EXE=C:\laragon\bin\php\php-8.3.14-Win32-vs16-x64\php.exe"
set "PHP_EXE=php"
for /d %%D in ("C:\laragon\bin\php\php-8.3*" "C:\laragon\bin\php\php-8.4*") do (
    if exist "%%~D\php.exe" set "PHP_EXE=%%~D\php.exe"
)
echo Using PHP: %PHP_EXE%
"%PHP_EXE%" -v | findstr /B "PHP"
REM ---------------------------------------------------------------------------------------------

REM Set to 1 to also retry documents whose OCR FAILED (done once, when this window starts).
set RETRY_FAILED=0

if "%RETRY_FAILED%"=="1" (
    "%PHP_EXE%" artisan ocr:resume --failed
)

:loop
echo.
echo [%date% %time%] Checking for documents that need OCR...
"%PHP_EXE%" artisan ocr:resume
"%PHP_EXE%" artisan ocr:worker
echo Queue is being worked on by the background worker (or is empty). Checking again in 30 seconds... (close this window to stop)
timeout /t 30 /nobreak >nul
goto loop
