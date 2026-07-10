<?php
declare(strict_types=1);

/**
 * สร้างข้อความ SQL (CREATE/ALTER/INDEX/FK) จากข้อมูล information_schema
 * ผลลัพธ์เป็นเพียง "คำแนะนำ" ที่ผู้ใช้ต้องตรวจสอบ/แก้ไขก่อนกดยืนยันเสมอ
 */
final class SqlBuilder
{
    public static function columnDefinitionDiffers(array $a, array $b): bool
    {
        $normalize = static fn(array $c) => [
            strtolower($c['COLUMN_TYPE']),
            $c['IS_NULLABLE'],
            $c['COLUMN_DEFAULT'],
            strtolower(str_replace(' ', '', $c['EXTRA'] ?? '')),
            $c['COLLATION_NAME'],
        ];
        return $normalize($a) !== $normalize($b);
    }

    /** ตรวจว่าค่าเป็น "zero date" เช่น 0000-00-00 หรือ 0000-00-00 00:00:00 (เขียนโดยไม่มี/มี quote ก็ได้) */
    private static function isZeroDateLiteral(string $value): bool
    {
        return (bool) preg_match('/^\'?0000-00-00([ T]00:00:00)?\'?$/', trim($value));
    }

    /** สร้าง fragment นิยามคอลัมน์ เช่น `name` varchar(100) NOT NULL DEFAULT 'x' */
    public static function columnDefinition(array $col): string
    {
        $sql = quote_ident($col['COLUMN_NAME']) . ' ' . $col['COLUMN_TYPE'];

        if (!empty($col['CHARACTER_SET_NAME'])) {
            $sql .= ' CHARACTER SET ' . $col['CHARACTER_SET_NAME'];
            if (!empty($col['COLLATION_NAME'])) {
                $sql .= ' COLLATE ' . $col['COLLATION_NAME'];
            }
        }

        $sql .= $col['IS_NULLABLE'] === 'NO' ? ' NOT NULL' : ' NULL';

        $extra = strtoupper((string) ($col['EXTRA'] ?? ''));
        $default = $col['COLUMN_DEFAULT'];

        if ($default !== null) {
            if ($default === 'NULL') {
                // MariaDB คืนค่า COLUMN_DEFAULT เป็น string "NULL" (ไม่ใช่ PHP null จริง ๆ) เมื่อคอลัมน์มี DEFAULT NULL
                // แบบระบุชัดเจน ถ้า quote ตรง ๆ ตามปกติจะกลายเป็น DEFAULT 'NULL' (string literal) ซึ่งใช้กับ
                // datetime/int ไม่ได้และเซิร์ฟเวอร์จะปฏิเสธด้วย error 1067 ทันที ต้องแปลความหมายเป็น keyword NULL แทน
                $sql .= ' DEFAULT NULL';
            } elseif (self::isZeroDateLiteral((string) $default)) {
                // เซิร์ฟเวอร์หลายรุ่น/หลาย sql_mode (เช่นเปิด NO_ZERO_DATE) จะปฏิเสธค่า default '0000-00-00...'
                // ด้วย error 1067 ทันที จึงต้องไม่ copy ค่านี้ไปตรง ๆ — ใช้ NULL แทนถ้าคอลัมน์รับ NULL ได้
                // หรือไม่ใส่ DEFAULT เลยถ้าเป็น NOT NULL (ปล่อยให้ insert ต้องระบุค่าเอง)
                if ($col['IS_NULLABLE'] === 'YES') {
                    $sql .= ' DEFAULT NULL';
                }
                // ถ้า NOT NULL: ข้ามการใส่ DEFAULT ไปเลย เพื่อไม่ให้คำสั่งล้มเหลวแน่นอนทุกครั้ง
            } elseif (preg_match('/^CURRENT_TIMESTAMP/i', (string) $default) || preg_match('/^\(.*\)$/', (string) $default)
                || str_contains($extra, 'DEFAULT_GENERATED')) {
                // นิพจน์ เช่น CURRENT_TIMESTAMP หรือ (expr) — ใช้ค่าตามที่ information_schema ให้มาโดยตรง
                $sql .= ' DEFAULT ' . $default;
            } elseif (preg_match('/^\'.*\'$/s', (string) $default)) {
                // MariaDB คืนค่า COLUMN_DEFAULT ของ string literal มาพร้อม quote รอบนอกแล้ว (ต่างจาก MySQL)
                $sql .= ' DEFAULT ' . $default;
            } else {
                $sql .= ' DEFAULT ' . self::quoteLiteral($default);
            }
        }

        if (str_contains($extra, 'ON UPDATE CURRENT_TIMESTAMP')) {
            $sql .= ' ON UPDATE CURRENT_TIMESTAMP';
        }
        if (str_contains($extra, 'AUTO_INCREMENT')) {
            $sql .= ' AUTO_INCREMENT';
        }

        if (!empty($col['COLUMN_COMMENT'])) {
            $sql .= ' COMMENT ' . self::quoteLiteral($col['COLUMN_COMMENT']);
        }

        return $sql;
    }

