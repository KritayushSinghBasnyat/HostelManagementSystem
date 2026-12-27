# Diagnostic only: checks the QA database connection.
# This script does NOT import or modify the database schema.
$ErrorActionPreference = 'Stop'

try {
    # 1. Verify the process listening on port 3306.
    $expectedPort = 3306
    $expectedMysqlBin = [System.IO.Path]::GetFullPath(
        'C:\xampp\mysql\bin'
    ).TrimEnd('\')

    $expectedExecutables = @(
        'mysqld.exe',
        'mariadbd.exe'
    )

    $owners = @(
        Get-NetTCPConnection -LocalPort $expectedPort -State Listen |
            Select-Object -ExpandProperty OwningProcess -Unique
    )

    if ($owners.Count -ne 1) {
        throw 'Expected exactly one MySQL listener process.'
    }

    $listenerProcess = Get-CimInstance Win32_Process `
        -Filter "ProcessId = $($owners[0])"

    if ($null -eq $listenerProcess.ExecutablePath) {
        throw 'Listener executable path is unavailable.'
    }

    $listenerPath = [System.IO.Path]::GetFullPath(
        $listenerProcess.ExecutablePath
    )

    $listenerRoot = [System.IO.Path]::GetDirectoryName(
        $listenerPath
    )

    $listenerName = [System.IO.Path]::GetFileName(
        $listenerPath
    )

    $rootMatches = [string]::Equals(
        $listenerRoot.TrimEnd('\'),
        $expectedMysqlBin,
        [System.StringComparison]::OrdinalIgnoreCase
    )

    $executableMatches = $expectedExecutables -contains $listenerName

    if ((-not $rootMatches) -or (-not $executableMatches)) {
        throw 'Port 3306 is not owned by the expected XAMPP server binary.'
    }

    # 2. Verify that XAMPP PHP is available.
    $phpPath = 'C:\xampp\php\php.exe'

    if (-not (Test-Path -LiteralPath $phpPath -PathType Leaf)) {
        throw 'XAMPP PHP CLI is unavailable.'
    }

    # 3. Connect through the isolated QA application configuration.
    $phpSource = @'
<?php
ini_set('display_errors', '0');
ini_set('log_errors', '0');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$mysqli = null;

try {
    require 'C:/xampp/htdocs/HostelManagementsystem-test/hostel/includes/config.php';

    if (!isset($mysqli) || !($mysqli instanceof mysqli)) {
        throw new RuntimeException('QA connection unavailable.');
    }

    $result = $mysqli->query(
        'SELECT DATABASE(), CURRENT_USER(), @@port, @@basedir, @@version_comment'
    );

    $identity = $result->fetch_row();
    $result->free();

    $serverBase = rtrim(
        str_replace('/', '\\', (string) ($identity[3] ?? '')),
        '\\'
    );

    $expectedBase = 'C:\\xampp\\mysql';

    $isExpectedServer =
        (($identity[0] ?? null) === 'hostel_test')
        && (($identity[1] ?? null) === 'hostel_test_user@127.0.0.1')
        && ((int) ($identity[2] ?? 0) === 3306)
        && (strcasecmp($serverBase, $expectedBase) === 0)
        && (stripos((string) ($identity[4] ?? ''), 'mariadb') !== false);

    $mysqli->close();
    $mysqli = null;

    if (!$isExpectedServer) {
        throw new RuntimeException('Server identity mismatch.');
    }

    echo "Diagnostic passed: expected QA connection observed. This does not authorize schema import.\n";

} catch (Throwable $exception) {
    if ($mysqli instanceof mysqli) {
        $mysqli->close();
    }

    fwrite(
        STDERR,
        "Database identity preflight failed; details redacted. No schema changes made.\n"
    );

    exit(1);
}
'@

    # 4. Run the read-only PHP identity check.
    $phpSource | & $phpPath

    if ($LASTEXITCODE -ne 0) {
        throw 'Database identity preflight failed.'
    }

}
catch {
    [Console]::Error.WriteLine(
        'Preflight failed; verify the XAMPP MariaDB listener and QA target. No schema changes made.'
    )

    exit 1
}