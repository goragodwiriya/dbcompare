<?php
declare(strict_types=1);

final class Auth
{
    public static function check(): bool
    {
        return !empty($_SESSION['user']);
    }

    public static function requireLogin(): void
    {
        if (!self::check()) {
            redirect('login.php');
        }
    }

    public static function username(): ?string
    {
        return $_SESSION['user'] ?? null;
    }

    /** จำนวนครั้งที่พยายามล็อกอินผิดในช่วงเวลาปัจจุบัน */
    private static function attemptsFile(): string
    {
        return __DIR__ . '/../logs/login_attempts.json';
    }

    private static function loadAttempts(): array
    {
        $file = self::attemptsFile();
        if (!is_file($file)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($file), true);
        return is_array($data) ? $data : [];
    }

    private static function saveAttempts(array $data): void
    {
        file_put_contents(self::attemptsFile(), json_encode($data), LOCK_EX);
    }

    private static function clientKey(): string
    {
        return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    }

    public static function isLockedOut(): bool
    {
        $cfg = config('auth');
        $attempts = self::loadAttempts();
        $key = self::clientKey();
        if (!isset($attempts[$key])) {
            return false;
        }
        [$count, $lastTime] = $attempts[$key];
        if ($count >= (int) $cfg['max_attempts'] && (time() - $lastTime) < (int) $cfg['lockout_seconds']) {
            return true;
        }
        return false;
    }

    public static function secondsUntilUnlock(): int
    {
        $cfg = config('auth');
        $attempts = self::loadAttempts();
        $key = self::clientKey();
        if (!isset($attempts[$key])) {
            return 0;
        }
        [, $lastTime] = $attempts[$key];
        $remaining = (int) $cfg['lockout_seconds'] - (time() - $lastTime);
        return max(0, $remaining);
    }

    private static function recordFailure(): void
    {
        $attempts = self::loadAttempts();
        $key = self::clientKey();
        $count = isset($attempts[$key]) ? $attempts[$key][0] + 1 : 1;
        $attempts[$key] = [$count, time()];
        self::saveAttempts($attempts);
    }

    private static function clearFailures(): void
    {
        $attempts = self::loadAttempts();
        unset($attempts[self::clientKey()]);
        self::saveAttempts($attempts);
    }

    /**
     * ยืนยันตัวตนด้วยการทดลองเชื่อมต่อ MySQL จริงด้วย username/password ที่กรอกมา
     * ไม่มีการเก็บ credential ไว้ใน config — ถ้าเชื่อมต่อสำเร็จถือว่า login ผ่าน แล้วเก็บค่าไว้ใน session
     * เพื่อใช้เชื่อมต่อจริงตลอด session นี้ (ดู Database::connection)
     */
    public static function attempt(string $username, string $password): bool
    {
        try {
            Database::connectWith($username, $password);
        } catch (Throwable $e) {
            self::recordFailure();
            AuditLog::write('login', null, "ความพยายามเข้าสู่ระบบล้มเหลวสำหรับ DB user '{$username}'", 'failed');
            return false;
        }

        self::clearFailures();
        session_regenerate_id(true);
        $_SESSION['user'] = $username;
        $_SESSION['db_user'] = $username;
        $_SESSION['db_pass'] = $password;
        AuditLog::write('login', null, "DB user '{$username}' เข้าสู่ระบบสำเร็จ", 'success');
        return true;
    }

    public static function logout(): void
    {
        $user = self::username();
        if ($user !== null) {
            AuditLog::write('logout', null, "ผู้ใช้ '{$user}' ออกจากระบบ", 'success');
        }
        $_SESSION = [];
        session_destroy();
    }
}