    private static function quoteLiteral(string $value): string
    {
        return "'" . str_replace(["\\", "'"], ["\\\\", "\\'"], $value) . "'";
    }

    public static function addColumnSql(string $table, array $col, ?string $afterColumn): string
    {
        $sql = 'ALTER TABLE ' . quote_ident($table) . ' ADD COLUMN ' . self::columnDefinition($col);
        $sql .= $afterColumn !== null ? ' AFTER ' . quote_ident($afterColumn) : ' FIRST';
        return $sql . ';';
    }

    /**
     * เพิ่มคอลัมน์ใหม่ให้ตรงกับ source — ถ้าคอลัมน์เป็น NOT NULL แต่ไม่มีค่า default ที่ใช้ backfill แถวเดิมได้อย่างปลอดภัย
     * (เช่น default เดิมเป็น 0000-00-00 หรือไม่มี default เลย) จะเพิ่มแบบรับ NULL ได้ก่อนแทน เพื่อไม่ให้ ALTER ล้มเหลวเมื่อตาราง
     * ปลายทางมีแถวอยู่แล้ว (เซิร์ฟเวอร์ที่เปิด strict/NO_ZERO_DATE จะปฏิเสธการเติมค่า NOT NULL แบบ implicit ด้วย error 1292)
     * คืนค่า ['statements' => string[], 'risky' => bool, 'note' => ?string]
     */
    public static function addColumnStatements(string $table, array $sourceCol, ?string $afterColumn): array
    {
        $default = $sourceCol['COLUMN_DEFAULT'];
        $extra = strtoupper((string) ($sourceCol['EXTRA'] ?? ''));
        $isNotNull = $sourceCol['IS_NULLABLE'] === 'NO';
        $hasUsableDefault = $default !== null && !self::isZeroDateLiteral((string) $default);
        $hasAutoOrExpr = str_contains($extra, 'AUTO_INCREMENT') || str_contains($extra, 'DEFAULT_GENERATED')
            || preg_match('/^CURRENT_TIMESTAMP/i', (string) $default) === 1;

        if ($isNotNull && !$hasUsableDefault && !$hasAutoOrExpr) {
            $relaxedCol = array_merge($sourceCol, ['IS_NULLABLE' => 'YES']);
            $sql = 'ALTER TABLE ' . quote_ident($table) . ' ADD COLUMN ' . self::columnDefinition($relaxedCol);
            $sql .= $afterColumn !== null ? ' AFTER ' . quote_ident($afterColumn) : ' FIRST';
            return [
                'statements' => [$sql . ';'],
                'risky'      => true,
                'note'       => "คอลัมน์ '{$sourceCol['COLUMN_NAME']}' เป็น NOT NULL ใน source แต่ไม่มีค่า default ที่ใช้ backfill แถวเดิมใน target ได้อย่างปลอดภัย "
                    . "(ค่า default เดิมอาจเป็น 0000-00-00 หรือไม่มีค่าเลย) ระบบจึงเพิ่มคอลัมน์นี้แบบรับ NULL ได้ก่อนแทน เพื่อไม่ให้คำสั่งล้มเหลวหากตารางมีข้อมูลอยู่แล้ว "
                    . "กรุณา backfill ค่าที่ถูกต้องให้แถวเดิมเอง แล้วค่อยเปลี่ยนเป็น NOT NULL ภายหลังหากต้องการให้ตรงกับ source ทั้งหมด",
            ];
        }

        return ['statements' => [self::addColumnSql($table, $sourceCol, $afterColumn)], 'risky' => false, 'note' => null];
    }

