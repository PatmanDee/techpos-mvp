# One-time PostgreSQL setup for local PowerSync on Windows (ADR 0012).
# Run in an ADMIN PowerShell from the repository root:
#
#   powershell -ExecutionPolicy Bypass -File infra\powersync\setup-windows.ps1
#
# It does README steps 2 and 3: logical replication, pg_hba.conf access for
# the Docker network, a PostgreSQL restart, and what setup.sql does (roles,
# grants, publication, storage database). The passwords for the two
# PowerSync roles are read from infra\powersync\.env. Safe to run again:
# each step checks first. Run "php artisan migrate" before it.

$ErrorActionPreference = 'Stop'

$here = Split-Path -Parent $MyInvocation.MyCommand.Path
$psql = 'C:\Program Files\PostgreSQL\17\bin\psql.exe'
$service = 'postgresql-x64-17'

$admin = ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
if (-not $admin) {
    throw 'Run this in an administrator PowerShell (right-click PowerShell > Run as administrator).'
}

if (-not (Test-Path $psql)) {
    throw "psql not found at $psql. Edit `$psql at the top of this script."
}

# Passwords chosen for the PowerSync roles, from infra\powersync\.env.
$envFile = Join-Path $here '.env'
if (-not (Test-Path $envFile)) {
    throw 'infra\powersync\.env is missing: copy .env.example and set the passwords first.'
}
$envText = Get-Content $envFile -Raw
$sourceMatch = [regex]::Match($envText, 'postgresql://powersync_role:([^@]+)@')
$storageMatch = [regex]::Match($envText, 'postgresql://powersync_storage_user:([^@]+)@')
if (-not $sourceMatch.Success -or -not $storageMatch.Success -or $envText -match 'CHANGE_ME') {
    throw 'Set both passwords in infra\powersync\.env first.'
}
$sourcePassword = $sourceMatch.Groups[1].Value
$storagePassword = $storageMatch.Groups[1].Value

# The postgres superuser password: asked once, used only by this process.
$secure = Read-Host 'Password of the PostgreSQL "postgres" user' -AsSecureString
$env:PGPASSWORD = [Runtime.InteropServices.Marshal]::PtrToStringAuto([Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure))

function Invoke-Sql([string]$database, [string]$sql) {
    $result = & $psql -U postgres -h 127.0.0.1 -d $database -v ON_ERROR_STOP=1 -At -c $sql
    if ($LASTEXITCODE -ne 0) {
        throw "psql failed: $sql"
    }
    return $result
}

