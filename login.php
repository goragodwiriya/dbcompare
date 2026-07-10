<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

if (Auth::check()) {
    redirect('index.php');
}

$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    if (Auth::isLockedOut()) {
        $error = 'มีการล็อกอินผิดพลาดหลายครั้งเกินไป กรุณารออีก ' . Auth::secondsUntilUnlock() . ' วินาทีแล้วลองใหม่';
    } else {
        $username = trim((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');

        if (Auth::attempt($username, $password)) {
            redirect('index.php');
        }
        $error = 'ชื่อผู้ใช้หรือรหัสผ่านไม่ถูกต้อง';
    }
}

$pageTitle = 'เข้าสู่ระบบ';
require __DIR__ . '/includes/header.php';
?>
<div class="login-wrap">
    <form method="post" class="card login-card" autocomplete="off">
        <h1>เข้าสู่ระบบ</h1>
        <p class="muted">DB Compare &amp; Migration Tool</p>
        <p class="muted" style="font-size: 0.85em; margin-top: -10px;">กรอกบัญชี MySQL ของคุณเอง — ระบบจะเชื่อมต่อจริงเพื่อยืนยันตัวตน</p>
        <?php if ($error): ?><div class="alert alert-error"><?= h($error) ?></div><?php endif; ?>
        <?= csrf_field() ?>
        <label>MySQL Username
            <input type="text" name="username" required autofocus>
        </label>
        <label>MySQL Password
            <input type="password" name="password" required>
        </label>
        <button type="submit" class="btn btn-primary btn-block">เข้าสู่ระบบ</button>
    </form>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
