<?php
declare(strict_types=1);

/**
 * แสดง diff หนึ่งประเภท (เช่น คอลัมน์ทั้งหมดของตาราง users) เป็นตารางแบบ phpMyAdmin
 * โดย highlight เฉพาะ attribute ที่ต่างกันจริง พร้อม checkbox ต่อแถวสำหรับเลือก apply เป็นชุด
 * ผ่าน AJAX (ดู assets/app.js) — แต่ละแถวมี data-database/data-statements ให้ JS อ่านไปยิง apply_batch.php
 *
 * $diffs: array ของ diff item ที่มี keys: type, item_name, attrs (array ของ [label,source,target,differs]), sql (array), danger?
 * $attrHeaders: ถ้าไม่ระบุ จะดึงหัวคอลัมน์จาก attrs ของแถวแรก (ใช้กับ column/index/fk ที่ attribute schema เหมือนกันทุกแถว)
 *               ถ้าระบุ (เช่น ['ค่า']) จะบังคับใช้หัวคอลัมน์นี้แทน (ใช้กับ option diff ที่แต่ละแถว attribute ไม่เหมือนกัน)
 */
function render_diff_grid(array $diffs, string $targetDb, string $nameHeader, ?array $attrHeaders = null): void
{
    if (empty($diffs)) {
        return;
    }

    $headers = $attrHeaders ?? array_column($diffs[0]['attrs'], 'label');

    $statusLabel = ['missing_in_target' => 'จะเพิ่ม', 'missing_in_source' => 'จะลบ', 'changed' => 'ต่างกัน'];
    $statusClass = ['missing_in_target' => 'status-add', 'missing_in_source' => 'status-drop', 'changed' => 'status-change'];
    ?>
    <div class="diff-table-wrap">
    <table class="diff-grid">
        <thead>
            <tr>
                <th class="col-check"><input type="checkbox" class="select-all-in-grid" title="เลือกทั้งหมดในตารางนี้"></th>
                <th><?= h($nameHeader) ?></th>
                <th>สถานะ</th>
                <?php foreach ($headers as $h): ?><th><?= h($h) ?></th><?php endforeach; ?>
                <th>SQL</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($diffs as $diff): ?>
            <?php
            $rowId = 'row_' . bin2hex(random_bytes(5));
            $statements = $diff['sql'];
            $statementsJson = json_encode($statements, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $danger = !empty($diff['danger']);
            $risky = !empty($diff['risky']);
            $displayType = $risky ? 'risky' : $diff['type'];
            $statusLabel['risky'] = 'ตรวจสอบก่อนรัน';
            $statusClass['risky'] = 'status-risky';
            ?>
            <tr id="<?= $rowId ?>" class="diff-row <?= $danger ? 'diff-row-danger' : '' ?>"
                data-database="<?= h($targetDb) ?>"
                data-statements="<?= h($statementsJson) ?>"
                data-item-name="<?= h($nameHeader . ': ' . $diff['item_name']) ?>"
                <?= $risky ? 'data-risky-note="' . h($diff['risky_note'] ?? '') . '"' : '' ?>>
                <td><input type="checkbox" class="row-select"></td>
                <td><code><?= h($diff['item_name']) ?></code></td>
                <td><span class="status-badge <?= h($statusClass[$displayType] ?? '') ?>"><?= h($statusLabel[$displayType] ?? $diff['type']) ?></span></td>
                <?php foreach ($diff['attrs'] as $attr): ?>
                    <td class="<?= $attr['differs'] ? 'attr-diff' : '' ?>">
                        <?php if (!$attr['differs']): ?>
                            <span class="muted"><?= $attr['target'] !== null ? h((string) $attr['target']) : '–' ?></span>
                        <?php else: ?>
                            <span class="attr-old"><?= $attr['target'] !== null ? h((string) $attr['target']) : '(ไม่มี)' ?></span>
                            <span class="attr-arrow">→</span>
                            <span class="attr-new"><?= $attr['source'] !== null ? h((string) $attr['source']) : '(จะถูกลบ)' ?></span>
                        <?php endif; ?>
                    </td>
                <?php endforeach; ?>
                <td class="col-sql">
                    <button type="button" class="btn btn-small view-sql-btn"><?= count($statements) > 1 ? 'ดู SQL (' . count($statements) . ' ขั้นตอน)' : 'ดู SQL' ?></button>
                    <span class="row-result"></span>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php
}
