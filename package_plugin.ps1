$ErrorActionPreference = "Stop"

$PluginDir   = (Resolve-Path (Join-Path $PSScriptRoot "project-hub-suite")).Path
$VersionFile = Join-Path $PluginDir "version.txt"
$DistDir     = Join-Path $PSScriptRoot "dist"
$ZipPath     = Join-Path $DistDir "project-hub-suite.zip"

if (-not (Test-Path -LiteralPath $VersionFile)) {
    throw "Missing version.txt at $VersionFile"
}
$Version = (Get-Content -LiteralPath $VersionFile -Raw).Trim()
if ([string]::IsNullOrWhiteSpace($Version)) {
    throw "version.txt is empty."
}

# Sync version from version.txt into WP plugin header and readme.txt
$Utf8NoBom = New-Object System.Text.UTF8Encoding($false)
$MainPhp   = Join-Path $PluginDir "project-hub-suite.php"
$ReadmeTxt = Join-Path $PluginDir "readme.txt"

if (Test-Path -LiteralPath $MainPhp) {
    $phpText = [System.IO.File]::ReadAllText($MainPhp, $Utf8NoBom)
    $phpText = [regex]::Replace($phpText, '(?m)^(\s*\*\s*Version:\s*).*$', "`${1}$Version")
    [System.IO.File]::WriteAllText($MainPhp, $phpText, $Utf8NoBom)
}

if (Test-Path -LiteralPath $ReadmeTxt) {
    $readmeText = [System.IO.File]::ReadAllText($ReadmeTxt, $Utf8NoBom)
    $readmeText = [regex]::Replace($readmeText, '(?m)^(Stable tag:\s*).*$', "`${1}$Version")
    [System.IO.File]::WriteAllText($ReadmeTxt, $readmeText, $Utf8NoBom)
}

New-Item -ItemType Directory -Force -Path $DistDir | Out-Null
if (Test-Path -LiteralPath $ZipPath) {
    Remove-Item -LiteralPath $ZipPath -Force
}

Add-Type -AssemblyName System.IO.Compression
Add-Type -AssemblyName System.IO.Compression.FileSystem

$zip = [System.IO.Compression.ZipFile]::Open($ZipPath, [System.IO.Compression.ZipArchiveMode]::Create)
try {
    $files = Get-ChildItem -LiteralPath $PluginDir -Recurse -File
    foreach ($file in $files) {
        $relPath = $file.FullName.Substring($PluginDir.Length).TrimStart('\', '/')
        $entryName = "project-hub-suite/" + ($relPath -replace '\\', '/')
        [System.IO.Compression.ZipFileExtensions]::CreateEntryFromFile(
            $zip,
            $file.FullName,
            $entryName,
            [System.IO.Compression.CompressionLevel]::Optimal
        ) | Out-Null
    }
} finally {
    $zip.Dispose()
}

Write-Host "[OK] Packaged WordPress plugin v$Version (POSIX paths): $ZipPath" -ForegroundColor Green
