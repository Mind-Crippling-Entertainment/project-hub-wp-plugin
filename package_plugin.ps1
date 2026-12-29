$ErrorActionPreference = "Stop"

$PluginDir = (Resolve-Path (Join-Path $PSScriptRoot "project-hub-suite")).Path
$DistDir   = Join-Path $PSScriptRoot "dist"
$ZipPath   = Join-Path $DistDir "project-hub-suite.zip"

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

Write-Host "[OK] Packaged WordPress plugin (POSIX paths): $ZipPath" -ForegroundColor Green
