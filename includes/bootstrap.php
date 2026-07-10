<?php
declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0'); // ไม่แสดง error รายละเอียดต่อผู้ใช้ (ป้องกันข้อมูลรั่วไหล)

$GLOBALS['__config'] = require __DIR__ . '/../config/config.php';

/** เข้าถึงค่า config แบบ dot-notation เช่น config('db.host') หรือ config('db') */
function config(string $key = null)
{
    $cfg = $GLOBALS['__config'];
    if ($key === null) {
        return $cfg;
    }
    $parts = explode('.', $key);
    $value = $cfg;
    foreach ($parts as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) {
            return null;
        }
        $value = $value[$part];
    }
    return $value;
}

$__lifetime = (int) (config('session_lifetime') ?? 1800);
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'secure'   => !empty($_SERVER['HTTPS']),
    'httponly' => true,
    'samesite' => 'Lax',
]);
ini_set('session.gc_maxlifetime', (string) $__lifetime);
session_start();

// หมดเวลาใช้งานอัตโนมัติหากไม่มีการใช้งานเกินระยะเวลาที่กำหนด
if (!empty($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > $__lifetime) {
    $_SESSION = [];
    session_destroy();
    session_start();
}
$_SESSION['last_activity'] = time();

require __DIR__ . '/helpers.php';
require __DIR__ . '/Database.php';
require __DIR__ . '/Auth.php';
require __DIR__ . '/AuditLog.php';
require __DIR__ . '/SchemaComparer.php';
require __DIR__ . '/SqlBuilder.php';
require __DIR__ . '/DataConverter.php';

date_default_timezone_set('Asia/Bangkok');
