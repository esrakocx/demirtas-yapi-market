<?php
use App\Core\Security;
$csrf = Security::csrfToken();
?>
<div class="topbar">
  <h2>Demo Talepleri (Pazarlama Sitesi)</h2>
  <span class="badge badge-blue">Toplam: <?= count($requests) ?> Talep</span>
</div>

<div class="card">
  <h3 style="margin-top:0;">İsteğe Bağlı E-posta Bildirimi</h3>
  <p style="color:#64748b;font-size:13px;margin-top:0;">
    Tanıtım sitesinden gelen her demo talebi otomatik olarak aşağıdaki tabloya kaydedilir.
    İsterseniz bir e-posta adresi tanımlayarak yeni taleplerin aynı zamanda e-postanıza da düşmesini sağlayabilirsiniz (boş bırakırsanız e-posta gönderilmez).
  </p>
  <form method="post" action="/demo-talepleri" class="form-row">
    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
    <input type="hidden" name="action" value="save_notify_email">
    <div class="form-group" style="flex:1;min-width:260px;">
      <label>Bildirim E-posta Adresi (opsiyonel)</label>
      <input type="email" name="notify_email" value="<?= e($notifyEmail) ?>" placeholder="Örn: satis@demirtasyapi.com">
    </div>
    <button type="submit" class="btn btn-amber">Kaydet</button>
  </form>
  <p style="font-size:12px;color:#64748b;margin-bottom:0;margin-top:10px;">
    <?php if ($resendConfigured): ?>
      <span class="badge badge-green">Resend API Aktif</span> Bildirimler SMTP gerekmeden doğrudan gönderilir.
    <?php else: ?>
      <span class="badge badge-amber">Sunucu mail() Yedeği</span> Bulut sunucularda (Fly.io vb.) güvenilir e-posta teslimatı için <code>RESEND_API_KEY</code> ortam değişkeni önerilir. E-posta gönderilemese bile tüm talepler tabloda eksiksiz saklanır.
    <?php endif; ?>
  </p>
</div>

<div class="card">
  <h3 style="margin-top:0;">Gelen Demo Talepleri</h3>
  <?php if (empty($requests)): ?>
    <p style="color:#64748b;">Henüz demo talebi gelmedi. <a href="https://santiyeakis-esrakocx.fly.dev/#demo" target="_blank" rel="noopener">Tanıtım sitesindeki formu</a> doldurarak test edebilirsiniz.</p>
  <?php else: ?>
  <table>
    <thead>
      <tr>
        <th>Tarih</th>
        <th>Firma Ünvanı</th>
        <th>Yetkili</th>
        <th>Telefon</th>
        <th>E-posta</th>
        <th>İl</th>
        <th>E-posta Bildirimi</th>
        <th>Durum</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($requests as $r): ?>
      <tr>
        <td><?= e($r['created_at']) ?></td>
        <td><strong><?= e($r['firma']) ?></strong></td>
        <td><?= e($r['yetkili']) ?></td>
        <td><a href="tel:<?= e($r['telefon']) ?>"><?= e($r['telefon']) ?></a></td>
        <td><a href="mailto:<?= e($r['eposta']) ?>"><?= e($r['eposta']) ?></a></td>
        <td><?= e($r['il']) ?></td>
        <td>
          <?php if ((int)$r['email_sent'] === 1): ?>
            <span class="badge badge-green">Gönderildi</span>
          <?php else: ?>
            <span class="badge badge-gray" title="<?= e($r['email_status'] ?? '') ?>"><?= e($r['email_status'] ?: 'Gönderilmedi') ?></span>
          <?php endif; ?>
        </td>
        <td>
          <form method="post" action="/demo-talepleri" style="display:inline;">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="update_status">
            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
            <select name="durum" onchange="this.form.submit()" style="padding:4px 8px;font-size:12px;">
              <option value="yeni" <?= $r['durum'] === 'yeni' ? 'selected' : '' ?>>Yeni</option>
              <option value="arandi" <?= $r['durum'] === 'arandi' ? 'selected' : '' ?>>Arandı</option>
              <option value="tamamlandi" <?= $r['durum'] === 'tamamlandi' ? 'selected' : '' ?>>Tamamlandı</option>
            </select>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>
