<?php
declare(strict_types=1);

/**
 * เครื่องมือแปลง/ย้ายข้อมูลระหว่างตาราง (อาจต่างฐานข้อมูลบนเซิร์ฟเวอร์เดียวกัน)
 * ทำงานด้วย INSERT ... SELECT ฝั่งเดียวใน MySQL (ไม่ดึงข้อมูลผ่าน PHP ทีละแถว)
 * เพื่อความเร็วและลดความเสี่ยงข้อมูลไม่ครบจาก timeout ของ PHP
 */
final class DataConverter
{
    private const FORBIDDEN_EXPR_KEYWORDS = [
        ';', '--', '/*', 'DROP ', 'DELETE ', 'UPDATE ', 'INSERT ', 'ALTER ', 'GRANT ', 'REVOKE ',
        'INTO OUTFILE', 'INTO DUMPFILE', 'LOAD_FILE', 'CREATE ', 'TRUNCATE ',
    ];

    public static function listColumns(PDO $pdo, string $db, string $table): array
    {
        return array_keys(SchemaComparer::getColumns($pdo, $db, $table));
    }

    private const FORBIDDEN_STATEMENT_KEYWORDS = [
        '--', '/*', 'DROP ', 'DELETE ', 'UPDATE ', 'ALTER ', 'GRANT ', 'REVOKE ',
        'INTO OUTFILE', 'INTO DUMPFILE', 'LOAD_FILE', 'CREATE ', 'TRUNCATE ', 'SET ',
    ];

    public static function isExprSafe(string $expr): bool
    {
        $upper = strtoupper($expr);
        foreach (self::FORBIDDEN_EXPR_KEYWORDS as $bad) {
            if (str_contains($upper, strtoupper($bad))) {
                return false;
            }
        }
        return trim($expr) !== '';
    }

    /** ตรวจสอบคำสั่ง INSERT ... SELECT ที่ผู้ใช้อาจแก้ไขเองก่อน execute ว่าเป็นคำสั่งเดี่ยวและไม่มีคำสั่งอันตรายแฝง */
    public static function isInsertSelectSafe(string $sql): bool
    {
        $sql = trim($sql);
        if ($sql === '' || !preg_match('/^INSERT\s+INTO\s/i', $sql)) {
            return false;
        }
        if (!preg_match('/\sSELECT\s/i', $sql)) {
            return false;
        }
        $bare = rtrim($sql, ';');
        if (substr_count($bare, ';') > 0) {
            return false; // ไม่อนุญาตหลายคำสั่งใน 1 การ execute
        }
        $upper = strtoupper($sql);
        foreach (self::FORBIDDEN_STATEMENT_KEYWORDS as $bad) {
            if (str_contains($upper, strtoupper($bad))) {
                return false;
            }
        }
        return true;
    }

    /**
     * $mapping: [ target_column => ['type' => 'column'|'null'|'expr', 'value' => string] ]
     * คืนค่า SELECT-list fragment สำหรับแต่ละคอลัมน์ พร้อมตรวจสอบความปลอดภัยของ identifier/expression
     */
    private static function buildSelectExpr(array $rule, array $sourceColumns): string
    {
        $type = $rule['type'] ?? 'null';
        $value = trim((string) ($rule['value'] ?? ''));

        if ($type === 'column') {
            if (!in_array($value, $sourceColumns, true)) {
                throw new InvalidArgumentException("คอลัมน์ต้นทาง '{$value}' ไม่มีอยู่จริง");
            }
            return 's.' . quote_ident($value);
        }

        if ($type === 'expr') {
            if (!self::isExprSafe($value)) {
                throw new InvalidArgumentException("นิพจน์ไม่ปลอดภัยหรือว่างเปล่า: {$value}");
            }
            return $value;
        }

        return 'NULL';
    }

