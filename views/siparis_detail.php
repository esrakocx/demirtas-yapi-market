<?php
use App\Core\Rbac;
use App\Core\Security;
$csrf = Security::csrfToken();
$role = $currentUser['role'];
?>
<div class="topbar">
  <h2>Sipariş Detayı: <?= e($order['siparis_no']) ?></h2>
  <a href="/siparisler" class="btn btn-outline">Tüm Siparişler</a>
</div>

<div class="card">
  <p>
    <strong>Müşteri:</strong> <a href="/cariler/<?= (int)$order['cari_id'] ?>"><?= e($order['unvan']) ?></a> |
    <strong>Depo:</strong> <?= e($order['depo_adi']) ?> |
    <strong>Durum:</strong> <span class="badge badge-blue"><?= e($order['durum']) ?></span> |
    <strong>Genel İskonto:</strong> %<?= number_format((float)$order['genel_iskonto_orani'], 2) ?> |
    <strong>Genel Toplam:</strong> <strong><?= format_money((float)$order['genel_toplam']) ?></strong>
  </p>
  <?php if (!empty($order['risk_uyari_notu'])): ?>
    <div class="flash flash-error"><?= e($order['risk_uyari_notu']) ?></div>
  <?php endif; ?>

  <?php if ($order['durum'] === 'patron_onayi_bekliyor' && Rbac::can($role, 'siparis.approve_risk')): ?>
    <form method="post" action="/siparisler/<?= (int)$order['id'] ?>" style="display:flex;gap:8px;">
      <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
      <button name="action" value="approve_risk" class="btn btn-amber">Risk Limitini Onayla (Sevke Aç)</button>
      <button name="action" value="reject_risk" class="btn btn-danger">Siparişi Reddet</button>
    </form>
  <?php endif; ?>
</div>

<div class="card">
  <h3 style="margin-top:0;">Sipariş Satırları & Kısmi Sevk</h3>
  <?php $canDispatch = in_array($order['durum'], ['onayli', 'kismi_sevk'], true) && Rbac::can($role, 'irsaliye.create'); ?>
  <form method="post" action="/siparisler/<?= (int)$order['id'] ?>">
    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
    <input type="hidden" name="action" value="dispatch">
    <div class="table-scroll">
    <table>
      <thead>
        <tr><th>Stok Kodu</th><th>Ürün</th><th>Giriş</th><th class="num">Sipariş (Baz)</th><th class="num">Sevk Edilen</th><th class="num">Kalan</th><th class="num">KDV</th><th class="num">Satır Toplam</th><?php if ($canDispatch): ?><th>Bu Sevk Miktarı</th><?php endif; ?></tr>
      </thead>
      <tbody>
        <?php foreach ($lines as $l):
          $kalan = max(0.0, round((float)$l['baz_miktar'] - (float)$l['sevk_edilen_baz_miktar'], 4));
        ?>
        <tr>
          <td><code><?= e($l['stok_kodu']) ?></code></td>
          <td><?= e($l['urun_adi']) ?></td>
          <td><?= number_format((float)$l['miktar'], 2, ',', '.') ?> <?= e($l['birim']) ?></td>
          <td class="num"><?= number_format((float)$l['baz_miktar'], 2, ',', '.') ?> <?= e($l['baz_birim']) ?></td>
          <td class="num"><?= number_format((float)$l['sevk_edilen_baz_miktar'], 2, ',', '.') ?></td>
          <td class="num"><strong><?= number_format($kalan, 2, ',', '.') ?></strong></td>
          <td class="num">%<?= number_format((float)$l['kdv_orani'], 0) ?></td>
          <td class="num"><?= format_money((float)$l['satir_toplam']) ?></td>
          <?php if ($canDispatch): ?>
          <td>
            <?php if ($kalan > 0): ?>
              <input type="number" step="0.01" min="0" max="<?= $kalan ?>" name="sevk_miktar[<?= (int)$l['id'] ?>]" value="<?= $kalan ?>" style="width:95px;">
            <?php else: ?>
              <span class="badge badge-green">Tam Sevk</span>
            <?php endif; ?>
          </td>
          <?php endif; ?>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <?php if ($canDispatch): ?>
      <div class="form-row" style="margin-top:12px;">
        <div class="form-group"><label>Sevk Tarihi</label><input type="date" name="sevk_tarihi" value="<?= date('Y-m-d') ?>"></div>
        <div class="form-group"><label>İrsaliye Notu</label><input name="notlar" placeholder="Kısmi sevk / araç plaka"></div>
        <button type="submit" class="btn btn-amber">İrsaliye Oluştur (Stoktan Düş)</button>
      </div>
    <?php endif; ?>
  </form>
</div>

<div class="card">
  <h3 style="margin-top:0;">Kesilen İrsaliyeler</h3>
  <?php if (empty($dispatches)): ?>
    <p style="color:#64748b;">Henüz irsaliye kesilmedi.</p>
  <?php else: ?>
  <div class="table-scroll">
  <table>
    <thead><tr><th>İrsaliye No</th><th>Sevk Tarihi</th><th>Durum</th><th>İşlem</th></tr></thead>
    <tbody>
      <?php foreach ($dispatches as $d): ?>
      <tr>
        <td><code><?= e($d['irsaliye_no']) ?></code></td>
        <td><?= e($d['sevk_tarihi']) ?></td>
        <td><?= (int)$d['faturalandi'] === 1 ? '<span class="badge badge-green">Faturalandı</span>' : '<span class="badge badge-amber">Fatura Bekliyor</span>' ?></td>
        <td>
          <?php if ((int)$d['faturalandi'] === 0 && Rbac::can($role, 'fatura.create')): ?>
            <form method="post" action="/siparisler/<?= (int)$order['id'] ?>" style="display:inline;">
              <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
              <input type="hidden" name="action" value="invoice_dispatch">
              <input type="hidden" name="irsaliye_id" value="<?= (int)$d['id'] ?>">
              <button type="submit" class="btn btn-sm btn-amber">İrsaliyeyi Faturala</button>
            </form>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php endif; ?>
</div>
