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
echo "=== Sample Employee ===\n";
$emp = $pdo->query('SELECT payload FROM employees LIMIT 1')->fetchColumn();
echo json_encode(json_decode($emp, true), JSON_PRETTY_PRINT)."\n\n";

echo "=== Sample Attendance ===\n";
$att = $pdo->query('SELECT payload FROM staff_attendance LIMIT 1')->fetchColumn();
echo json_encode(json_decode($att, true), JSON_PRETTY_PRINT)."\n\n";

echo "=== Sample Role ===\n";
$role = $pdo->query('SELECT payload FROM roles LIMIT 1')->fetchColumn();
echo json_encode(json_decode($role, true), JSON_PRETTY_PRINT)."\n\n";
