# Controlled destructive import. This listener check is only a preliminary
# check and cannot prove which server a later PHP connection reaches.
# The PHP importer checks identity on its executing connection and requires
# explicit confirmation after immediate manual listener/server verification.
$ErrorActionPreference = 'Stop'

try {
    $expectedPort = 3306
    $expectedMysqlBin = [System.IO.Path]::GetFullPath('C:\xampp\mysql\bin').TrimEnd('\')
    $expectedExecutables = @('mysqld.exe', 'mariadbd.exe')
    $owners = @(
        Get-NetTCPConnection -LocalPort $expectedPort -State Listen |
            Select-Object -ExpandProperty OwningProcess -Unique
    )

    if ($owners.Count -ne 1) {
        throw 'Expected one MySQL listener process.'
    }

    $listenerProcess = Get-CimInstance Win32_Process -Filter "ProcessId = $($owners[0])"
    if ($null -eq $listenerProcess.ExecutablePath) {
        throw 'Listener executable path is unavailable.'
    }

    $listenerPath = [System.IO.Path]::GetFullPath($listenerProcess.ExecutablePath)
    $listenerRoot = [System.IO.Path]::GetDirectoryName($listenerPath)
    $listenerName = [System.IO.Path]::GetFileName($listenerPath)
    if (-not [string]::Equals($listenerRoot.TrimEnd('\'), $expectedMysqlBin, [System.StringComparison]::OrdinalIgnoreCase)
        -or $expectedExecutables -notcontains $listenerName) {
        throw 'Port 3306 is not owned by the expected XAMPP server binary.'
    }

    $phpPath = 'C:\xampp\php\php.exe'
    $importerPath = Join-Path $PSScriptRoot 'import-qa-schema.php'
    if (-not (Test-Path -LiteralPath $phpPath -PathType Leaf)
        -or -not (Test-Path -LiteralPath $importerPath -PathType Leaf)) {
        throw 'The controlled importer or XAMPP PHP CLI is unavailable.'
    }

    & $phpPath $importerPath
    if ($LASTEXITCODE -ne 0) {
        exit 1
    }
} catch {
    [Console]::Error.WriteLine('Import precheck failed; no schema import was authorized. Details redacted.')
    exit 1
}
