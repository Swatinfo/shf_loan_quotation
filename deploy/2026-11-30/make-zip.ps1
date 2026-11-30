# Builds this release's change zip from the files listed in MANIFEST.txt (same folder).
# Run on the DEV machine (Windows):
#   powershell -ExecutionPolicy Bypass -File deploy/2026-11-30/make-zip.ps1
# Paths resolve from THIS script's folder, so it works from any CWD.
# Output: shf-changes-<ddMMyyHHmmss>.zip next to this script (older shf-changes-*.zip are removed).
param(
    [string]$Root,       # repo root (default: two levels up = the project root)
    [string]$Manifest,   # file list (default: MANIFEST.txt beside this script)
    [string]$Out         # output zip (default: shf-changes-<ddMMyyHHmmss>.zip beside this script)
)

$ErrorActionPreference = 'Stop'
$ScriptDir = $PSScriptRoot
if (-not $ScriptDir) { $ScriptDir = Split-Path -Parent $MyInvocation.MyCommand.Path }
if (-not $Root)     { $Root     = (Resolve-Path (Join-Path $ScriptDir '..\..')).Path }
if (-not $Manifest) { $Manifest = Join-Path $ScriptDir 'MANIFEST.txt' }
if (-not $Out)      { $Out      = Join-Path $ScriptDir ('shf-changes-' + (Get-Date -Format 'ddMMyyHHmmss') + '.zip') }

Add-Type -AssemblyName System.IO.Compression
Add-Type -AssemblyName System.IO.Compression.FileSystem

$rootFull = (Resolve-Path $Root).Path
Get-ChildItem -Path $ScriptDir -Filter 'shf-changes-*.zip' -ErrorAction SilentlyContinue | Remove-Item -Force
if (Test-Path $Out) { Remove-Item $Out -Force }

$fs = [System.IO.File]::Open($Out, [System.IO.FileMode]::Create)
$arch = New-Object System.IO.Compression.ZipArchive($fs, [System.IO.Compression.ZipArchiveMode]::Create)
$count = 0
$missing = 0
try {
    foreach ($line in Get-Content $Manifest) {
        $rel = $line.Trim()
        if ($rel -eq '' -or $rel.StartsWith('#')) { continue }
        $src = Join-Path $rootFull ($rel -replace '/', '\')
        if (-not (Test-Path $src -PathType Leaf)) { Write-Host "MISSING: $rel"; $missing++; continue }
        # Forward-slash entry names (zip-spec correct, Linux-safe).
        [void][System.IO.Compression.ZipFileExtensions]::CreateEntryFromFile($arch, $src, $rel, [System.IO.Compression.CompressionLevel]::Optimal)
        $count++
    }
} finally {
    $arch.Dispose()
    $fs.Dispose()
}
Write-Host "Wrote $Out with $count entries ($missing missing)."
if ($missing -gt 0) { exit 1 }