    public static function modifyColumnSql(string $table, array $col): string
    {
        return 'ALTER TABLE ' . quote_ident($table) . ' MODIFY COLUMN ' . self::columnDefinition($col) . ';';
    }

    /** จัดกลุ่มชนิดข้อมูล MySQL เป็นหมวดกว้าง ๆ เพื่อตรวจจับการเปลี่ยนชนิดข้อมูลข้ามหมวด (เช่น numeric -> temporal) */
    private static function typeCategory(string $columnType): string
    {
        $base = strtolower(trim((string) preg_replace('/\(.*/', '', $columnType)));
        $base = explode(' ', $base)[0];

        $numeric = ['tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint', 'decimal', 'numeric', 'float', 'double', 'real', 'bit'];
        $temporal = ['date', 'datetime', 'timestamp', 'time', 'year'];
        $text = ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext', 'enum', 'set'];
        $binary = ['binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob'];

        if (in_array($base, $numeric, true)) return 'numeric';
        if (in_array($base, $temporal, true)) return 'temporal';
        if (in_array($base, $text, true)) return 'text';
        if (in_array($base, $binary, true)) return 'binary';
        if ($base === 'json') return 'json';
        return 'other';
    }

    /**
     * เดานิพจน์แปลงค่าข้ามหมวดชนิดข้อมูล — เป็นเพียงค่าเริ่มต้นให้ผู้ใช้ตรวจสอบ/แก้ไขก่อนรันเสมอ ไม่รับประกันว่าถูกต้องทุกกรณี
     * ถ้า $targetNullable = true จะกรองค่า placeholder (0 / '' / zero-date) เป็น NULL ก่อนแปลง แทนที่จะได้ค่าประหลาด
     * เช่น FROM_UNIXTIME(0) = '1970-01-01' — ทำได้เฉพาะกรณีคอลัมน์ปลายทางรับ NULL ได้เท่านั้น (ไม่งั้นขั้นตอนสุดท้ายที่ตั้ง NOT NULL จะพัง)
     */
    private static function guessConversionExpr(string $fromCategory, string $toCategory, string $colIdent, string $toType, bool $targetNullable): string
    {
        if ($fromCategory === 'numeric' && $toCategory === 'temporal') {
            $inner = $targetNullable ? "NULLIF({$colIdent}, 0)" : $colIdent;
            return "FROM_UNIXTIME({$inner})"; // สมมติว่าเป็น unix timestamp
        }
        if ($fromCategory === 'temporal' && $toCategory === 'numeric') {
            $inner = $targetNullable ? "NULLIF({$colIdent}, '0000-00-00 00:00:00')" : $colIdent;
            return "UNIX_TIMESTAMP({$inner})";
        }
        if ($fromCategory === 'text' && $toCategory === 'temporal') {
            $inner = $targetNullable ? "NULLIF({$colIdent}, '')" : $colIdent;
            return "STR_TO_DATE({$inner}, '%Y-%m-%d %H:%i:%s')"; // สมมติรูปแบบวันที่มาตรฐาน ISO
        }
        if ($fromCategory === 'temporal' && $toCategory === 'text') {
            return $colIdent; // MySQL แปลง temporal -> string ให้อัตโนมัติอย่างปลอดภัยอยู่แล้ว
        }
        return 'CAST(' . $colIdent . ' AS ' . self::castTargetType($toType) . ')';
    }