    /**
     * สร้างคำสั่ง INSERT ... SELECT แบบเต็ม (ยังไม่ execute) เพื่อให้ผู้ใช้ตรวจสอบ/แก้ไขก่อนยืนยัน
     */
    public static function buildInsertSelectSql(
        string $sourceDb,
        string $sourceTable,
        string $targetDb,
        string $targetTable,
        array $mapping,
        string $where
    ): string {
        if (!is_safe_identifier($sourceDb) || !is_safe_identifier($sourceTable)
            || !is_safe_identifier($targetDb) || !is_safe_identifier($targetTable)) {
            throw new InvalidArgumentException('ชื่อฐานข้อมูล/ตารางไม่ถูกต้อง');
        }

        $pdo = Database::connection();
        $sourceColumns = self::listColumns($pdo, $sourceDb, $sourceTable);
        $targetColumns = self::listColumns($pdo, $targetDb, $targetTable);

        $targetColsSql = [];
        $selectExprs = [];
        foreach ($mapping as $targetCol => $rule) {
            if (!in_array($targetCol, $targetColumns, true)) {
                throw new InvalidArgumentException("คอลัมน์ปลายทาง '{$targetCol}' ไม่มีอยู่จริง");
            }
            if (($rule['type'] ?? 'null') === 'skip') {
                continue;
            }
            $targetColsSql[] = quote_ident($targetCol);
            $selectExprs[] = self::buildSelectExpr($rule, $sourceColumns) . ' AS ' . quote_ident($targetCol);
        }

        if (empty($targetColsSql)) {
            throw new InvalidArgumentException('ต้อง map อย่างน้อย 1 คอลัมน์');
        }

        $sql = 'INSERT INTO ' . quote_ident($targetDb) . '.' . quote_ident($targetTable)
            . ' (' . implode(', ', $targetColsSql) . ")\n"
            . 'SELECT ' . implode(', ', $selectExprs) . "\n"
            . 'FROM ' . quote_ident($sourceDb) . '.' . quote_ident($sourceTable) . ' AS s';

        $where = trim($where);
        if ($where !== '') {
            if (!self::isExprSafe($where)) {
                throw new InvalidArgumentException('เงื่อนไข WHERE มีคำสั่งที่ไม่อนุญาต');
            }
            $sql .= "\nWHERE " . $where;
        }

        return $sql . ';';
    }

    public static function previewCount(string $sourceDb, string $sourceTable, string $where): int
    {
        $pdo = Database::connection();
        $sql = 'SELECT COUNT(*) FROM ' . quote_ident($sourceDb) . '.' . quote_ident($sourceTable) . ' AS s';
        $where = trim($where);
        if ($where !== '') {
            if (!self::isExprSafe($where)) {
                throw new InvalidArgumentException('เงื่อนไข WHERE มีคำสั่งที่ไม่อนุญาต');
            }
            $sql .= ' WHERE ' . $where;
        }
        return (int) $pdo->query($sql)->fetchColumn();
    }

    public static function previewSample(
        string $sourceDb,
        string $sourceTable,
        array $mapping,
        string $where,
        int $limit = 10
    ): array {
        $pdo = Database::connection();
        $sourceColumns = self::listColumns($pdo, $sourceDb, $sourceTable);

        $selectExprs = [];
        foreach ($mapping as $targetCol => $rule) {
            if (($rule['type'] ?? 'null') === 'skip') {
                continue;
            }
            $selectExprs[] = self::buildSelectExpr($rule, $sourceColumns) . ' AS ' . quote_ident($targetCol);
        }
        if (empty($selectExprs)) {
            return [];
        }

        $sql = 'SELECT ' . implode(', ', $selectExprs)
            . ' FROM ' . quote_ident($sourceDb) . '.' . quote_ident($sourceTable) . ' AS s';
        $where = trim($where);
        if ($where !== '') {
            if (!self::isExprSafe($where)) {
                throw new InvalidArgumentException('เงื่อนไข WHERE มีคำสั่งที่ไม่อนุญาต');
            }
            $sql .= ' WHERE ' . $where;
        }
        $limit = max(1, min(100, $limit));
        $sql .= ' LIMIT ' . $limit;

        return $pdo->query($sql)->fetchAll();
    }

    /**
     * รันคำสั่งจริง — ถ้า $truncateFirst = true จะ TRUNCATE ตารางปลายทางก่อน (ต้องผ่านการยืนยันข้อความจากผู้ใช้มาก่อนแล้ว)
     */
    public static function execute(string $insertSelectSql, ?string $targetDb, ?string $targetTable, bool $truncateFirst): array
    {
        $pdo = Database::connection();
        set_time_limit(0);

        if ($truncateFirst) {
            if (!is_safe_identifier((string) $targetDb) || !is_safe_identifier((string) $targetTable)) {
                throw new InvalidArgumentException('ชื่อฐานข้อมูล/ตารางไม่ถูกต้องสำหรับ TRUNCATE');
            }
            $pdo->exec('TRUNCATE TABLE ' . quote_ident($targetDb) . '.' . quote_ident($targetTable));
        }

        $affected = $pdo->exec($insertSelectSql);

        return ['affected' => $affected === false ? 0 : $affected];
    }
}
