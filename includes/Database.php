<?php
declare(strict_types=1);

/**
 * Wrapper รอบ PDO สำหรับเชื่อมต่อ MySQL server เดียวแล้วสลับฐานข้อมูลด้วย USE
 * ไม่มี username/password ของ MySQL เก็บอยู่ใน config — ใช้ค่าที่ผู้ใช้ login ไว้ในเซสชันเสมอ
 * (ดู Auth::attempt ที่ทดลองเชื่อมต่อจริงตอน login แล้วเก็บ credential ไว้ใน session)
 */
final class Database
{
    private static ?PDO $pdo = null;

    private static function dsn(): string
    {
        $cfg = config('db');
        return sprintf('mysql:host=%s;port=%d;charset=%s', $cfg['host'], $cfg['port'], $cfg['charset']);
    }

    /** เชื่อมต่อด้วย credential ที่ระบุตรง ๆ — ใช้ตอน login เพื่อทดสอบว่า username/password ถูกต้องจริงหรือไม่ */
    public static function connectWith(string $username, string $password): PDO
    {
        return new PDO(self::dsn(), $username, $password, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    }

    public static function connection(): PDO
    {
        if (self::$pdo === null) {
            if (empty($_SESSION['db_user'])) {
                throw new RuntimeException('ยังไม่ได้เข้าสู่ระบบ');
            }
            self::$pdo = self::connectWith($_SESSION['db_user'], $_SESSION['db_pass'] ?? '');
        }
        return self::$pdo;
    }

    /** เลือกฐานข้อมูลปัจจุบันด้วย USE (ชื่อผ่านการตรวจสอบด้วย is_safe_identifier แล้วเท่านั้น) */
    public static function useDatabase(string $database): void
    {
        if (!is_safe_identifier($database)) {
            throw new InvalidArgumentException('ชื่อฐานข้อมูลไม่ถูกต้อง');
        }
        self::connection()->exec('USE ' . quote_ident($database));
    }

    /** รายชื่อฐานข้อมูลทั้งหมดบนเซิร์ฟเวอร์ (ยกเว้นฐานข้อมูลระบบที่ตั้งค่าให้ซ่อน) */
    public static function listDatabases(): array
    {
        $hidden = config('db')['hidden_databases'] ?? [];
        $stmt = self::connection()->query('SHOW DATABASES');
        $all = $stmt->fetchAll(PDO::FETCH_COLUMN);
        return array_values(array_diff($all, $hidden));
    }

    public static function databaseExists(string $database): bool
    {
        return in_array($database, self::listDatabases(), true);
    }
}