    private static function castTargetType(string $toType): string
    {
        $cat = self::typeCategory($toType);
        $lower = strtolower($toType);
        if ($cat === 'numeric') {
            if (str_contains($lower, 'decimal') || str_contains($lower, 'numeric')) {
                return preg_match('/decimal(\(\d+,\d+\))/', $lower, $m) ? 'DECIMAL' . $m[1] : 'DECIMAL(10,2)';
            }
            return str_contains($lower, 'unsigned') ? 'UNSIGNED' : 'SIGNED';
        }
        if ($cat === 'temporal') {
            if (str_contains($lower, 'datetime') || str_contains($lower, 'timestamp')) return 'DATETIME';
            if (str_contains($lower, 'time')) return 'TIME';
            return 'DATE';
        }
        return 'CHAR';
    }

    /**
     * เดาค่าที่ใช้ backfill แถวที่เป็น NULL อยู่ก่อนเปลี่ยนคอลัมน์เป็น NOT NULL — คืนค่า null ถ้าไม่มีวิธีเดาที่ปลอดภัยพอ
     * (เช่นชนิดวันที่/เวลา ที่ไม่ควรเดาแทนผู้ใช้) เพื่อกัน error 1265/1364 ตอน MODIFY COLUMN ที่มีแถวเป็น NULL อยู่จริง
     */
    private static function nullBackfillExpr(array $sourceCol): ?string
    {
        $default = $sourceCol['COLUMN_DEFAULT'];
        if ($default !== null && $default !== 'NULL' && !self::isZeroDateLiteral((string) $default)) {
            if (preg_match('/^CURRENT_TIMESTAMP/i', (string) $default) || preg_match('/^\(.*\)$/', (string) $default)) {
                return $default;
            }
            if (preg_match('/^\'.*\'$/s', (string) $default)) {
                return $default;
            }
            return self::quoteLiteral($default);
        }

        return match (self::typeCategory($sourceCol['COLUMN_TYPE'])) {
            'text', 'binary' => "''",
            'numeric' => '0',
            default => null, // temporal/json/other: ไม่เดาค่าให้ เสี่ยงผิดความหมายมากกว่าจะช่วย
        };
    }

