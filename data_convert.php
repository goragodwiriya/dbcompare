<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
Auth::requireLogin();

$pdo = Database::connection();
$databases = Database::listDatabases();

$step = $_REQUEST['step'] ?? 'select';
$sourceDb    = trim((string) ($_REQUEST['source_db'] ?? ''));
$sourceTable = trim((string) ($_REQUEST['source_table'] ?? ''));
$targetDb    = trim((string) ($_REQUEST['target_db'] ?? ''));
$targetTable = trim((string) ($_REQUEST['target_table'] ?? ''));

function require_valid_db_table(string $db, string $table): void
{
    if (!is_safe_identifier($db) || !is_safe_identifier($table) || !Database::databaseExists($db)) {
        flash_set('error', 'ข้อมูลฐานข้อมูล/ตารางไม่ถูกต้อง กรุณาเริ่มใหม่');
        redirect('data_convert.php');
    }
}

$pageTitle = 'แปลง/ย้ายข้อมูล';
require __DIR__ . '/includes/header.php';
?>
<h1>เครื่องมือแปลง/ย้ายข้อมูลระหว่างตาราง</h1>
<p class="muted">ย้ายหรือแปลงข้อมูลจากตารางต้นทางไปยังตารางปลายทาง (คนละฐานข้อมูลบนเซิร์ฟเวอร์เดียวกันได้) โดยกำหนดการ map คอลัมน์เอง พร้อมดูตัวอย่างก่อนยืนยันรันจริงเสมอ</p>

<div class="alert alert-warn">
    <strong>⚠ คำเตือน: การกระทำในหน้านี้ย้อนกลับไม่ได้</strong>
    <ul style="margin: 6px 0 0; padding-left: 20px;">
        <li><strong>สำรองข้อมูล (backup) ตารางปลายทางก่อนรันทุกครั้ง</strong> — ไม่มีปุ่ม undo โดยเฉพาะโหมด "ล้างตารางก่อน" ที่ลบข้อมูลเดิมทั้งหมดทันที</li>
        <li>ตรวจสอบตัวอย่างข้อมูล (preview) และ SQL ที่ขั้นตอนสุดท้ายให้ละเอียดก่อนกดยืนยัน — โดยเฉพาะนิพจน์ SQL ที่พิมพ์เอง (map แบบ "นิพจน์ SQL")</li>
        <li>คำสั่งจะรันจริงทันทีที่กดยืนยัน ไม่มีขั้นตอน rollback หากพบว่าข้อมูลผิดพลาดหลังรันไปแล้ว ต้องแก้ไขเอง</li>
    </ul>
</div>

<?php if ($step === 'select'): ?>

    <form method="get" action="data_convert.php" class="card">
        <input type="hidden" name="step" value="map">
        <div class="grid-2">
            <fieldset>
                <legend>ต้นทาง (source)</legend>
                <label>ฐานข้อมูล
                    <select name="source_db" id="source_db" required>
                        <option value="">-- เลือก --</option>
                        <?php foreach ($databases as $db): ?>
                            <option value="<?= h($db) ?>"><?= h($db) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>ตาราง
                    <select name="source_table" id="source_table" required>
                        <option value="">-- เลือกฐานข้อมูลก่อน --</option>
                    </select>
                </label>
            </fieldset>
            <fieldset>
                <legend>ปลายทาง (target)</legend>
                <label>ฐานข้อมูล
                    <select name="target_db" id="target_db" required>
                        <option value="">-- เลือก --</option>
                        <?php foreach ($databases as $db): ?>
                            <option value="<?= h($db) ?>"><?= h($db) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>ตาราง
                    <select name="target_table" id="target_table" required>
                        <option value="">-- เลือกฐานข้อมูลก่อน --</option>
                    </select>
                </label>
            </fieldset>
        </div>
        <button type="submit" class="btn btn-primary">ถัดไป: กำหนดการ map คอลัมน์</button>
    </form>