try {
    # 1. Logical replication.
    $wal = Invoke-Sql 'postgres' 'SHOW wal_level;'
    $restart = $false
    if ($wal -ne 'logical') {
        Invoke-Sql 'postgres' 'ALTER SYSTEM SET wal_level = logical;' | Out-Null
        $restart = $true
        Write-Host 'wal_level set to logical (takes effect after the restart).'
    } else {
        Write-Host 'wal_level is already logical.'
    }

    # 2. Let the Docker network log in as the two PowerSync roles only.
    $hbaFile = Invoke-Sql 'postgres' 'SHOW hba_file;'
    $hba = Get-Content $hbaFile -Raw
    $lines = @(
        'host    all    powersync_role,powersync_storage_user    172.16.0.0/12      scram-sha-256',
        'host    all    powersync_role,powersync_storage_user    192.168.65.0/24    scram-sha-256'
    )
    $missing = @($lines | Where-Object { -not $hba.Contains($_) })
    if ($missing.Count -gt 0) {
        $backup = "$hbaFile.before-powersync"
        if (-not (Test-Path $backup)) {
            Copy-Item $hbaFile $backup
            Write-Host "Backed up pg_hba.conf to $backup"
        }
        $block = "`r`n# PowerSync in Docker Desktop (techpos, ADR 0012)`r`n" + ($missing -join "`r`n") + "`r`n"
        [IO.File]::AppendAllText($hbaFile, $block, [Text.Encoding]::ASCII)
        $restart = $true
        Write-Host 'Added the Docker network to pg_hba.conf.'
    } else {
        Write-Host 'pg_hba.conf already allows the Docker network.'
    }

    if ($restart) {
        Write-Host "Restarting $service..."
        Restart-Service $service
        Start-Sleep -Seconds 3
    }

    $wal = Invoke-Sql 'postgres' 'SHOW wal_level;'
    if ($wal -ne 'logical') {
        throw "wal_level is still '$wal' after the restart."
    }
    Write-Host 'Checked: wal_level = logical.'

    # 3. What setup.sql does, one step at a time so a re-run finishes
    #    whatever an earlier run left undone.
    foreach ($password in @($sourcePassword, $storagePassword)) {
        if ($password -notmatch '^[A-Za-z0-9]{16,}$') {
            throw 'Use letters and digits only (16 or more) for the passwords in .env.'
        }
    }

    # The synced tables, from publication.sql (kept in step with
    # sync-config.yaml by SyncStreamsTest).
    $publicationSql = Get-Content (Join-Path $PSScriptRoot 'publication.sql') -Raw
    if ($publicationSql -notmatch '(?s)SET TABLE\s+(.+?);') {
        throw 'publication.sql has no SET TABLE list.'
    }
    $tables = ($Matches[1] -replace '\s+', ' ').Trim()
    $missingTables = Invoke-Sql 'techpos' "SELECT count(*) FROM unnest(string_to_array('$($tables -replace ' ', '')', ',')) AS t WHERE to_regclass('public.' || t) IS NULL;"
    if ($missingTables -ne '0') {
        throw 'Some synced tables are missing in the techpos database: run "php artisan migrate" in apps\platform first.'
    }

    $hasRole = Invoke-Sql 'postgres' "SELECT count(*) FROM pg_roles WHERE rolname = 'powersync_role';"
    if ($hasRole -eq '0') {
        Invoke-Sql 'postgres' "CREATE ROLE powersync_role WITH REPLICATION BYPASSRLS LOGIN PASSWORD '$sourcePassword';" | Out-Null
        Write-Host 'Created powersync_role.'
    } else {
        Invoke-Sql 'postgres' "ALTER ROLE powersync_role WITH REPLICATION BYPASSRLS LOGIN PASSWORD '$sourcePassword';" | Out-Null
        Write-Host 'powersync_role exists; its password now matches .env.'
    }

    Invoke-Sql 'techpos' "GRANT SELECT ON $tables TO powersync_role;" | Out-Null
    Write-Host 'Granted read access on the synced tables.'

    $hasPublication = Invoke-Sql 'techpos' "SELECT count(*) FROM pg_publication WHERE pubname = 'powersync';"
    if ($hasPublication -eq '0') {
        Invoke-Sql 'techpos' "CREATE PUBLICATION powersync FOR TABLE $tables;" | Out-Null
        Write-Host 'Created the powersync publication.'
    } else {
        Invoke-Sql 'techpos' "ALTER PUBLICATION powersync SET TABLE $tables;" | Out-Null
        Write-Host 'The powersync publication now lists the synced tables.'
    }

    $hasStorageRole = Invoke-Sql 'postgres' "SELECT count(*) FROM pg_roles WHERE rolname = 'powersync_storage_user';"
    if ($hasStorageRole -eq '0') {
        Invoke-Sql 'postgres' "CREATE ROLE powersync_storage_user WITH LOGIN PASSWORD '$storagePassword';" | Out-Null
        Write-Host 'Created powersync_storage_user.'
    } else {
        Invoke-Sql 'postgres' "ALTER ROLE powersync_storage_user WITH LOGIN PASSWORD '$storagePassword';" | Out-Null
        Write-Host 'powersync_storage_user exists; its password now matches .env.'
    }

    $hasStorageDb = Invoke-Sql 'postgres' "SELECT count(*) FROM pg_database WHERE datname = 'powersync_storage';"
    if ($hasStorageDb -eq '0') {
        Invoke-Sql 'postgres' 'CREATE DATABASE powersync_storage OWNER powersync_storage_user;' | Out-Null
        Write-Host 'Created the powersync_storage database.'
    } else {
        Write-Host 'The powersync_storage database already exists.'
    }

    Write-Host ''
    Write-Host 'Done. Next, from infra\powersync:  docker compose up -d'
} finally {
    Remove-Item Env:\PGPASSWORD -ErrorAction SilentlyContinue
    $sourcePassword = $null
    $storagePassword = $null
}
