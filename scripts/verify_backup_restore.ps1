<#
.SYNOPSIS
    Verifies integrity of the latest (or specified) CVMS PostgreSQL backup archive
    using SHA-256 checksum validation and pg_restore table-of-contents inspection.
    If executed with a DBA role holding CREATEDB privilege (-TestLiveRestore),
    performs a clean temporary database restore and schema row-count verification.
#>
param(
    [string]$DumpPath = '',
    [switch]$TestLiveRestore,
    [string]$AdminDbUser = ''
)

$ErrorActionPreference = 'Stop'
$projectRoot = Split-Path -Parent $PSScriptRoot
$backupDir = Join-Path $projectRoot 'storage\backups'
$pgBin = 'C:\Program Files\PostgreSQL\19\bin'
$pgRestore = Join-Path $pgBin 'pg_restore.exe'

if ($DumpPath -eq '') {
    $latest = Get-ChildItem -Path $backupDir -Filter '*.dump' | Sort-Object LastWriteTime -Descending | Select-Object -First 1
    if ($null -eq $latest) {
        throw "No .dump backups found in $backupDir"
    }
    $DumpPath = $latest.FullName
}

if (-not (Test-Path $DumpPath)) {
    throw "Backup archive not found: $DumpPath"
}

$shaFile = "${DumpPath}.sha256"
if (Test-Path $shaFile) {
    $expectedHash = (Get-Content $shaFile -First 1).Split(' ')[0].Trim().ToLowerInvariant()
    $actualHash = (Get-FileHash -Path $DumpPath -Algorithm SHA256).Hash.ToLowerInvariant()
    if ($expectedHash -ne $actualHash) {
        throw "SHA-256 mismatch! expected=$expectedHash actual=$actualHash"
    }
    Write-Output "CHECKSUM_OK: $actualHash"
}

$toc = & $pgRestore --list $DumpPath
if ($LASTEXITCODE -ne 0) {
    throw "pg_restore --list failed with exit code $LASTEXITCODE"
}

$tableLines = ($toc | Select-String 'TABLE DATA public ').Count
$schemaTables = ($toc | Select-String 'TABLE public ').Count
$triggers = ($toc | Select-String 'TRIGGER public ').Count
Write-Output "ARCHIVE_TOC_OK: schema_tables=$schemaTables table_data_entries=$tableLines triggers=$triggers"

if ($TestLiveRestore) {
    $psql = Join-Path $pgBin 'psql.exe'
    $user = if ($AdminDbUser -ne '') { $AdminDbUser } else { 'postgres' }
    $tempDb = 'evisitor_restore_verify_' + (Get-Date -Format 'HHmmss')
    & $psql -h 127.0.0.1 -p 5432 -U $user -d postgres -c "CREATE DATABASE $tempDb;"
    if ($LASTEXITCODE -ne 0) { throw "Failed creating temporary verification DB $tempDb" }
    try {
        & $pgRestore -h 127.0.0.1 -p 5432 -U $user -d $tempDb --no-owner $DumpPath
        if ($LASTEXITCODE -ne 0) { throw "pg_restore failed into $tempDb" }
        $cnt = & $psql -h 127.0.0.1 -p 5432 -U $user -d $tempDb -tAc "SELECT count(*) FROM information_schema.tables WHERE table_schema='public';"
        Write-Output "LIVE_RESTORE_OK: db=$tempDb tables=$cnt"
    }
    finally {
        & $psql -h 127.0.0.1 -p 5432 -U $user -d postgres -c "DROP DATABASE IF EXISTS $tempDb;"
    }
}
