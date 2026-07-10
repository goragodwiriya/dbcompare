<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
Auth::requireLogin();

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'method not allowed']);
    exit;
}

$payload = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($payload)) {
    http_response_code(400);
    echo json_encode(['error' => 'invalid payload']);
    exit;
}

$token = (string) ($payload['csrf_token'] ?? '');
if (empty($_SESSION['csrf_token']) || !is_string($token) || !hash_equals($_SESSION['csrf_token'], $token)) {
    http_response_code(403);
    echo json_encode(['error' => 'คำขอไม่ถูกต้อง (CSRF token mismatch) กรุณารีเฟรชหน้าแล้วลองใหม่']);
    exit;
}

$items = $payload['items'] ?? null;
if (!is_array($items) || empty($items)) {
    http_response_code(400);
    echo json_encode(['error' => 'ไม่มีรายการที่จะรัน']);
    exit;
}
if (count($items) > 500) {
    http_response_code(400);
    echo json_encode(['error' => 'เลือกรายการมากเกินไปในครั้งเดียว']);
    exit;
}

$results = [];
foreach ($items as $item) {
    $id = is_string($item['id'] ?? null) ? $item['id'] : '';
    $database = trim((string) ($item['database'] ?? ''));
    $statements = is_array($item['statements'] ?? null) ? $item['statements'] : [];

    $ran = [];
    $error = null;

    if (!is_safe_identifier($database) || !Database::databaseExists($database)) {
        $error = 'ไม่พบฐานข้อมูลปลายทางที่ระบุ';
    } elseif (empty($statements)) {
        $error = 'ไม่มีคำสั่ง SQL ให้รัน';
    } else {
        foreach ($statements as $sql) {
            $sql = trim((string) $sql);
            if ($sql === '') {
                continue;
            }
            if ($sql[-1] !== ';') {
                $sql .= ';';
            }

            $bare = rtrim($sql, ';');
            if (substr_count($bare, ';') > 0) {
                $error = 'อนุญาตให้รันได้ครั้งละ 1 คำสั่งเท่านั้น (ตรวจพบเครื่องหมาย ; เกินมา)';
                AuditLog::write('apply_sql', $database, $sql, 'blocked_multi_statement');
                break;
            }
            if (!SqlBuilder::isStatementAllowed($sql)) {
                $error = 'คำสั่งนี้ไม่อยู่ในประเภทที่อนุญาต';
                AuditLog::write('apply_sql', $database, $sql, 'blocked_disallowed');
                break;
            }

            try {
                Database::useDatabase($database);
                Database::connection()->exec($sql);
                AuditLog::write('apply_sql', $database, $sql, 'success');
                $ran[] = $sql;
            } catch (Throwable $e) {
                $error = $e->getMessage();
                AuditLog::write('apply_sql', $database, $sql . ' | error=' . $e->getMessage(), 'failed');
                break;
            }
        }
    }

    $results[] = [
        'id'      => $id,
        'success' => $error === null,
        'error'   => $error,
        'ran'     => $ran,
    ];
}

echo json_encode(['results' => $results]);
