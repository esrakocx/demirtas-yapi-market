<?php
use App\Core\Security;
$csrf = Security::csrfToken();
?>
<div class="login-page">
  <section class="login-aside">
    <div>
      <div class="login-logo">Demirtaş Yapı<small>Ön Muhasebe & Saha ERP</small></div>
      <h1>Operasyonunuzu tek ekrandan yönetin.</h1>
      <p>Cari hesaplar, stok, sipariş, sevkiyat, tahsilat ve yönetim raporları için güvenli çalışma alanı.</p>
    </div>
    <div>
      <div class="login-feature">Rol bazlı yetkilendirme</div>
      <div class="login-feature">Kalıcı ve denetlenebilir işlem kayıtları</div>
      <div class="login-feature">Salt-okunur yönetici sorgu asistanı</div>
    </div>
  </section>
  <main class="login-content">
  <div class="login-box">
    <div class="card login-card">
      <h2 class="login-title">Hoş geldiniz</h2>
      <p class="login-subtitle">Devam etmek için kullanıcı bilgilerinizle giriş yapın.</p>
      <form method="post" action="/login" style="display:flex;flex-direction:column;gap:14px;">
        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
        <div class="form-group">
          <label>Kullanıcı adı</label>
          <input type="text" name="username" required autofocus autocomplete="username" placeholder="Örn. patron">
        </div>
        <div class="form-group">
          <label>Parola</label>
          <input type="password" name="password" required autocomplete="current-password" placeholder="Parolanızı girin">
        </div>
        <button type="submit" class="btn btn-amber">Güvenli giriş yap</button>
      </form>
    </div>

  <div class="card demo-card">
    <strong>Değerlendirme için deneme kullanıcıları</strong>
    <div style="font-size:12px;color:#667995;margin-top:4px;">Her rolün erişim seviyesini ayrı ayrı deneyebilirsiniz.</div>
    <table style="margin-top:8px;">
      <thead><tr><th>Rol</th><th>Kullanıcı Adı</th><th>Parola</th></tr></thead>
      <tbody>
        <tr><td>Patron</td><td><code>patron</code></td><td><code>Patron123!</code></td></tr>
        <tr><td>Muhasebe</td><td><code>muhasebe</code></td><td><code>Muhasebe123!</code></td></tr>
        <tr><td>Depo</td><td><code>depo</code></td><td><code>Depo123!</code></td></tr>
        <tr><td>Satışçı</td><td><code>satisci</code></td><td><code>Satis123!</code></td></tr>
      </tbody>
    </table>
  </div>
  </div>
  </main>
</div>
