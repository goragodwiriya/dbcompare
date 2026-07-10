<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
Auth::requireLogin();

$error = null;
$databases = [];
try {
    $databases = Database::listDatabases();
} catch (Throwable $e) {
    $error = 'เชื่อมต่อฐานข้อมูลไม่สำเร็จ: ' . $e->getMessage();
}

$pageTitle = 'เปรียบเทียบโครงสร้างฐานข้อมูล';
require __DIR__ . '/includes/header.php';
?>
<h1>เปรียบเทียบโครงสร้างฐานข้อมูล</h1>
<p class="muted">เลือกฐานข้อมูลต้นทาง (source) และปลายทาง (target) บนเซิร์ฟเวอร์เดียวกัน ระบบจะสร้างคำสั่ง SQL แนะนำให้ตรวจสอบก่อน apply ทีละคำสั่งเสมอ</p>

<?php if ($error): ?>
    <div class="alert alert-error"><?= h($error) ?></div>
<?php else: ?>
<form method="get" action="compare.php" class="card">
    <div class="grid-2">
        <label>ฐานข้อมูลต้นทาง (source — โครงสร้างที่ถูกต้อง)
            <select name="source" id="source_db" required>
                <option value="">-- เลือก --</option>
                <?php foreach ($databases as $db): ?>
                    <option value="<?= h($db) ?>"><?= h($db) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>ฐานข้อมูลปลายทาง (target — จะถูกปรับให้เหมือน source)
            <select name="target" id="target_db" required>
                <option value="">-- เลือก --</option>
                <?php foreach ($databases as $db): ?>
                    <option value="<?= h($db) ?>"><?= h($db) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
    </div>
    <div class="grid-2">
        <div>
            <label>Table prefix ฝั่งต้นทาง (ไม่บังคับ)
                <input type="text" name="source_prefix" id="source_prefix" value="<?= h(config('table_prefix.source_default') ?? '') ?>" placeholder="เช่น shop1_">
            </label>
            <select id="source_prefix_suggest" class="prefix-suggest">
                <option value="">-- เลือก db ก่อนเพื่อดู prefix ที่พบ --</option>
            </select>
            <div id="source_table_hint" class="table-hint"></div>
        </div>
        <div>
            <label>Table prefix ฝั่งปลายทาง (ไม่บังคับ)
                <input type="text" name="target_prefix" id="target_prefix" value="<?= h(config('table_prefix.target_default') ?? '') ?>" placeholder="เช่น shop2_">
            </label>
            <select id="target_prefix_suggest" class="prefix-suggest">
                <option value="">-- เลือก db ก่อนเพื่อดู prefix ที่พบ --</option>
            </select>
            <div id="target_table_hint" class="table-hint"></div>
        </div>
    </div>
    <p class="muted">ถ้าสองฐานข้อมูลตั้งชื่อ prefix ตารางไม่เหมือนกัน (เช่น <code>shop1_orders</code> กับ <code>shop2_orders</code>) ให้กรอก prefix ของแต่ละฝั่งไว้ ระบบจะตัด prefix ออกแล้วจับคู่ตารางด้วยชื่อที่เหลือให้อัตโนมัติ ปล่อยว่างไว้ถ้าชื่อตารางตรงกันอยู่แล้ว
    เลือก database แล้วระบบจะแสดงรายชื่อตารางที่มีจริงและช่วยเดา prefix ให้อัตโนมัติ (เลือกจาก dropdown ด้านบนได้เลย)</p>
    <button type="submit" class="btn btn-primary">เปรียบเทียบโครงสร้าง</button>
</form>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
