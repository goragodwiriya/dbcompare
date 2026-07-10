<?php
declare(strict_types=1);

/**
 * อ่านโครงสร้างฐานข้อมูลจาก information_schema แล้วเปรียบเทียบระหว่าง 2 ฐานข้อมูล
 * บนเซิร์ฟเวอร์เดียวกัน ผลลัพธ์ที่ได้จะถูกส่งต่อให้ SqlBuilder สร้างคำสั่ง SQL แนะนำ
 */
final class SchemaComparer
{
    public static function listTables(PDO $pdo, string $db): array
    {
        $stmt = $pdo->prepare(
            'SELECT TABLE_NAME FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = :db AND TABLE_TYPE = "BASE TABLE"
             ORDER BY TABLE_NAME'
        );
        $stmt->execute(['db' => $db]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * ดึงสถานะ (engine/collation) ของ "ทุกตาราง" ในฐานข้อมูลด้วย query เดียว แล้วจัดกลุ่มตามชื่อตาราง
     * (แทนที่จะ query ทีละตารางซึ่งช้ามากเมื่อฐานข้อมูลมีหลายสิบ/หลายร้อยตาราง เพราะ information_schema
     * แต่ละ query มี overhead สูง)
     */
    public static function getAllTableStatus(PDO $pdo, string $db): array
    {
        $stmt = $pdo->prepare(
            'SELECT TABLE_NAME, ENGINE, TABLE_COLLATION FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = :db AND TABLE_TYPE = "BASE TABLE"'
        );
        $stmt->execute(['db' => $db]);
        $result = [];
        foreach ($stmt->fetchAll() as $row) {
            $result[$row['TABLE_NAME']] = [
                'engine'    => $row['ENGINE'],
                'collation' => $row['TABLE_COLLATION'],
            ];
        }
        return $result;
    }

    public static function getTableStatus(PDO $pdo, string $db, string $table): array
    {
        $all = self::getAllTableStatus($pdo, $db);
        return $all[$table] ?? ['engine' => null, 'collation' => null];
    }

    /** ดึงคอลัมน์ของ "ทุกตาราง" ในฐานข้อมูลด้วย query เดียว คืนค่าเป็น [table_name => [column_name => row]] */
    public static function getAllColumns(PDO $pdo, string $db): array
    {
        $stmt = $pdo->prepare(
            'SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA,
                    CHARACTER_SET_NAME, COLLATION_NAME, COLUMN_COMMENT, ORDINAL_POSITION, COLUMN_KEY
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = :db
             ORDER BY TABLE_NAME, ORDINAL_POSITION'
        );
        $stmt->execute(['db' => $db]);
        $result = [];
        foreach ($stmt->fetchAll() as $row) {
            $result[$row['TABLE_NAME']][$row['COLUMN_NAME']] = $row;
        }
        return $result;
    }

    public static function getColumns(PDO $pdo, string $db, string $table): array
    {
        return self::getAllColumns($pdo, $db)[$table] ?? [];
    }

    /** ดึงดัชนีของ "ทุกตาราง" ในฐานข้อมูลด้วย query เดียว คืนค่าเป็น [table_name => [index_name => [...]]] */
    public static function getAllIndexes(PDO $pdo, string $db): array
    {
        $stmt = $pdo->prepare(
            'SELECT TABLE_NAME, INDEX_NAME, COLUMN_NAME, NON_UNIQUE, SEQ_IN_INDEX, INDEX_TYPE
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = :db
             ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX'
        );
        $stmt->execute(['db' => $db]);
        $result = [];
        foreach ($stmt->fetchAll() as $row) {
            $t = $row['TABLE_NAME'];
            $name = $row['INDEX_NAME'];
            if (!isset($result[$t][$name])) {
                $result[$t][$name] = [
                    'unique'  => $row['NON_UNIQUE'] == 0,
                    'type'    => $row['INDEX_TYPE'],
                    'columns' => [],
                ];
            }
            $result[$t][$name]['columns'][] = $row['COLUMN_NAME'];
        }
        return $result;
    }

    public static function getIndexes(PDO $pdo, string $db, string $table): array
    {
        return self::getAllIndexes($pdo, $db)[$table] ?? [];
    }

    /** ดึง foreign key ของ "ทุกตาราง" ในฐานข้อมูลด้วย query เดียว คืนค่าเป็น [table_name => [constraint_name => [...]]] */
    public static function getAllForeignKeys(PDO $pdo, string $db): array
    {
        $stmt = $pdo->prepare(
            'SELECT k.TABLE_NAME, k.CONSTRAINT_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME,
                    r.UPDATE_RULE, r.DELETE_RULE, k.ORDINAL_POSITION
             FROM information_schema.KEY_COLUMN_USAGE k
             JOIN information_schema.REFERENTIAL_CONSTRAINTS r
               ON r.CONSTRAINT_SCHEMA = k.TABLE_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
             WHERE k.TABLE_SCHEMA = :db AND k.REFERENCED_TABLE_NAME IS NOT NULL
             ORDER BY k.TABLE_NAME, k.CONSTRAINT_NAME, k.ORDINAL_POSITION'
        );
        $stmt->execute(['db' => $db]);
        $result = [];
        foreach ($stmt->fetchAll() as $row) {
            $t = $row['TABLE_NAME'];
            $name = $row['CONSTRAINT_NAME'];
            if (!isset($result[$t][$name])) {
                $result[$t][$name] = [
                    'columns'     => [],
                    'ref_table'   => $row['REFERENCED_TABLE_NAME'],
                    'ref_columns' => [],
                    'on_update'   => $row['UPDATE_RULE'],
                    'on_delete'   => $row['DELETE_RULE'],
                ];
            }
            $result[$t][$name]['columns'][]     = $row['COLUMN_NAME'];
            $result[$t][$name]['ref_columns'][] = $row['REFERENCED_COLUMN_NAME'];
        }
        return $result;
    }

    public static function getForeignKeys(PDO $pdo, string $db, string $table): array
    {
        return self::getAllForeignKeys($pdo, $db)[$table] ?? [];
    }

    public static function getCreateTable(PDO $pdo, string $db, string $table): string
    {
        // อ้างอิงด้วยชื่อเต็ม `db`.`table` แทนการ USE ก่อน เพื่อลด round-trip ไปเซิร์ฟเวอร์
        $stmt = $pdo->query('SHOW CREATE TABLE ' . quote_ident($db) . '.' . quote_ident($table));
        $row = $stmt->fetch();
        return $row['Create Table'] ?? '';
    }

    /**
     * ตัด prefix ออกจากชื่อตาราง (ถ้าตรงกับ prefix ที่กำหนด) เพื่อหา "ชื่อฐาน" ไว้จับคู่ตารางข้ามฐานข้อมูล
     * ที่ใช้ prefix ต่างกัน เช่น shop1_orders <-> shop2_orders => ชื่อฐานคือ orders
     * คืนค่าเป็น map: ชื่อฐาน => ชื่อตารางจริง
     */
    private static function buildPrefixMap(array $tables, string $prefix): array
    {
        $map = [];
        foreach ($tables as $table) {
            $base = ($prefix !== '' && str_starts_with($table, $prefix))
                ? substr($table, strlen($prefix))
                : $table;
            $map[$base] = $table;
        }
        return $map;
    }

    /**
     * เปรียบเทียบโครงสร้างของทุกตาราง (หรือเฉพาะที่ระบุใน $tableFilter) ระหว่าง $sourceDb -> $targetDb
     * ทิศทางคือ "ทำให้ target เหมือน source" รองรับกรณีสอง database ใช้ table prefix ต่างกัน
     * โดยจับคู่ตารางด้วยชื่อหลังตัด prefix ออก (ถ้าไม่ระบุ prefix จะจับคู่ด้วยชื่อเต็มตามเดิม)
     */
    public static function compare(
        PDO $pdo,
        string $sourceDb,
        string $targetDb,
        array $tableFilter = [],
        string $sourcePrefix = '',
        string $targetPrefix = ''
    ): array {
        $sourceTables = self::listTables($pdo, $sourceDb);
        $targetTables = self::listTables($pdo, $targetDb);

        if (!empty($tableFilter)) {
            $sourceTables = array_values(array_intersect($sourceTables, $tableFilter));
            $targetTables = array_values(array_intersect($targetTables, $tableFilter));
        }

        $sourceMap = self::buildPrefixMap($sourceTables, $sourcePrefix);
        $targetMap = self::buildPrefixMap($targetTables, $targetPrefix);

        $allBaseNames = array_values(array_unique(array_merge(array_keys($sourceMap), array_keys($targetMap))));
        sort($allBaseNames);

        // ดึง metadata ของทุกตารางในแต่ละฐานข้อมูลด้วย query เดียวต่อประเภท (รวม 8 query ทั้งหมด)
        // แทนที่จะ query ทีละตารางในลูปด้านล่าง ซึ่งจะช้ามากเมื่อมีตารางหลายสิบ/หลายร้อยตาราง
        $sourceColumnsAll = self::getAllColumns($pdo, $sourceDb);
        $targetColumnsAll = self::getAllColumns($pdo, $targetDb);
        $sourceIndexesAll = self::getAllIndexes($pdo, $sourceDb);
        $targetIndexesAll = self::getAllIndexes($pdo, $targetDb);
        $sourceFksAll     = self::getAllForeignKeys($pdo, $sourceDb);
        $targetFksAll     = self::getAllForeignKeys($pdo, $targetDb);
        $sourceStatusAll  = self::getAllTableStatus($pdo, $sourceDb);
        $targetStatusAll  = self::getAllTableStatus($pdo, $targetDb);

        $result = [];
        foreach ($allBaseNames as $base) {
            $srcTable = $sourceMap[$base] ?? null;
            $tgtTable = $targetMap[$base] ?? null;

            if ($srcTable !== null && $tgtTable === null) {
                // ตารางยังไม่มีใน target -> ตั้งชื่อตารางใหม่ด้วย target prefix + ชื่อฐานเดียวกัน
                $newTableName = $targetPrefix . $base;
                $createSql = self::getCreateTable($pdo, $sourceDb, $srcTable);
                $createSql = SqlBuilder::renameCreateTable($createSql, $newTableName);
                $result[] = [
                    'name'          => $srcTable === $newTableName ? $srcTable : "{$srcTable} → {$newTableName}",
                    'source_table'  => $srcTable,
                    'target_table'  => $newTableName,
                    'status'        => 'only_source',
                    'create_sql'    => SqlBuilder::cleanCreateTable($createSql),
                ];
                continue;
            }

            if ($srcTable === null && $tgtTable !== null) {
                $result[] = [
                    'name'         => $tgtTable,
                    'source_table' => null,
                    'target_table' => $tgtTable,
                    'status'       => 'only_target',
                    'drop_sql'     => 'DROP TABLE ' . quote_ident($tgtTable) . ';',
                ];
                continue;
            }

            // มีอยู่ทั้งสองฝั่ง -> เทียบละเอียด โดยคำสั่ง ALTER ทั้งหมดอ้างอิงชื่อตารางจริงฝั่ง target
            $sourceColumns = $sourceColumnsAll[$srcTable] ?? [];
            $targetColumns = $targetColumnsAll[$tgtTable] ?? [];
            $sourceIndexes = $sourceIndexesAll[$srcTable] ?? [];
            $targetIndexes = $targetIndexesAll[$tgtTable] ?? [];
            $sourceFks     = $sourceFksAll[$srcTable] ?? [];
            $targetFks     = $targetFksAll[$tgtTable] ?? [];
            $sourceStatus  = $sourceStatusAll[$srcTable] ?? ['engine' => null, 'collation' => null];
            $targetStatus  = $targetStatusAll[$tgtTable] ?? ['engine' => null, 'collation' => null];

            $columnDiffs = self::diffColumns($tgtTable, $sourceColumns, $targetColumns);
            $indexDiffs  = self::diffIndexes($tgtTable, $sourceIndexes, $targetIndexes);
            $fkDiffs     = self::diffForeignKeys($tgtTable, $sourceFks, $targetFks);
            $optionDiffs = self::diffTableOptions($tgtTable, $sourceStatus, $targetStatus);

            if (empty($columnDiffs) && empty($indexDiffs) && empty($fkDiffs) && empty($optionDiffs)) {
                continue; // ตารางเหมือนกันทุกประการ ไม่ต้องแสดง
            }

            $result[] = [
                'name'         => $srcTable === $tgtTable ? $srcTable : "{$srcTable} → {$tgtTable}",
                'source_table' => $srcTable,
                'target_table' => $tgtTable,
                'status'       => 'both',
                'column_diffs' => $columnDiffs,
                'index_diffs'  => $indexDiffs,
                'fk_diffs'     => $fkDiffs,
                'option_diffs' => $optionDiffs,
            ];
        }

        return $result;
    }

    /** แปลง row ของ information_schema.COLUMNS ให้เป็นชุด attribute ที่อ่านง่ายสำหรับตารางเปรียบเทียบ */
    private static function columnAttrs(?array $col): array
    {
        if ($col === null) {
            return ['type' => null, 'null' => null, 'default' => null, 'extra' => null, 'collation' => null];
        }
        $extra = strtoupper(trim((string) ($col['EXTRA'] ?? '')));
        $default = $col['COLUMN_DEFAULT'];
        $defaultDisplay = $default === null
            ? ($col['IS_NULLABLE'] === 'YES' ? 'NULL' : '(none)')
            : $default;
        return [
            'type'      => $col['COLUMN_TYPE'],
            'null'      => $col['IS_NULLABLE'] === 'YES' ? 'YES' : 'NO',
            'default'   => $defaultDisplay,
            'extra'     => $extra !== '' ? $extra : '-',
            'collation' => $col['COLLATION_NAME'] ?? '-',
        ];
    }

    /** เทียบ attribute ทีละตัวระหว่างสอง object (เช่น column, index) แล้วทำเครื่องหมายว่าตัวไหนต่างกันบ้าง */
    private static function buildAttrDiff(array $sourceAttrs, array $targetAttrs, array $labels): array
    {
        $rows = [];
        foreach ($labels as $key => $label) {
            $rows[] = [
                'label'   => $label,
                'source'  => $sourceAttrs[$key],
                'target'  => $targetAttrs[$key],
                'differs' => $sourceAttrs[$key] !== $targetAttrs[$key],
            ];
        }
        return $rows;
    }

    private const COLUMN_ATTR_LABELS = ['type' => 'Type', 'null' => 'Null', 'default' => 'Default', 'extra' => 'Extra', 'collation' => 'Collation'];

    private static function diffColumns(string $table, array $source, array $target): array
    {
        $diffs = [];
        $prevInSource = null;

        foreach ($source as $name => $col) {
            if (!isset($target[$name])) {
                $addResult = SqlBuilder::addColumnStatements($table, $col, $prevInSource);
                $diffs[] = [
                    'type'       => 'missing_in_target',
                    'item_name'  => $name,
                    'attrs'      => self::buildAttrDiff(self::columnAttrs($col), self::columnAttrs(null), self::COLUMN_ATTR_LABELS),
                    'sql'        => $addResult['statements'],
                    'risky'      => $addResult['risky'],
                    'risky_note' => $addResult['note'],
                ];
            } elseif (SqlBuilder::columnDefinitionDiffers($col, $target[$name])) {
                $migration = SqlBuilder::modifyColumnStatements($table, $col, $target[$name]);
                $diffs[] = [
                    'type'       => 'changed',
                    'item_name'  => $name,
                    'attrs'      => self::buildAttrDiff(self::columnAttrs($col), self::columnAttrs($target[$name]), self::COLUMN_ATTR_LABELS),
                    'sql'        => $migration['statements'],
                    'risky'      => $migration['risky'],
                    'risky_note' => $migration['note'],
                ];
            }
            $prevInSource = $name;
        }

        foreach ($target as $name => $col) {
            if (!isset($source[$name])) {
                $diffs[] = [
                    'type'      => 'missing_in_source',
                    'item_name' => $name,
                    'attrs'     => self::buildAttrDiff(self::columnAttrs(null), self::columnAttrs($col), self::COLUMN_ATTR_LABELS),
                    'sql'       => [SqlBuilder::dropColumnSql($table, $name)],
                    'danger'    => true,
                ];
            }
        }

        return $diffs;
    }

    /** แปลง index ให้เป็นชุด attribute สำหรับตารางเปรียบเทียบ */
    private static function indexAttrs(?array $idx): array
    {
        if ($idx === null) {
            return ['unique' => null, 'type' => null, 'columns' => null];
        }
        return [
            'unique'  => $idx['unique'] ? 'UNIQUE' : 'NOT UNIQUE',
            'type'    => $idx['type'],
            'columns' => implode(', ', $idx['columns']),
        ];
    }

    private const INDEX_ATTR_LABELS = ['unique' => 'ชนิด', 'type' => 'Index Type', 'columns' => 'คอลัมน์'];

    private static function diffIndexes(string $table, array $source, array $target): array
    {
        $diffs = [];

        foreach ($source as $name => $idx) {
            $label = $name === 'PRIMARY' ? 'PRIMARY KEY' : $name;
            if (!isset($target[$name])) {
                $diffs[] = [
                    'type'      => 'missing_in_target',
                    'item_name' => $label,
                    'attrs'     => self::buildAttrDiff(self::indexAttrs($idx), self::indexAttrs(null), self::INDEX_ATTR_LABELS),
                    'sql'       => [SqlBuilder::addIndexSql($table, $name, $idx)],
                ];
            } elseif ($idx['unique'] !== $target[$name]['unique'] || $idx['columns'] !== $target[$name]['columns']) {
                $diffs[] = [
                    'type'      => 'changed',
                    'item_name' => $label,
                    'attrs'     => self::buildAttrDiff(self::indexAttrs($idx), self::indexAttrs($target[$name]), self::INDEX_ATTR_LABELS),
                    'sql'       => [SqlBuilder::dropIndexSql($table, $name), SqlBuilder::addIndexSql($table, $name, $idx)],
                ];
            }
        }

        foreach ($target as $name => $idx) {
            if (!isset($source[$name])) {
                $label = $name === 'PRIMARY' ? 'PRIMARY KEY' : $name;
                $diffs[] = [
                    'type'      => 'missing_in_source',
                    'item_name' => $label,
                    'attrs'     => self::buildAttrDiff(self::indexAttrs(null), self::indexAttrs($idx), self::INDEX_ATTR_LABELS),
                    'sql'       => [SqlBuilder::dropIndexSql($table, $name)],
                    'danger'    => true,
                ];
            }
        }

        return $diffs;
    }

    /** แปลง foreign key ให้เป็นชุด attribute สำหรับตารางเปรียบเทียบ */
    private static function fkAttrs(?array $fk): array
    {
        if ($fk === null) {
            return ['ref_table' => null, 'ref_columns' => null, 'on_update' => null, 'on_delete' => null];
        }
        return [
            'ref_table'   => $fk['ref_table'],
            'ref_columns' => implode(', ', $fk['ref_columns']),
            'on_update'   => $fk['on_update'],
            'on_delete'   => $fk['on_delete'],
        ];
    }

    private const FK_ATTR_LABELS = ['ref_table' => 'ตารางอ้างอิง', 'ref_columns' => 'คอลัมน์อ้างอิง', 'on_update' => 'ON UPDATE', 'on_delete' => 'ON DELETE'];

    private static function diffForeignKeys(string $table, array $source, array $target): array
    {
        $diffs = [];

        foreach ($source as $name => $fk) {
            if (!isset($target[$name])) {
                $diffs[] = [
                    'type'      => 'missing_in_target',
                    'item_name' => $name,
                    'attrs'     => self::buildAttrDiff(self::fkAttrs($fk), self::fkAttrs(null), self::FK_ATTR_LABELS),
                    'sql'       => [SqlBuilder::addForeignKeySql($table, $name, $fk)],
                ];
            } elseif ($fk !== $target[$name]) {
                $diffs[] = [
                    'type'      => 'changed',
                    'item_name' => $name,
                    'attrs'     => self::buildAttrDiff(self::fkAttrs($fk), self::fkAttrs($target[$name]), self::FK_ATTR_LABELS),
                    'sql'       => [SqlBuilder::dropForeignKeySql($table, $name), SqlBuilder::addForeignKeySql($table, $name, $fk)],
                ];
            }
        }

        foreach ($target as $name => $fk) {
            if (!isset($source[$name])) {
                $diffs[] = [
                    'type'      => 'missing_in_source',
                    'item_name' => $name,
                    'attrs'     => self::buildAttrDiff(self::fkAttrs(null), self::fkAttrs($fk), self::FK_ATTR_LABELS),
                    'sql'       => [SqlBuilder::dropForeignKeySql($table, $name)],
                    'danger'    => true,
                ];
            }
        }

        return $diffs;
    }

    private static function diffTableOptions(string $table, array $source, array $target): array
    {
        $diffs = [];
        if ($source['engine'] && $target['engine'] && $source['engine'] !== $target['engine']) {
            $diffs[] = [
                'type'      => 'changed',
                'item_name' => 'Storage Engine',
                'attrs'     => [['label' => 'ค่า', 'source' => $source['engine'], 'target' => $target['engine'], 'differs' => true]],
                'sql'       => ['ALTER TABLE ' . quote_ident($table) . ' ENGINE=' . $source['engine'] . ';'],
            ];
        }
        if ($source['collation'] && $target['collation'] && $source['collation'] !== $target['collation']) {
            $diffs[] = [
                'type'      => 'changed',
                'item_name' => 'Table Collation',
                'attrs'     => [['label' => 'ค่า', 'source' => $source['collation'], 'target' => $target['collation'], 'differs' => true]],
                'sql'       => ['ALTER TABLE ' . quote_ident($table) . ' CONVERT TO CHARACTER SET '
                    . explode('_', $source['collation'])[0] . ' COLLATE ' . $source['collation'] . ';'],
            ];
        }
        return $diffs;
    }
}
