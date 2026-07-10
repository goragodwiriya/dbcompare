<?php
    /** @var string $pageTitle */
    $pageTitle = $pageTitle ?? 'DB Compare Tool';
?>
<!doctype html>
<html lang="th">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?php if (Auth::check()): ?><meta name="csrf-token" content="<?php echo h(csrf_token()) ?>"><?php endif; ?>
<title><?php echo h($pageTitle) ?> · DB Compare Tool</title>
<link rel="stylesheet" href="assets/style.css">
</head>
<body>
<div>
<?php if (Auth::check()): ?>
<header class="topbar">
    <div class="topbar-inner">
        <a class="brand" href="index.php">DB Compare Tool</a>
        <nav>
            <a href="index.php">เปรียบเทียบโครงสร้าง</a>
            <a href="data_convert.php">แปลง/ย้ายข้อมูล</a>
            <a href="logs.php">Audit Log</a>
        </nav>
        <div class="user-box">
            <span><?php echo h(Auth::username()) ?></span>
            <a href="logout.php" class="btn btn-small">ออกจากระบบ</a>
        </div>
    </div>
</header>
<?php endif; ?>
<main class="container">
<?php foreach (flash_get_all() as $f): ?>
    <div class="alert alert-<?php echo h($f['type']) ?>"><?php echo h($f['message']) ?></div>
<?php endforeach; ?>
