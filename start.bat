@echo off
cd /d "%~dp0"
setlocal

rem PHP: the "php" folder next to this file when there is one (PHP for Windows, unzipped there),
rem else the php on PATH. A php folder without php.ini gets one that loads what the tool needs.
rem (No ( ) blocks: a folder path with ")" in it, like "Program Files (x86)", would break them.)
set "PHP=php"
if not exist "%~dp0php\php.exe" goto onpath
set "PHP=%~dp0php\php.exe"
if exist "%~dp0php\php.ini" goto run
> "%~dp0php\php.ini" echo ; Written by the deploy tool's start.bat: the extensions the tool needs.
>> "%~dp0php\php.ini" echo extension_dir="%~dp0php\ext"
>> "%~dp0php\php.ini" echo extension=curl
>> "%~dp0php\php.ini" echo extension=mbstring
>> "%~dp0php\php.ini" echo extension=openssl
goto run

:onpath
where php >nul 2>nul || goto nophp

:run
where git >nul 2>nul || echo Warning: git was not found. Install Git for Windows (https://git-scm.com) for locals to work.
echo Deploy tool: http://127.0.0.1:8090
"%PHP%" -S 127.0.0.1:8090 router.php
goto :eof

:nophp
echo PHP was not found on this computer.
echo.
echo 1. Download PHP 8.3 for Windows, "VS16 x64 Thread Safe" zip: https://windows.php.net/download
echo 2. Unzip it into a folder named php next to start.bat, so php\php.exe exists.
echo 3. Run start.bat again.
echo.
echo If php.exe then says vcruntime140.dll is missing, install the Visual C++ Redistributable
echo (x64): https://aka.ms/vs/17/release/vc_redist.x64.exe
echo.
pause
