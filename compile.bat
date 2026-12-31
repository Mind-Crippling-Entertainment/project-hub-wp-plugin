@echo off
setlocal EnableExtensions

cd /d "%~dp0"

echo ==================================================
echo  Project Hub Suite - Build ^& Package
echo ==================================================

where node >nul 2>nul
if %ERRORLEVEL%==0 (
    echo [1/2] Checking JavaScript syntax...
    node --check "project-hub-suite\assets\js\phs-portal.js"
    if errorlevel 1 goto :fail
    node --check "project-hub-suite\assets\js\phs-wizard.js"
    if errorlevel 1 goto :fail
    echo [OK] JavaScript syntax valid.
) else (
    echo [SKIP] Node.js not found on PATH; skipping JS syntax check.
)

echo [2/2] Syncing version.txt and packaging WordPress plugin zip...
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0package_plugin.ps1"
if errorlevel 1 goto :fail

echo.
echo [DONE] Build complete: dist\project-hub-suite.zip
if /i not "%~1"=="--no-pause" pause
exit /b 0

:fail
echo.
echo [ERROR] Build failed with exit code %ERRORLEVEL%.
if /i not "%~1"=="--no-pause" pause
exit /b 1
