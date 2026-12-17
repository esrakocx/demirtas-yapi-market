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
  <link rel="stylesheet" href="/assets/app.css">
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
    <?php if (Rbac::can($role, 'dashboard.view')): ?>
      <a class="nav-link <?= $uri === '/dashboard' ? 'active' : '' ?>" href="/dashboard">Patron Paneli</a>
    <?php endif; ?>
    <?php if (Rbac::can($role, 'cariler.view')): ?>
      <a class="nav-link <?= str_starts_with($uri, '/cariler') ? 'active' : '' ?>" href="/cariler">Cari Hesaplar</a>
    <?php endif; ?>
    <?php if (Rbac::can($role, 'stok.view')): ?>
      <a class="nav-link <?= str_starts_with($uri, '/stok') ? 'active' : '' ?>" href="/stok">Stok & Depolar</a>
    <?php endif; ?>
    <?php if (Rbac::can($role, 'siparis.view')): ?>
      <a class="nav-link <?= str_starts_with($uri, '/siparisler') ? 'active' : '' ?>" href="/siparisler">Sipariş & Sevk</a>
    <?php endif; ?>
    <?php if (Rbac::can($role, 'fatura.view')): ?>
      <a class="nav-link <?= str_starts_with($uri, '/faturalar') ? 'active' : '' ?>" href="/faturalar">Faturalar & e-Fatura</a>
    <?php endif; ?>
    <?php if (Rbac::can($role, 'tahsilat.view')): ?>
      <a class="nav-link <?= str_starts_with($uri, '/tahsilat') ? 'active' : '' ?>" href="/tahsilat">Tahsilat & Çek</a>
    <?php endif; ?>
    <?php if (Rbac::can($role, 'import.run')): ?>
      <a class="nav-link <?= str_starts_with($uri, '/import') ? 'active' : '' ?>" href="/import">Excel Veri Aktarımı</a>
    <?php endif; ?>
    <?php if (Rbac::can($role, 'assistant.query')): ?>
      <a class="nav-link <?= str_starts_with($uri, '/assistant') ? 'active' : '' ?>" href="/assistant">Yapay Zekâ Asistanı</a>
    <?php endif; ?>
    <?php if (Rbac::can($role, 'audit.view')): ?>
      <a class="nav-link <?= str_starts_with($uri, '/audit') ? 'active' : '' ?>" href="/audit">İşlem Kayıtları</a>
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
    <?php if (!empty($flash)): ?>
      <div class="flash flash-<?= e($flash['type']) ?>"><?= e($flash['message']) ?></div>
    <?php endif; ?>
    <?= $content ?>
  </main>
</div>
<?php else: ?>
  <main class="main">
    <?php if (!empty($flash)): ?>
      <div class="flash flash-<?= e($flash['type']) ?>" style="max-width:480px;margin:16px auto;"><?= e($flash['message']) ?></div>
    <?php endif; ?>
    <?= $content ?>
  </main>
<?php endif; ?>
</body>
</html>