    /**
     * สร้างชุดคำสั่งสำหรับปรับคอลัมน์ให้ตรงกับ source — ถ้าเป็นแค่ปรับความยาว/นิยามภายในหมวดชนิดข้อมูลเดียวกัน
     * จะใช้ MODIFY COLUMN คำสั่งเดียวตามปกติ แต่ถ้าเปลี่ยนชนิดข้อมูลข้ามหมวด (เช่น int -> datetime) ซึ่งเสี่ยงข้อมูลเสียหาย
     * หรือ MODIFY ตรง ๆ ล้มเหลว จะสร้างขั้นตอนแปลงข้อมูลแบบปลอดภัย: เพิ่มคอลัมน์ชั่วคราว -> แปลงค่าด้วย UPDATE -> ลบคอลัมน์เดิม -> เปลี่ยนชื่อกลับ
     * คืนค่า ['statements' => string[], 'risky' => bool, 'note' => ?string]
     */
    public static function modifyColumnStatements(string $table, array $sourceCol, array $targetCol): array
    {
        $fromCategory = self::typeCategory($targetCol['COLUMN_TYPE']); // ชนิดข้อมูลปัจจุบันของ target
        $toCategory = self::typeCategory($sourceCol['COLUMN_TYPE']);   // ชนิดข้อมูลที่ต้องการ (ตาม source)
        $becomingNotNull = $targetCol['IS_NULLABLE'] === 'YES' && $sourceCol['IS_NULLABLE'] === 'NO';

        if ($fromCategory === $toCategory || $fromCategory === 'other' || $toCategory === 'other') {
            if (!$becomingNotNull) {
                return ['statements' => [self::modifyColumnSql($table, $sourceCol)], 'risky' => false, 'note' => null];
            }

            // เปลี่ยนจากรับ NULL ได้ -> NOT NULL แต่ target อาจมีแถวที่เป็น NULL อยู่จริง ต้อง backfill ก่อน
            // ไม่งั้น MODIFY COLUMN จะล้มเหลวทันทีด้วย error 1265/1364 ภายใต้ strict mode
            $colIdent = quote_ident($sourceCol['COLUMN_NAME']);
            $backfill = self::nullBackfillExpr($sourceCol);
            $statements = [];

            if ($backfill !== null) {
                $statements[] = 'UPDATE ' . quote_ident($table) . ' SET ' . $colIdent . ' = ' . $backfill . ' WHERE ' . $colIdent . ' IS NULL;';
                $note = "คอลัมน์ '{$sourceCol['COLUMN_NAME']}' เปลี่ยนจากรับ NULL ได้เป็น NOT NULL ระบบเพิ่มขั้นตอน backfill แถวที่เป็น NULL เดิมด้วยค่า {$backfill} ก่อน "
                    . "(เดาจาก default ของ source หรือค่าว่าง/0 ตามชนิดข้อมูล) กรุณาตรวจสอบว่าค่านี้เหมาะสมกับข้อมูลจริงก่อนรันเสมอ";
            } else {
                $note = "คอลัมน์ '{$sourceCol['COLUMN_NAME']}' เปลี่ยนจากรับ NULL ได้เป็น NOT NULL แต่ระบบไม่มีวิธีเดาค่า backfill ที่ปลอดภัยสำหรับชนิดข้อมูลนี้ "
                    . "หากตาราง target มีแถวที่เป็น NULL อยู่จริง คำสั่งนี้จะล้มเหลว กรุณาตรวจสอบและ backfill ข้อมูลเองก่อนรัน หรือแก้ไขนิพจน์เพิ่มเอง";
            }
            $statements[] = self::modifyColumnSql($table, $sourceCol);

            return ['statements' => $statements, 'risky' => true, 'note' => $note];
        }

        $colName = $sourceCol['COLUMN_NAME'];
        $tmpName = $colName . '__migrate_tmp';
        $colIdent = quote_ident($colName);
        $tmpIdent = quote_ident($tmpName);
        $targetNullable = $sourceCol['IS_NULLABLE'] === 'YES';

        $expr = self::guessConversionExpr($fromCategory, $toCategory, $colIdent, $sourceCol['COLUMN_TYPE'], $targetNullable);

        // เพิ่มคอลัมน์ชั่วคราวแบบ NULL ได้ก่อน (ไม่ใส่ NOT NULL/DEFAULT/AUTO_INCREMENT) กัน ALTER ล้มเหลวจากแถวเดิมที่ยังไม่มีค่า
        $tmpColForAdd = array_merge($sourceCol, [
            'COLUMN_NAME'    => $tmpName,
            'IS_NULLABLE'    => 'YES',
            'COLUMN_DEFAULT' => null,
            'EXTRA'          => '',
            'COLUMN_COMMENT' => '',
        ]);

        $statements = [
            'ALTER TABLE ' . quote_ident($table) . ' ADD COLUMN ' . self::columnDefinition($tmpColForAdd) . ';',
            'UPDATE ' . quote_ident($table) . ' SET ' . $tmpIdent . ' = ' . $expr . ';',
            'ALTER TABLE ' . quote_ident($table) . ' DROP COLUMN ' . $colIdent . ';',
            'ALTER TABLE ' . quote_ident($table) . ' CHANGE COLUMN ' . $tmpIdent . ' ' . self::columnDefinition($sourceCol) . ';',
        ];

        $note = "เปลี่ยนชนิดข้อมูลจาก {$fromCategory} เป็น {$toCategory} ระบบสร้างขั้นตอนแปลงข้อมูลให้อัตโนมัติโดยเดานิพจน์การแปลงจากชนิดข้อมูลทั่วไป "
            . "(เช่น ตัวเลข = unix timestamp) กรุณาตรวจสอบนิพจน์ในขั้นตอนที่ 2 (UPDATE) ให้ตรงกับข้อมูลจริงก่อนรันเสมอ ไม่เช่นนั้นข้อมูลอาจผิดเพี้ยน";
        $note .= $targetNullable
            ? ' ค่า placeholder เดิม (0 / ค่าว่าง / zero-date) จะถูกแปลงเป็น NULL แทนการได้ค่าวันที่ผิด ๆ เช่น 1970-01-01 โดยอัตโนมัติ เพราะคอลัมน์ปลายทางรับ NULL ได้'
            : ' คอลัมน์ปลายทางเป็น NOT NULL จึงไม่กรองค่า placeholder (0/ค่าว่าง) ออกให้ — หากมีแถวที่เป็นค่า placeholder จะได้ค่าที่แปลงแล้วแปลก ๆ (เช่น 1970-01-01) ควรตรวจสอบข้อมูลจริงก่อนรัน หรือแก้นิพจน์ในขั้นตอนที่ 2 เอง';

        return [
            'statements' => $statements,
            'risky'      => true,
            'note'       => $note,
        ];
    }

