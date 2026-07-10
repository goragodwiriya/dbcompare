<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
Auth::requireLogin();

$source = trim((string) ($_GET['source'] ?? ''));
$target = trim((string) ($_GET['target'] ?? ''));
$sourcePrefix = trim((string) ($_GET['source_prefix'] ?? ''));
$targetPrefix = trim((string) ($_GET['target_prefix'] ?? ''));

if ($source === '' || $target === '') {
    flash_set('error', 'กรุณาเลือกฐานข้อมูลต้นทางและปลายทาง');
    redirect('index.php');
}

if ($source === $target) {
    flash_set('error', 'ฐานข้อมูลต้นทางและปลายทางต้องไม่ใช่ฐานข้อมูลเดียวกัน');
    redirect('index.php');
}

$pdo = Database::connection();

if (!Database::databaseExists($source) || !Database::databaseExists($target)) {
    flash_set('error', 'ไม่พบฐานข้อมูลที่เลือก');
    redirect('index.php');
}

$diffError = null;
$tables = [];
try {
    $tables = SchemaComparer::compare($pdo, $source, $target, [], $sourcePrefix, $targetPrefix);
} catch (Throwable $e) {
    $diffError = 'เกิดข้อผิดพลาดระหว่างเปรียบเทียบ: ' . $e->getMessage();
}

require __DIR__ . '/includes/partials/diff_table.php';

$pageTitle = "เปรียบเทียบ {$source} → {$target}";
require __DIR__ . '/includes/header.php';
?>
<div class="page-head">
    <h1>เปรียบเทียบโครงสร้าง: <code><?= h($source) ?></code> → <code><?= h($target) ?></code></h1>
</div>
<p class="muted">ตารางด้านล่างแสดงเฉพาะจุดที่ต่างกันจริง เลือกรายการที่ต้องการด้วย checkbox แล้วกด "ใช้การเปลี่ยนแปลงที่เลือก" เพื่อปรับ
<code><?= h($target) ?></code> ให้ตรงกับ <code><?= h($source) ?></code> — กด "ดู SQL" ในแต่ละแถวเพื่อตรวจสอบคำสั่งจริงก่อนได้เสมอ</p>

<div class="alert alert-warn">
    <strong>⚠ คำเตือน: การกระทำในหน้านี้ย้อนกลับไม่ได้</strong>
    <ul style="margin: 6px 0 0; padding-left: 20px;">
        <li><strong>สำรองข้อมูล (backup) ก่อนกด apply ทุกครั้ง</strong> — ไม่มีปุ่ม undo ในเครื่องมือนี้ โดยเฉพาะรายการที่ลบคอลัมน์/ตาราง (badge สีแดง)</li>
        <li>กด "ดู SQL" ตรวจสอบคำสั่งจริงทุกครั้งก่อนติ๊กเลือก โดยเฉพาะแถวที่มี badge "⚠ ตรวจสอบก่อนรัน" — เป็นคำสั่งที่ระบบ <em>เดา</em> วิธีแปลง/backfill ข้อมูลให้ ไม่รับประกันว่าถูกต้องกับข้อมูลจริงเสมอไป</li>
        <li>รายการที่มีหลายขั้นตอน (เช่น แปลงชนิดข้อมูล) ถ้าขั้นตอนกลางล้มเหลว ขั้นตอนก่อนหน้าที่รันไปแล้ว<strong>จะไม่ถูก rollback อัตโนมัติ</strong> ตรวจสอบสถานะตารางจริงหากเจอ error</li>
        <li>กด "ใช้การเปลี่ยนแปลงที่เลือก" แล้วระบบจะขอยืนยันอีกครั้งก่อนรันจริง แต่หลังจากยืนยันแล้วจะรันทันที ไม่มีการหน่วงเวลาให้เปลี่ยนใจ</li>
    </ul>
</div>
<?php if ($sourcePrefix !== '' || $targetPrefix !== ''): ?>
<p class="muted">จับคู่ตารางด้วย table prefix: ต้นทาง <code><?= h($sourcePrefix ?: '(ไม่มี)') ?></code> / ปลายทาง <code><?= h($targetPrefix ?: '(ไม่มี)') ?></code></p>
<?php endif; ?>