<?php elseif ($step === 'map'): ?>
    <?php
    require_valid_db_table($sourceDb, $sourceTable);
    require_valid_db_table($targetDb, $targetTable);

    $sourceColumns = DataConverter::listColumns($pdo, $sourceDb, $sourceTable);
    $targetColumns = DataConverter::listColumns($pdo, $targetDb, $targetTable);

    if (empty($sourceColumns) || empty($targetColumns)) {
        flash_set('error', 'ไม่พบตารางต้นทางหรือปลายทางที่ระบุ');
        redirect('data_convert.php');
    }
    ?>
    <form method="post" action="data_convert.php" class="card">
        <input type="hidden" name="step" value="preview">
        <input type="hidden" name="source_db" value="<?= h($sourceDb) ?>">
        <input type="hidden" name="source_table" value="<?= h($sourceTable) ?>">
        <input type="hidden" name="target_db" value="<?= h($targetDb) ?>">
        <input type="hidden" name="target_table" value="<?= h($targetTable) ?>">
        <?= csrf_field() ?>

        <h2><code><?= h($sourceDb) ?>.<?= h($sourceTable) ?></code> → <code><?= h($targetDb) ?>.<?= h($targetTable) ?></code></h2>

        <table class="mapping-table">
            <thead><tr><th>คอลัมน์ปลายทาง</th><th>แหล่งข้อมูล</th><th>ค่า / นิพจน์</th></tr></thead>
            <tbody>
            <?php foreach ($targetColumns as $tc): ?>
                <?php $defaultSource = in_array($tc, $sourceColumns, true) ? $tc : ''; ?>
                <tr>
                    <td><code><?= h($tc) ?></code></td>
                    <td>
                        <select name="map_type[<?= h($tc) ?>]" class="map-type-select">
                            <option value="column" <?= $defaultSource ? 'selected' : '' ?>>คอลัมน์จากต้นทาง</option>
                            <option value="expr">นิพจน์ SQL (ขั้นสูง)</option>
                            <option value="null">NULL</option>
                            <option value="skip" <?= $defaultSource ? '' : 'selected' ?>>ข้าม (ไม่ insert คอลัมน์นี้)</option>
                        </select>
                    </td>
                    <td>
                        <select name="map_value_column[<?= h($tc) ?>]">
                            <option value="">-- เลือกคอลัมน์ต้นทาง --</option>
                            <?php foreach ($sourceColumns as $sc): ?>
                                <option value="<?= h($sc) ?>" <?= $sc === $defaultSource ? 'selected' : '' ?>><?= h($sc) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <input type="text" name="map_value_expr[<?= h($tc) ?>]" placeholder="เช่น UPPER(name), STR_TO_DATE(dob,'%d/%m/%Y')" class="expr-input">
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>

        <label>เงื่อนไข WHERE (ไม่บังคับ — อ้างอิงคอลัมน์ต้นทางตรง ๆ เช่น <code>status = 'active'</code>)
            <input type="text" name="where" placeholder="เว้นว่าง = ทุกแถว">
        </label>

        <fieldset>
            <legend>โหมดการเขียนข้อมูล</legend>
            <label class="radio"><input type="radio" name="mode" value="append" checked> เพิ่มต่อท้าย (INSERT)</label>
            <label class="radio"><input type="radio" name="mode" value="replace"> ล้างตารางปลายทางก่อนแล้วค่อยเขียนใหม่ (TRUNCATE + INSERT) — ทำลายข้อมูลเดิมทั้งหมดในปลายทาง</label>
        </fieldset>

        <button type="submit" class="btn btn-primary">ถัดไป: ดูตัวอย่างก่อนรันจริง</button>
    </form>