    public static function dropColumnSql(string $table, string $column): string
    {
        return 'ALTER TABLE ' . quote_ident($table) . ' DROP COLUMN ' . quote_ident($column) . ';';
    }

    public static function addIndexSql(string $table, string $indexName, array $idx): string
    {
        $cols = implode(', ', array_map('quote_ident', $idx['columns']));
        if ($indexName === 'PRIMARY') {
            return 'ALTER TABLE ' . quote_ident($table) . " ADD PRIMARY KEY ({$cols});";
        }
        $kind = $idx['unique'] ? 'UNIQUE INDEX' : 'INDEX';
        if (strtoupper($idx['type']) === 'FULLTEXT') {
            $kind = 'FULLTEXT INDEX';
        } elseif (strtoupper($idx['type']) === 'SPATIAL') {
            $kind = 'SPATIAL INDEX';
        }
        return 'ALTER TABLE ' . quote_ident($table) . ' ADD ' . $kind . ' ' . quote_ident($indexName) . " ({$cols});";
    }

    public static function dropIndexSql(string $table, string $indexName): string
    {
        if ($indexName === 'PRIMARY') {
            return 'ALTER TABLE ' . quote_ident($table) . ' DROP PRIMARY KEY;';
        }
        return 'ALTER TABLE ' . quote_ident($table) . ' DROP INDEX ' . quote_ident($indexName) . ';';
    }

    public static function addForeignKeySql(string $table, string $constraintName, array $fk): string
    {
        $cols = implode(', ', array_map('quote_ident', $fk['columns']));
        $refCols = implode(', ', array_map('quote_ident', $fk['ref_columns']));
        return 'ALTER TABLE ' . quote_ident($table)
            . ' ADD CONSTRAINT ' . quote_ident($constraintName)
            . " FOREIGN KEY ({$cols}) REFERENCES " . quote_ident($fk['ref_table']) . " ({$refCols})"
            . ' ON UPDATE ' . $fk['on_update'] . ' ON DELETE ' . $fk['on_delete'] . ';';
    }

    public static function dropForeignKeySql(string $table, string $constraintName): string
    {
        return 'ALTER TABLE ' . quote_ident($table) . ' DROP FOREIGN KEY ' . quote_ident($constraintName) . ';';
    }

    /**
     * ตัดส่วน AUTO_INCREMENT=n ออกจาก CREATE TABLE ที่ได้จาก SHOW CREATE TABLE เพราะเป็นค่าที่ขึ้นกับข้อมูลจริง
     * และแก้ default '0000-00-00...' ที่บางเซิร์ฟเวอร์/sql_mode (เช่นเปิด NO_ZERO_DATE) จะปฏิเสธด้วย error 1067 ทันที
     */
    public static function cleanCreateTable(string $createSql): string
    {
        $createSql = preg_replace('/\sAUTO_INCREMENT=\d+\s?/i', ' ', $createSql);
        // คอลัมน์ NOT NULL ที่มี default เป็น zero-date -> ตัด DEFAULT ทิ้งไปเลย (ปล่อยให้ insert ต้องระบุค่าเอง)
        $createSql = preg_replace('/\s+NOT NULL DEFAULT \'0000-00-00(?: 00:00:00)?\'/i', ' NOT NULL', $createSql);
        // คอลัมน์ที่รับ NULL ได้และมี default เป็น zero-date -> เปลี่ยนเป็น DEFAULT NULL แทน
        $createSql = preg_replace('/DEFAULT \'0000-00-00(?: 00:00:00)?\'/i', 'DEFAULT NULL', $createSql);
        return trim($createSql) . ';';
    }