<?php if ($diffError): ?>
    <div class="alert alert-error"><?= h($diffError) ?></div>
<?php elseif (empty($tables)): ?>
    <div class="alert alert-success">โครงสร้างของทั้งสองฐานข้อมูลเหมือนกันทุกประการ ไม่พบความแตกต่าง</div>
<?php else: ?>

<?php foreach ($tables as $t): ?>
    <section class="card table-diff">
        <div class="table-diff-head">
            <h2>
                <?= h($t['name']) ?>
                <?php if ($t['status'] === 'only_source'): ?>
                    <span class="badge badge-warn">ไม่มีใน target</span>
                <?php elseif ($t['status'] === 'only_target'): ?>
                    <span class="badge badge-danger">ส่วนเกินใน target</span>
                <?php else: ?>
                    <span class="badge">โครงสร้างต่างกัน</span>
                <?php endif; ?>
            </h2>
            <div class="table-diff-actions">
                <label class="select-all-label"><input type="checkbox" class="select-all-in-section"> เลือกทั้งหมด</label>
                <button type="button" class="btn btn-primary btn-small apply-selected-btn" data-database="<?= h($target) ?>">ใช้การเปลี่ยนแปลงที่เลือก</button>
                <span class="section-status"></span>
            </div>
        </div>

        <?php if ($t['status'] === 'only_source'): ?>
            <?php
            render_diff_grid([[
                'type'      => 'missing_in_target',
                'item_name' => $t['target_table'],
                'attrs'     => [['label' => 'สถานะตาราง', 'source' => 'มีอยู่ใน ' . $source, 'target' => 'ยังไม่มีใน ' . $target, 'differs' => true]],
                'sql'       => [$t['create_sql']],
            ]], $target, 'ตาราง', ['สถานะตาราง']);
            ?>

        <?php elseif ($t['status'] === 'only_target'): ?>
            <?php
            render_diff_grid([[
                'type'      => 'missing_in_source',
                'item_name' => $t['target_table'],
                'attrs'     => [['label' => 'สถานะตาราง', 'source' => 'ไม่มีใน ' . $source, 'target' => 'มีอยู่ใน ' . $target, 'differs' => true]],
                'sql'       => [$t['drop_sql']],
                'danger'    => true,
            ]], $target, 'ตาราง', ['สถานะตาราง']);
            ?>

        <?php else: ?>
            <?php if (!empty($t['column_diffs'])): ?>
                <h3>คอลัมน์</h3>
                <?php render_diff_grid($t['column_diffs'], $target, 'คอลัมน์'); ?>
            <?php endif; ?>
            <?php if (!empty($t['index_diffs'])): ?>
                <h3>ดัชนี (Index)</h3>
                <?php render_diff_grid($t['index_diffs'], $target, 'ดัชนี'); ?>
            <?php endif; ?>
            <?php if (!empty($t['fk_diffs'])): ?>
                <h3>Foreign Key</h3>
                <?php render_diff_grid($t['fk_diffs'], $target, 'Foreign Key'); ?>
            <?php endif; ?>
            <?php if (!empty($t['option_diffs'])): ?>
                <h3>คุณสมบัติตาราง</h3>
                <?php render_diff_grid($t['option_diffs'], $target, 'รายการ', ['ค่า']); ?>
            <?php endif; ?>
        <?php endif; ?>
    </section>
<?php endforeach; ?>

<?php endif; ?>

<dialog id="sql-modal" class="sql-modal">
    <div class="sql-modal-head">
        <h3 id="sql-modal-title">SQL</h3>
        <button type="button" class="btn btn-small" id="sql-modal-close">ปิด ✕</button>
    </div>
    <div id="sql-modal-warning" class="alert alert-warn sql-modal-warning" hidden></div>
    <div id="sql-modal-body"></div>
</dialog>

<?php require __DIR__ . '/includes/footer.php'; ?>
