<?php
declare(strict_types=1);

function h(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES, 'UTF-8');
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . h(csrf_token()) . '">';
}

function csrf_check(): void
{
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token)) {
        http_response_code(403);
        die('คำขอไม่ถูกต้อง (CSRF token mismatch) กรุณาย้อนกลับและลองใหม่');
    }
}

function flash_set(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function flash_get_all(): array
{
    $flashes = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $flashes;
}

function redirect(string $path): never
{
    header('Location: ' . $path);
    exit;
}

/**
 * ตรวจสอบว่าเป็นชื่อ identifier (database/table/column) ของ MySQL ที่ปลอดภัยหรือไม่
 * ใช้ตรวจสอบก่อนนำไป quote ด้วย backtick เสมอ
 */
function is_safe_identifier(string $name): bool
{
    return (bool) preg_match('/^[A-Za-z0-9_$]+$/', $name) && strlen($name) <= 64;
}

/**
 * Quote ชื่อ identifier ด้วย backtick อย่างปลอดภัย โยน exception หากชื่อไม่ผ่านการตรวจสอบ
 */
function quote_ident(string $name): string
{
    if (!is_safe_identifier($name)) {
        throw new InvalidArgumentException("Identifier ไม่ปลอดภัยหรือไม่ถูกต้อง: {$name}");
    }
    return '`' . $name . '`';
}