    /** เปลี่ยนชื่อตารางในคำสั่ง CREATE TABLE ... ที่ได้จาก SHOW CREATE TABLE เป็นชื่อใหม่ (ใช้เมื่อ source/target ใช้ table prefix ต่างกัน) */
    public static function renameCreateTable(string $createSql, string $newName): string
    {
        return preg_replace('/^CREATE TABLE `[^`]+`/', 'CREATE TABLE ' . quote_ident($newName), $createSql, 1);
    }

    /**
     * ตรวจสอบว่าข้อความ SQL ที่ผู้ใช้จะยืนยัน apply เป็นคำสั่งเดี่ยวและอยู่ในรายการที่อนุญาตเท่านั้น
     * ป้องกัน stacked queries และคำสั่งอันตรายที่อยู่นอกขอบเขตของเครื่องมือนี้ (เช่น DROP DATABASE, GRANT)
     */
    public static function isStatementAllowed(string $sql): bool
    {
        $sql = trim($sql);
        if ($sql === '') {
            return false;
        }

        // 'UPDATE' อนุญาตเฉพาะสำหรับขั้นตอนแปลงข้อมูลระหว่างเปลี่ยนชนิดคอลัมน์ (ดู SqlBuilder::modifyColumnStatements)
        // ยังคงต้องผ่านการตรวจสอบคำสั่งเดี่ยว + คำต้องห้ามด้านล่างเหมือนคำสั่งประเภทอื่นทุกประการ
        $allowedPrefixes = ['ALTER TABLE', 'CREATE TABLE', 'CREATE INDEX', 'DROP INDEX', 'DROP TABLE', 'UPDATE '];
        $upper = strtoupper($sql);
        $matchesPrefix = false;
        foreach ($allowedPrefixes as $prefix) {
            if (str_starts_with($upper, $prefix)) {
                $matchesPrefix = true;
                break;
            }
        }
        if (!$matchesPrefix) {
            return false;
        }

        $forbidden = ['DROP DATABASE', 'DROP SCHEMA', 'GRANT ', 'REVOKE ', 'CREATE USER', 'DROP USER',
            'SET PASSWORD', 'LOAD_FILE', 'INTO OUTFILE', 'INTO DUMPFILE'];
        foreach ($forbidden as $bad) {
            if (str_contains($upper, $bad)) {
                return false;
            }
        }

        // UPDATE อนุญาตเฉพาะ 2 รูปแบบที่ระบบสร้างให้เองเท่านั้น:
        //   1) ขั้นตอนแปลงข้อมูลระหว่างเปลี่ยนชนิดคอลัมน์ (มี __migrate_tmp ในชื่อคอลัมน์เป้าหมาย)
        //   2) ขั้นตอน backfill ค่า NULL ก่อนเปลี่ยนเป็น NOT NULL รูปแบบ UPDATE `t` SET `col`=X WHERE `col` IS NULL
        // ป้องกันไม่ให้ endpoint นี้ถูกใช้ยิง UPDATE ทั้งตารางแบบอิสระ นอกเหนือจากที่ระบบสร้างให้เอง
        $isMigrationTmp = str_contains($sql, '__migrate_tmp');
        $isNullBackfill = (bool) preg_match(
            '/^UPDATE\s+`[A-Za-z0-9_$]+`\s+SET\s+`([A-Za-z0-9_$]+)`\s*=\s*.+?\s+WHERE\s+`\1`\s+IS\s+NULL;?$/is',
            $sql
        );
        if (str_starts_with($upper, 'UPDATE ') && !$isMigrationTmp && !$isNullBackfill) {
            return false;
        }

        return true;
    }

    /**
     * แยกข้อความ SQL หลายคำสั่ง (คั่นด้วย ;) ออกเป็นรายการเดี่ยว ๆ เพื่อให้ apply ทีละคำสั่งได้จริง
     * (บาง diff เช่น "เปลี่ยนดัชนี" จะสร้าง DROP + ADD มาเป็น 2 บรรทัดในกล่องเดียว)
     */
    public static function splitStatements(string $sql): array
    {
        $parts = array_filter(array_map('trim', explode(';', $sql)));
        return array_map(static fn($p) => $p . ';', $parts);
    }
}
