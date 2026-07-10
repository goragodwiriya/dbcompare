<?php
declare(strict_types=1);

final class AuditLog
{
    private static function logFile(): string
    {
        return __DIR__ . '/../logs/audit.log';
    }

    public static function write(string $action, ?string $database, string $detail, string $status = 'success'): void
    {
        $line = sprintf(
            "[%s] user=%s ip=%s action=%s database=%s status=%s detail=%s\n",
            date('Y-m-d H:i:s'),
            Auth::username() ?? '-',
            $_SERVER['REMOTE_ADDR'] ?? '-',
            $action,
            $database ?? '-',
            $status,
            str_replace(["\r", "\n"], ' ', $detail)
        );
        file_put_contents(self::logFile(), $line, FILE_APPEND | LOCK_EX);
    }

    public static function tail(int $lines = 200): array
    {
        $file = self::logFile();
        if (!is_file($file)) {
            return [];
        }
        $all = file($file, FILE_IGNORE_NEW_LINES);
        if ($all === false) {
            return [];
        }
        return array_slice($all, -$lines);
    }
}
