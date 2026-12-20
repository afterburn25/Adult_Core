<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/src/Support/Autoload.php';

use AdultCore\Design\DesignImageRetirement;

if (PHP_SAPI !== 'cli' || getenv('AC_TEST_DB_CONFIRM') !== 'YES_THIS_IS_A_DISPOSABLE_DATABASE') {
    throw new RuntimeException('Retirement interruption fixture requires a disposable database.');
}

[$script, $root, $operation, $phase, $asset] = array_pad($argv, 5, null);
$id = filter_var($asset, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (count($argv) !== 5 || !is_string($root) || !is_dir($root)
    || !in_array($operation, ['retire', 'restore'], true)
    || !in_array($phase, ['before', 'after'], true) || !is_int($id)) {
    throw new RuntimeException('Invalid retirement interruption fixture arguments.');
}

$host = getenv('AC_TEST_DB_HOST') ?: '127.0.0.1';
$port = (int) (getenv('AC_TEST_DB_PORT') ?: 3306);
$database = getenv('AC_TEST_DB_NAME');
$user = getenv('AC_TEST_DB_USER');
$password = getenv('AC_TEST_DB_PASSWORD');
if (!is_string($database) || !preg_match('/^[A-Za-z0-9_]{1,64}$/D', $database)
    || !is_string($user) || !is_string($password)) {
    throw new RuntimeException('Missing disposable database configuration.');
}

$pdo = new class(
    "mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4",
    $user,
    $password,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
) extends PDO {
    public bool $pauseAfterCommit = false;

    public function commit(): bool
    {
        if ($this->pauseAfterCommit && !parent::commit()) {
            throw new RuntimeException('Fixture commit failed.');
        }
        fwrite(STDOUT, "retirement-commit-boundary\n");
        fflush(STDOUT);
        // The parent keeps this pipe open until it terminates the worker.
        fgets(STDIN);
        throw new RuntimeException('Retirement fixture resumed without being terminated.');
    }
};

$pdo->pauseAfterCommit = $phase === 'after';
$retirement = new DesignImageRetirement($pdo, $root);
if ($operation === 'retire') {
    $retirement->retire($id);
} else {
    $retirement->restore($id, 1);
}
throw new RuntimeException('Retirement fixture did not reach the commit boundary.');
