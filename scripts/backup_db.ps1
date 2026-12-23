<#
.SYNOPSIS
    Automated PostgreSQL Backup Script for Court Visitor Management System (CVMS).
    Creates a compressed pg_dump archive (.dump) and plain SQL backup (.sql)
    inside non-webroot storage/backups/ with SHA-256 checksums.
#>
param(
    [int]$RetainDays = 14
)

$ErrorActionPreference = 'Stop'
$projectRoot = Split-Path -Parent $PSScriptRoot
$envPath = Join-Path $projectRoot 'config\.env'
if (-not (Test-Path $envPath)) {
    throw "Missing config\.env at $envPath"
}

$envMap = @{}
foreach ($line in Get-Content $envPath) {
    $trim = $line.Trim()
    if ($trim -eq '' -or $trim.StartsWith('#')) { continue }
    $idx = $trim.IndexOf('=')
    if ($idx -gt 0) {
        $k = $trim.Substring(0, $idx).Trim()
        $v = $trim.Substring($idx + 1).Trim().Trim('"')
        $envMap[$k] = $v
    }
}

$pgBin = 'C:\Program Files\PostgreSQL\19\bin'
$pgDump = Join-Path $pgBin 'pg_dump.exe'
if (-not (Test-Path $pgDump)) {
    throw "pg_dump.exe not found at $pgDump"
}

$backupDir = Join-Path $projectRoot 'storage\backups'
if (-not (Test-Path $backupDir)) {
    New-Item -ItemType Directory -Path $backupDir -Force | Out-Null
}

$stamp = Get-Date -Format 'yyyyMMdd_HHmmss'
$dbName = $envMap['DB_NAME']
$dumpFile = Join-Path $backupDir "${dbName}_${stamp}.dump"
$sqlFile = Join-Path $backupDir "${dbName}_${stamp}.sql"
$shaFile = "${dumpFile}.sha256"

$env:PGPASSWORD = $envMap['DB_PASS']
try {
    & $pgDump -h $envMap['DB_HOST'] -p $envMap['DB_PORT'] -U $envMap['DB_USER'] -d $dbName -F c -Z 6 -f $dumpFile
    if ($LASTEXITCODE -ne 0) { throw "pg_dump custom archive failed with exit code $LASTEXITCODE" }

    & $pgDump -h $envMap['DB_HOST'] -p $envMap['DB_PORT'] -U $envMap['DB_USER'] -d $dbName -F p -f $sqlFile
    if ($LASTEXITCODE -ne 0) { throw "pg_dump plain SQL failed with exit code $LASTEXITCODE" }
}
catch {
    Remove-Item -Path $dumpFile, $sqlFile -Force -ErrorAction SilentlyContinue
    throw
}
finally {
    Remove-Item Env:\PGPASSWORD -ErrorAction SilentlyContinue
}

$hash = (Get-FileHash -Path $dumpFile -Algorithm SHA256).Hash.ToLowerInvariant()
"$hash  $(Split-Path -Leaf $dumpFile)" | Out-File -FilePath $shaFile -Encoding ascii

if ($RetainDays -gt 0) {
    $cutoff = (Get-Date).AddDays(-$RetainDays)
    Get-ChildItem -Path $backupDir -File | Where-Object {
        $_.Extension -in '.dump', '.sql', '.sha256' -and $_.LastWriteTime -lt $cutoff
    } | Remove-Item -Force -ErrorAction SilentlyContinue
}

Write-Output "BACKUP_OK: dump=$dumpFile size=$((Get-Item $dumpFile).Length) sql=$sqlFile sha256=$hash"
