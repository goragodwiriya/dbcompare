<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
Auth::requireLogin();

$lines = AuditLog::tail(300);
$pageTitle = 'Audit Log';
require __DIR__ . '/includes/header.php';

function parseLogLine(string $line): ?array
{
    if (!preg_match('/^\[([^\]]+)\]\s+user=(\S+)\s+ip=(\S+)\s+action=(\S+)\s+database=(\S+)\s+status=(\S+)\s+detail=(.*)$/', $line, $m)) {
        return null;
    }
    return [
        'time'     => $m[1],
        'user'     => $m[2],
        'ip'       => $m[3],
        'action'   => $m[4],
        'database' => $m[5],
        'status'   => $m[6],
        'detail'   => $m[7],
    ];
}

$statusIcons = ['success' => '✓', 'failed' => '✗', 'blocked_multi_statement' => '⊘', 'blocked_disallowed' => '⊘'];
$statusClasses = ['success' => 'log-success', 'failed' => 'log-failed', 'blocked_multi_statement' => 'log-blocked', 'blocked_disallowed' => 'log-blocked'];
?>
<h1>Audit Log</h1>
<p class="muted">บันทึกการเข้าสู่ระบบและคำสั่งที่ถูกรันทั้งหมดผ่านเครื่องมือนี้ (300 รายการล่าสุด)</p>
<div class="card">
    <table class="log-table">
        <thead>
            <tr>
                <th>Time</th>
                <th>User</th>
                <th>IP</th>
                <th>Action</th>
                <th>Database</th>
                <th style="width:50px;text-align:center;">Status</th>
                <th>Detail</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach (array_reverse($lines) as $line): ?>
                <?php $entry = parseLogLine($line); ?>
                <?php if ($entry): ?>
                    <tr class="<?= $statusClasses[$entry['status']] ?? '' ?>">
                        <td class="log-time"><?= h($entry['time']) ?></td>
                        <td class="log-user" title="<?= h($entry['ip']) ?>"><?= h($entry['user']) ?></td>
                        <td class="log-ip" title="<?= h($entry['ip']) ?>"><?= h(substr($entry['ip'], 0, 12)) ?></td>
                        <td class="log-action" style="font-weight:600;"><?= h($entry['action']) ?></td>
                        <td class="log-db"><code><?= h($entry['database']) ?></code></td>
                        <td class="log-status" title="<?= h($entry['status']) ?>"><?= $statusIcons[$entry['status']] ?? '?' ?></td>
                        <td class="log-detail"><?= h($entry['detail']) ?></td>
                    </tr>
                <?php else: ?>
                    <tr class="log-parse-error">
                        <td colspan="7" style="color:var(--muted);font-size:0.85em;">ไม่สามารถแยกวิเคราะห์: <?= h($line) ?></td>
                    </tr>
                <?php endif; ?>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
