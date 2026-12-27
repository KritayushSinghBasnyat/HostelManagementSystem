<?php
declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('log_errors', '0');

$mysqli = null;
$importStarted = false;

try {
    if (PHP_SAPI !== 'cli'
        || !function_exists('stream_isatty')
        || !stream_isatty(STDIN)
        || !stream_isatty(STDOUT)) {
        throw new RuntimeException('Interactive console required.');
    }

    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    require 'C:/xampp/htdocs/HostelManagementsystem-test/hostel/includes/config.php';
    if (!isset($mysqli) || !($mysqli instanceof mysqli)) {
        throw new RuntimeException('QA connection unavailable.');
    }

    $result = $mysqli->query('SELECT DATABASE(), CURRENT_USER(), @@port, @@basedir, @@version_comment');
    $identity = $result->fetch_row();
    $result->free();

    $serverBase = rtrim(str_replace('/', '\\', (string)($identity[3] ?? '')), '\\');
    $expectedBase = 'C:\\xampp\\mysql';
    $identityMatches = (($identity[0] ?? null) === 'hostel_test')
        && (($identity[1] ?? null) === 'hostel_test_user@127.0.0.1')
        && ((int)($identity[2] ?? 0) === 3306)
        && (strcasecmp($serverBase, $expectedBase) === 0)
        && (stripos((string)($identity[4] ?? ''), 'mariadb') !== false);
    if (!$identityMatches) {
        throw new RuntimeException('QA connection identity mismatch.');
    }

    $schemaPath = __DIR__ . '/hostel-tables.sql';
    $expectedSchemaHash = 'f22200a118573387b0dbc5b60a7dfc8cc91b52b73bcf2c26bcd36daf994839b3';
    $schemaSql = file_get_contents($schemaPath);
    if (!is_string($schemaSql)) {
        throw new RuntimeException('Schema file unavailable.');
    }
    $actualSchemaHash = hash('sha256', $schemaSql);
    if (!hash_equals($expectedSchemaHash, $actualSchemaHash)) {
        throw new RuntimeException('Schema file differs from the reviewed import payload.');
    }

    $useCount = preg_match_all('/^\s*USE\s+`?([A-Za-z0-9_]+)`?\s*;/mi', $schemaSql, $useMatches);
    $allUseCount = preg_match_all('/^\s*USE\b/mi', $schemaSql);
    if ($useCount !== 1
        || $allUseCount !== 1
        || strtolower($useMatches[1][0] ?? '') !== 'hostel_test'
        || preg_match('/^\s*(?:CREATE|DROP)\s+(?:DATABASE|SCHEMA)\b/im', $schemaSql) === 1) {
        throw new RuntimeException('Schema target guard failed.');
    }

    fwrite(STDOUT, "Connection reports MariaDB at C:/xampp/mysql, port 3306, database hostel_test, and the QA account.\n");
    fwrite(STDOUT, "The earlier listener check cannot prove this connection reached that exact process.\n");
    fwrite(STDOUT, "Immediately verify the active XAMPP MariaDB listener and this connected server before proceeding.\n");
    fwrite(STDOUT, "This import drops and recreates QA tables. Type exactly IMPORT hostel_test after verification to continue: ");
    $confirmation = fgets(STDIN);
    if (!is_string($confirmation) || trim($confirmation) !== 'IMPORT hostel_test') {
        throw new RuntimeException('Import was not confirmed.');
    }

    $importStarted = true;
    $mysqli->multi_query($schemaSql);
    do {
        $result = $mysqli->store_result();
        if ($result instanceof mysqli_result) {
            $result->free();
        }

        if (!$mysqli->more_results()) {
            break;
        }
        if (!$mysqli->next_result()) {
            throw new RuntimeException('Schema execution stopped.');
        }
    } while (true);

    $mysqli->close();
    $mysqli = null;
    fwrite(STDOUT, "QA schema import completed.\n");
} catch (Throwable $exception) {
    if ($mysqli instanceof mysqli) {
        $mysqli->close();
    }

    if ($importStarted) {
        fwrite(STDERR, "Schema import failed; it may be partially applied. Details redacted.\n");
    } else {
        fwrite(STDERR, "Pre-import verification failed or was declined. No schema statements were executed. Details redacted.\n");
    }
    exit(1);
}
