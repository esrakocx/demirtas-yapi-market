<?php
use App\Core\Rbac;
use App\Core\Security;
$csrf = Security::csrfToken();
$role = $currentUser['role'];
?>
<div class="topbar">
  <h2>Sipariş & Kısmi Sevk</h2>
</div>

<?php if (Rbac::can($role, 'siparis.create')): ?>
<div class="card">
  <h3 style="margin-top:0;">Yeni Satış Siparişi Oluştur</h3>
  <form method="post" action="/siparisler">
    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
    <div class="form-row" style="margin-bottom:14px;">
      <div class="form-group">
        <label>Müşteri</label>
        <select name="cari_id" required style="min-width:260px;">
          <option value="">Seçiniz...</option>
          <?php foreach ($customers as $c): ?>
            <option value="<?= (int)$c['id'] ?>">
              <?= e($c['cari_kodu']) ?> — <?= e($c['unvan']) ?>
              <?= $c['durum'] !== 'aktif' ? '[' . strtoupper($c['durum']) . ']' : '' ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group">
        <label>Sevk Deposu</label>
        <select name="warehouse_id">
          <?php foreach ($warehouses as $w): ?><option value="<?= (int)$w['id'] ?>"><?= e($w['name']) ?></option><?php endforeach; ?>
        </select>
      </div>
      <div class="form-group">
        <label>Genel İskonto (%)</label>
        <input type="number" step="0.01" min="0" max="100" name="genel_iskonto_orani" value="0" style="width:110px;">
      </div>
      <div class="form-group">
        <label>Not</label>
        <input type="text" name="notlar" placeholder="Teslimat notu">
      </div>
    </div>

    <div id="order-lines">
      <?php for ($r = 0; $r < 3; $r++): ?>
      <div class="form-row" style="margin-bottom:8px;">
        <div class="form-group">
          <label>Ürün <?= $r + 1 ?></label>
          <select name="urun_id[]" style="min-width:280px;">
            <option value="">-- Ürün Seç --</option>
            <?php foreach ($products as $p): ?>
              <option value="<?= (int)$p['id'] ?>"><?= e($p['stok_kodu']) ?> — <?= e($p['urun_adi']) ?> (<?= e($p['birim']) ?> | %<?= (int)$p['kdv_orani'] ?> KDV | <?= $p['satis_fiyati'] ? number_format((float)$p['satis_fiyati'], 2) . ' TL' : 'Fiyatsız' ?>)</option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group"><label>Miktar</label><input type="number" step="0.01" name="miktar[]" style="width:90px;" placeholder="0"></div>
        <div class="form-group"><label>Birim (Örn: TORBA, KG, TON)</label><input type="text" name="birim[]" style="width:110px;" placeholder="Varsayılan"></div>
        <div class="form-group"><label>Özel Fiyat (ops.)</label><input type="number" step="0.01" name="birim_fiyat[]" style="width:100px;" placeholder="Kart fiyatı"></div>
        <div class="form-group"><label>Satır İsk. (%)</label><input type="number" step="0.01" name="satir_iskonto[]" value="0" style="width:90px;"></div>
      </div>
      <?php endfor; ?>
    </div>
    <button type="submit" class="btn btn-amber" style="margin-top:8px;">Siparişi Kaydet</button>
  </form>
</div>
<?php endif; ?>

<div class="card">
  <div class="table-scroll">
  <table>
    <thead>
      <tr><th>Sipariş No</th><th>Tarih</th><th>Müşteri</th><th>Depo</th><th>Kaynak</th><th>Durum</th><th class="num">Genel Toplam</th><th>Detay</th></tr>
    </thead>
    <tbody>
      <?php foreach ($orders as $o): ?>
      <tr>
        <td><a href="/siparisler/<?= (int)$o['id'] ?>"><strong><?= e($o['siparis_no']) ?></strong></a></td>
        <td><?= e($o['siparis_tarihi']) ?></td>
        <td><?= e($o['unvan']) ?></td>
        <td><?= e($o['depo_adi']) ?></td>
        <td><span class="badge badge-gray"><?= e(strtoupper($o['kaynak'])) ?></span></td>
        <td>
          <?php if ($o['durum'] === 'patron_onayi_bekliyor'): ?><span class="badge badge-red">Patron Onayı Bekliyor</span>
          <?php elseif ($o['durum'] === 'tamamlandi'): ?><span class="badge badge-green">Tamamlandı</span>
          <?php elseif ($o['durum'] === 'kismi_sevk'): ?><span class="badge badge-amber">Kısmi Sevk</span>
          <?php elseif ($o['durum'] === 'reddedildi'): ?><span class="badge badge-red">Reddedildi</span>
          <?php else: ?><span class="badge badge-blue">Onaylı</span><?php endif; ?>
        </td>
        <td class="num"><strong><?= format_money((float)$o['genel_toplam']) ?></strong></td>
        <td><a href="/siparisler/<?= (int)$o['id'] ?>" class="btn btn-sm btn-outline">Yönet</a></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</div>
