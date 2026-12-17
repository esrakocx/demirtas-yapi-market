<?php
use App\Core\Security;
$csrf = Security::csrfToken();
?>
<div class="login-box">
  <div class="card">
    <div style="border-left:4px solid #f59e0b; padding-left:12px; margin-bottom:18px;">
      <h2 style="margin:0;color:#0f213d;">Demirtaş Yapı Market</h2>
      <div style="color:#64748b;font-size:13px;">Ön Muhasebe, Stok ve Saha Satış Sistemi</div>
    </div>
    <form method="post" action="/login" style="display:flex;flex-direction:column;gap:12px;">
      <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
      <div class="form-group">
        <label>Kullanıcı Adı</label>
        <input type="text" name="username" required autofocus placeholder="patron / muhasebe / depo / satisci">
      </div>
      <div class="form-group">
        <label>Parola</label>
        <input type="password" name="password" required>
      </div>
      <button type="submit" class="btn btn-amber">Giriş Yap</button>
    </form>
  </div>

  <div class="card">
    <strong style="font-size:13px;">Değerlendirme İçin Hazır Roller (Test Kullanıcıları)</strong>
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