<?php elseif ($step === 'preview' && $_SERVER['REQUEST_METHOD'] === 'POST'): ?>
    <?php
    csrf_check();
    require_valid_db_table($sourceDb, $sourceTable);
    require_valid_db_table($targetDb, $targetTable);

    $mapTypes  = $_POST['map_type'] ?? [];
    $mapCols   = $_POST['map_value_column'] ?? [];
    $mapExprs  = $_POST['map_value_expr'] ?? [];
    $where     = trim((string) ($_POST['where'] ?? ''));
    $mode      = ($_POST['mode'] ?? 'append') === 'replace' ? 'replace' : 'append';

    $mapping = [];
    foreach ($mapTypes as $col => $type) {
        $value = $type === 'expr' ? ($mapExprs[$col] ?? '') : ($mapCols[$col] ?? '');
        $mapping[$col] = ['type' => $type, 'value' => $value];
    }

    $previewError = null;
    $sql = '';
    $count = 0;
    $sample = [];
    try {
        $sql = DataConverter::buildInsertSelectSql($sourceDb, $sourceTable, $targetDb, $targetTable, $mapping, $where);
        $count = DataConverter::previewCount($sourceDb, $sourceTable, $where);
        $sample = DataConverter::previewSample($sourceDb, $sourceTable, $mapping, $where, 10);
    } catch (Throwable $e) {
        $previewError = $e->getMessage();
    }
    ?>

    <?php if ($previewError): ?>
        <div class="alert alert-error">เกิดข้อผิดพลาด: <?= h($previewError) ?></div>
        <a class="btn" href="data_convert.php?step=map&source_db=<?= urlencode($sourceDb) ?>&source_table=<?= urlencode($sourceTable) ?>&target_db=<?= urlencode($targetDb) ?>&target_table=<?= urlencode($targetTable) ?>">← กลับไปแก้ mapping</a>
    <?php else: ?>
        <div class="card">
            <h2>ตัวอย่างก่อนรันจริง</h2>
            <p>จำนวนแถวที่ตรงเงื่อนไขในต้นทาง: <strong><?= number_format($count) ?></strong> แถว</p>

            <?php if ($mode === 'replace'): ?>
                <div class="alert alert-warn">โหมดนี้จะ <strong>ลบข้อมูลเดิมทั้งหมด</strong> ใน <code><?= h($targetDb) ?>.<?= h($targetTable) ?></code> ก่อนเขียนข้อมูลใหม่ กรุณาตรวจสอบให้แน่ใจและสำรองข้อมูลก่อน</div>
            <?php endif; ?>

            <?php if (!empty($sample)): ?>
                <h3>ตัวอย่างข้อมูล (10 แถวแรก)</h3>
                <div class="table-scroll">
                <table class="sample-table">
                    <thead><tr><?php foreach (array_keys($sample[0]) as $col): ?><th><?= h($col) ?></th><?php endforeach; ?></tr></thead>
                    <tbody>
                    <?php foreach ($sample as $row): ?>
                        <tr><?php foreach ($row as $val): ?><td><?= h((string) $val) ?></td><?php endforeach; ?></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
            <?php endif; ?>

            <form method="post" action="data_convert.php">
                <input type="hidden" name="step" value="execute">
                <input type="hidden" name="target_db" value="<?= h($targetDb) ?>">
                <input type="hidden" name="target_table" value="<?= h($targetTable) ?>">
                <input type="hidden" name="mode" value="<?= h($mode) ?>">
                <?= csrf_field() ?>
                <label>คำสั่ง SQL ที่จะรัน (ตรวจสอบ/แก้ไขได้ก่อนยืนยัน)
                    <textarea name="sql" rows="6" spellcheck="false"><?= h($sql) ?></textarea>
                </label>
                <?php if ($mode === 'replace'): ?>
                    <label>พิมพ์ชื่อตารางปลายทาง <code><?= h($targetTable) ?></code> เพื่อยืนยันการล้างข้อมูลเดิม
                        <input type="text" name="confirm_table" placeholder="<?= h($targetTable) ?>" required>
                    </label>
                <?php endif; ?>
                <button type="submit" class="btn btn-danger" onclick="return confirm('ยืนยันรันการย้าย/แปลงข้อมูลนี้จริงหรือไม่?');">ยืนยันและรันจริง</button>
            </form>
        </div>
    <?php endif; ?>

<?php elseif ($step === 'execute' && $_SERVER['REQUEST_METHOD'] === 'POST'): ?>
    <?php
    csrf_check();
    $targetDb    = trim((string) ($_POST['target_db'] ?? ''));
    $targetTable = trim((string) ($_POST['target_table'] ?? ''));
    $mode        = ($_POST['mode'] ?? 'append') === 'replace' ? 'replace' : 'append';
    $sql         = trim((string) ($_POST['sql'] ?? ''));
    $confirmTable = trim((string) ($_POST['confirm_table'] ?? ''));

    require_valid_db_table($targetDb, $targetTable);

    $execError = null;
    $affected = null;

    if (!DataConverter::isInsertSelectSafe($sql)) {
        $execError = 'คำสั่ง SQL ไม่ผ่านการตรวจสอบความปลอดภัย (ต้องเป็น INSERT ... SELECT คำสั่งเดียว ไม่มีคำสั่งอันตรายแฝง)';
    } elseif ($mode === 'replace' && $confirmTable !== $targetTable) {
        $execError = 'ข้อความยืนยันไม่ตรงกับชื่อตารางปลายทาง จึงไม่ดำเนินการล้างข้อมูล';
    }

    if ($execError === null) {
        try {
            $result = DataConverter::execute($sql, $targetDb, $targetTable, $mode === 'replace');
            $affected = $result['affected'];
            AuditLog::write('data_convert', $targetDb, ($mode === 'replace' ? '[TRUNCATE+] ' : '') . $sql, 'success');
        } catch (Throwable $e) {
            $execError = $e->getMessage();
            AuditLog::write('data_convert', $targetDb, $sql . ' | error=' . $e->getMessage(), 'failed');
        }
    } else {
        AuditLog::write('data_convert', $targetDb, $sql, 'blocked');
    }
    ?>
    <div class="card">
        <?php if ($execError): ?>
            <div class="alert alert-error">รันไม่สำเร็จ: <?= h($execError) ?></div>
        <?php else: ?>
            <div class="alert alert-success">ดำเนินการสำเร็จ — จำนวนแถวที่ได้รับผลกระทบ: <?= number_format((int) $affected) ?> แถว</div>
        <?php endif; ?>
        <a class="btn" href="data_convert.php">← เริ่มการแปลงข้อมูลใหม่</a>
    </div>

<?php else: ?>
    <div class="alert alert-error">ขั้นตอนไม่ถูกต้อง</div>
    <a class="btn" href="data_convert.php">เริ่มใหม่</a>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
