<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Forbidden: CLI execution only.\n");
}

require __DIR__.'/vendor/autoload.php';
Dotenv\Dotenv::createImmutable(__DIR__)->safeLoad();

$host = $_ENV['DB_HOST'] ?? getenv('DB_HOST') ?: '127.0.0.1';
$port = $_ENV['DB_PORT'] ?? getenv('DB_PORT') ?: '3306';
$db = $_ENV['DB_DATABASE'] ?? getenv('DB_DATABASE') ?: '';
$user = $_ENV['DB_USERNAME'] ?? getenv('DB_USERNAME') ?: '';
$pass = $_ENV['DB_PASSWORD'] ?? getenv('DB_PASSWORD') ?: '';
if ($db === '' || $user === '') {
    fwrite(STDERR, "Missing DB_DATABASE or DB_USERNAME in environment/.env\n");
    exit(1);
}

$pdo = new PDO("mysql:host={$host};port={$port};dbname={$db};charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
$tables = ['employees', 'roles', 'permissions', 'staff_attendance'];

foreach ($tables as $t) {
    echo "=== Table: $t ===\n";
    $cols = $pdo->query("DESCRIBE `$t`")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($cols as $c) {
        echo "{$c['Field']} | {$c['Type']} | {$c['Null']} | {$c['Key']}\n";
    }
    $count = $pdo->query("SELECT count(*) FROM `$t`")->fetchColumn();
    echo "Count: $count rows\n";
    if ($count > 0) {
        $sample = $pdo->query("SELECT * FROM `$t` LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        echo 'Sample ID: '.$sample['id']."\n";
        echo 'Sample payload: '.substr($sample['payload'], 0, 300)."...\n";
    }
    echo "\n";
}
