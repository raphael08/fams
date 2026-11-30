@echo off
REM Keeps the inbox importer running. Leave this window open (or run it as a scheduled task at startup).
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

:loop
"%PHP_EXE%" artisan inbox:import --watch
echo Importer stopped. Restarting in 10 seconds... (close this window to stop)
timeout /t 10 /nobreak >nul
goto loop
