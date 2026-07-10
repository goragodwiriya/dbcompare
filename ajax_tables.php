<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
Auth::requireLogin();

header('Content-Type: application/json; charset=utf-8');

$db = trim((string) ($_GET['db'] ?? ''));
if (!is_safe_identifier($db) || !Database::databaseExists($db)) {
    http_response_code(400);
    echo json_encode(['error' => 'invalid database']);
    exit;
}

echo json_encode(SchemaComparer::listTables(Database::connection(), $db));
