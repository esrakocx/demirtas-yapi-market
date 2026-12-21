<?php
use App\Core\Rbac;
use App\Core\Security;
$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$csrf = Security::csrfToken();
?>
<!doctype html>
<html lang="tr">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Demirtaş Yapı Market — Ön Muhasebe & Saha Satış</title>
  <link rel="stylesheet" href="/assets/app.css?v=20261221-ux5">
  <script defer src="/assets/table-tools.js?v=20261221-ux5"></script>
</head>
<body>
<?php if (!empty($currentUser)): ?>
<div class="app-shell">
  <aside class="sidebar">
    <div class="brand">
      <h1>Demirtaş Yapı</h1>
      <small>Ön Muhasebe & Saha ERP</small>
    </div>
    <?php $role = $currentUser['role']; ?>
    <div class="nav-caption">OPERASYON</div>
    <?php if (Rbac::can($role, 'dashboard.view')): ?>
      <a class="nav-link <?= $uri === '/dashboard' ? 'active' : '' ?>" href="/dashboard"><span class="nav-icon">⌂</span>Patron Paneli</a>
    <?php endif; ?>
    <?php if (Rbac::can($role, 'cariler.view')): ?>
      <a class="nav-link <?= str_starts_with($uri, '/cariler') ? 'active' : '' ?>" href="/cariler"><span class="nav-icon">◫</span>Cari Hesaplar</a>
    <?php endif; ?>
    <?php if (Rbac::can($role, 'stok.view')): ?>
      <a class="nav-link <?= str_starts_with($uri, '/stok') ? 'active' : '' ?>" href="/stok"><span class="nav-icon">▦</span>Stok & Depolar</a>
    <?php endif; ?>
    <?php if (Rbac::can($role, 'siparis.view')): ?>
      <a class="nav-link <?= str_starts_with($uri, '/siparisler') ? 'active' : '' ?>" href="/siparisler"><span class="nav-icon">↗</span>Sipariş & Sevk</a>
    <?php endif; ?>
    <?php if (Rbac::can($role, 'fatura.view')): ?>
      <a class="nav-link <?= str_starts_with($uri, '/faturalar') ? 'active' : '' ?>" href="/faturalar"><span class="nav-icon">▤</span>Faturalar & e-Fatura</a>
    <?php endif; ?>
    <?php if (Rbac::can($role, 'tahsilat.view')): ?>
      <a class="nav-link <?= str_starts_with($uri, '/tahsilat') ? 'active' : '' ?>" href="/tahsilat"><span class="nav-icon">₺</span>Tahsilat & Çek</a>
    <?php endif; ?>
    <div class="nav-caption nav-caption-secondary">YÖNETİM</div>
    <?php if (Rbac::can($role, 'import.run')): ?>
      <a class="nav-link <?= str_starts_with($uri, '/import') ? 'active' : '' ?>" href="/import"><span class="nav-icon">⇩</span>Excel Veri Aktarımı</a>
    <?php endif; ?>
    <?php if (Rbac::can($role, 'assistant.query')): ?>
      <a class="nav-link <?= str_starts_with($uri, '/assistant') ? 'active' : '' ?>" href="/assistant"><span class="nav-icon">✦</span>Yapay Zekâ Asistanı</a>
    <?php endif; ?>
    <?php if (Rbac::can($role, 'demo.view')): ?>
      <a class="nav-link <?= str_starts_with($uri, '/demo-talepleri') ? 'active' : '' ?>" href="/demo-talepleri"><span class="nav-icon">✉</span>Demo Talepleri</a>
    <?php endif; ?>
    <?php if (Rbac::can($role, 'audit.view')): ?>
      <a class="nav-link <?= str_starts_with($uri, '/audit') ? 'active' : '' ?>" href="/audit"><span class="nav-icon">◷</span>İşlem Kayıtları</a>
    <?php endif; ?>

    <div class="sidebar-footer">
      <div><strong><?= e($currentUser['full_name']) ?></strong></div>
      <div>Rol: <span class="badge badge-amber"><?= e(strtoupper($role)) ?></span></div>
      <form method="post" action="/logout" style="margin-top:10px;">
        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
        <button type="submit" class="btn btn-sm btn-outline" style="width:100%;">Çıkış Yap</button>
      </form>
    </div>
  </aside>
  <main class="main">
    <header class="workspace-header">
      <div><span class="workspace-dot"></span><span>Canlı çalışma alanı</span></div>
      <div><?= e(date('d.m.Y')) ?> <span class="workspace-separator">•</span> <?= e($currentUser['full_name']) ?></div>
    </header>
    <?php if (!empty($flash)): ?>
      <div class="flash flash-<?= e($flash['type']) ?>"><?= e($flash['message']) ?></div>
    <?php endif; ?>
    <?= $content ?>
  </main>
</div>
<?php else: ?>
  <div class="guest-shell">
    <?php if (!empty($flash)): ?>
      <div class="flash flash-<?= e($flash['type']) ?>" style="max-width:480px;margin:16px auto;"><?= e($flash['message']) ?></div>
    <?php endif; ?>
    <?= $content ?>
  </div>
<?php endif; ?>
</body>
</html>
