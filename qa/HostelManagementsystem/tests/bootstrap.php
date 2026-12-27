<?php
declare(strict_types=1);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

require_once __DIR__ . '/integration/fixture_cleanup.php';

$requestedTestFiles = array_values(array_filter(
    $_SERVER['argv'] ?? [],
    static function ($argument): bool {
        if (!is_string($argument)) {
            return false;
        }

        $normalized = str_replace('\\', '/', $argument);
        return str_contains($normalized, '/tests/unit/')
            || str_contains($normalized, '/tests/integration/');
    }
));
$unitSuiteSelected = false;
$arguments = $_SERVER['argv'] ?? [];
foreach ($arguments as $index => $argument) {
    if ($argument === '--testsuite' && ($arguments[$index + 1] ?? null) === 'qa-unit') {
        $unitSuiteSelected = true;
        break;
    }
    if ($argument === '--testsuite=qa-unit') {
        $unitSuiteSelected = true;
        break;
    }
}
$unitOnlyRun = $unitSuiteSelected || ($requestedTestFiles !== []
    && count(array_filter(
        $requestedTestFiles,
        static fn (string $file): bool => str_contains(str_replace('\\', '/', $file), '/tests/integration/')
    )) === 0);

if (!$unitOnlyRun) {
    try {
        require 'C:/xampp/htdocs/HostelManagementsystem-test/hostel/includes/config.php';
        if (!isset($mysqli) || !($mysqli instanceof mysqli)) {
            throw new RuntimeException('QA connection was not initialized.');
        }

        $result = $mysqli->query('SELECT DATABASE(), CURRENT_USER()');
        $identity = $result->fetch_row();
        $result->free();

        if (($identity[0] ?? null) !== 'hostel_test'
            || ($identity[1] ?? null) !== 'hostel_test_user@127.0.0.1') {
            throw new RuntimeException('QA database identity did not match the isolated test target.');
        }

        $mysqli->close();
    } catch (Throwable $exception) {
        if (isset($mysqli) && $mysqli instanceof mysqli) {
            $mysqli->close();
        }
        throw new RuntimeException('QA database preflight failed; connection details are redacted.');
    }
}
