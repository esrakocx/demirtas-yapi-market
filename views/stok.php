<?php
use App\Core\Rbac;
use App\Core\Security;
$csrf = Security::csrfToken();
$role = $currentUser['role'];
?>
<div class="topbar">
  <h2>Stok & Depolar (Merkez + OSB)</h2>
</div>

<div class="card">
  <form method="get" action="/stok" class="form-row">
    <div class="form-group">
      <label>Ürün Ara (Kod, Ad, Barkod)</label>
      <input type="text" name="q" value="<?= e($q ?? '') ?>" placeholder="Örn: Çimento, CMN-0001">
    </div>
    <div class="form-group">
      <label>Geriye Dönük Tarih (O günkü stok)</label>
      <input type="date" name="tarih" value="<?= e($asOf ?? '') ?>">
    </div>
    <div class="form-group">
      <label><input type="checkbox" name="kritik" value="1" <?= $onlyCritical ? 'checked' : '' ?>> Sadece Kritik Stoklar</label>
    </div>
    <button type="submit" class="btn">Sorgula</button>
    <a href="/stok" class="btn btn-outline">Temizle</a>
  </form>
</div>

<?php if (Rbac::can($role, 'stok.transfer')): ?>
<div class="grid grid-2">
  <div class="card">
    <h3 style="margin-top:0;">Depolar Arası Transfer</h3>
    <form method="post" action="/stok" class="form-row">
      <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
      <input type="hidden" name="action" value="transfer">
      <div class="form-group"><label>Ürün</label>
        <select name="urun_id" required style="max-width:220px;">
          <?php foreach ($products as $p): ?>
            <option value="<?= (int)$p['id'] ?>"><?= e($p['stok_kodu']) ?> — <?= e($p['urun_adi']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group"><label>Kaynak</label>
        <select name="from_warehouse_id">
          <?php foreach ($warehouses as $w): ?><option value="<?= (int)$w['id'] ?>"><?= e($w['name']) ?></option><?php endforeach; ?>
        </select>
      </div>
      <div class="form-group"><label>Hedef</label>
        <select name="to_warehouse_id">
          <?php foreach (array_reverse($warehouses) as $w): ?><option value="<?= (int)$w['id'] ?>"><?= e($w['name']) ?></option><?php endforeach; ?>
        </select>
      </div>
      <div class="form-group"><label>Miktar</label><input type="number" step="0.01" name="quantity" required style="width:90px;"></div>
      <div class="form-group"><label>Not</label><input name="note" placeholder="Sevk sebebi"></div>
      <button type="submit" class="btn btn-amber">Transfer Et</button>
    </form>
  </div>

  <div class="card">
    <h3 style="margin-top:0;">Sayım / Stok Hareketi Düzeltme</h3>
    <form method="post" action="/stok" class="form-row">
      <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
      <input type="hidden" name="action" value="adjust">
      <div class="form-group"><label>Ürün</label>
        <select name="urun_id" required style="max-width:220px;">
          <?php foreach ($products as $p): ?>
            <option value="<?= (int)$p['id'] ?>"><?= e($p['stok_kodu']) ?> — <?= e($p['urun_adi']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group"><label>Depo</label>
        <select name="warehouse_id">
          <?php foreach ($warehouses as $w): ?><option value="<?= (int)$w['id'] ?>"><?= e($w['name']) ?></option><?php endforeach; ?>
        </select>
      </div>
      <div class="form-group"><label>Fark (+/-)</label><input type="number" step="0.01" name="delta" required style="width:90px;" placeholder="+10 / -5"></div>
      <div class="form-group"><label>Gerekçe</label><input name="reason" required placeholder="Sayım farkı"></div>
      <button type="submit" class="btn">Kaydet</button>
    </form>
  </div>
</div>
<?php endif; ?>

<div class="card">
  <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;">
    <h3 style="margin:0;">Ürün Stok Listesi</h3>
    <span class="badge badge-blue">Toplam: <?= count($products) ?> ürün</span>
  </div>
  <div class="table-scroll">
  <table>
    <thead>
      <tr><th>Stok Kodu</th><th>Ürün Adı</th><th>Birim (Çevrim)</th><th class="num">Satış (KDV Hariç)</th><th class="num">KDV</th><th class="num">Merkez</th><th class="num">OSB</th><th class="num">Toplam</th><th class="num">Kritik</th></tr>
    </thead>
    <tbody>
      <?php foreach ($products as $p):
        $isCrit = (float)$p['kritik_stok'] > 0 && (float)$p['toplam_stok'] <= (float)$p['kritik_stok'];
      ?>
      <tr>
        <td><code><?= e($p['stok_kodu']) ?></code></td>
        <td><?= e($p['urun_adi']) ?> <?= (int)$p['aktif'] === 0 ? '<span class="badge badge-gray">PASİF</span>' : '' ?></td>
        <td><?= e($p['birim']) ?> <?= $p['alt_birim'] ? "<small style='color:#64748b;'>(1 / {$p['cevrim_katsayisi']} {$p['alt_birim']})</small>" : '' ?></td>
        <td class="num"><?= $p['satis_fiyati'] !== null ? format_money((float)$p['satis_fiyati']) : '-' ?></td>
        <td class="num">%<?= number_format((float)$p['kdv_orani'], 0) ?></td>
        <td class="num"><?= number_format((float)$p['merkez_stok'], 2, ',', '.') ?></td>
        <td class="num"><?= number_format((float)$p['osb_stok'], 2, ',', '.') ?></td>
        <td class="num"><strong><?= number_format((float)$p['toplam_stok'], 2, ',', '.') ?></strong> <?= $isCrit ? '<span class="badge badge-red">KRİTİK</span>' : '' ?></td>
        <td class="num"><?= number_format((float)$p['kritik_stok'], 0, ',', '.') ?></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</div>

<div class="card">
  <h3 style="margin-top:0;">Son 25 Stok Hareketi</h3>
  <div class="table-scroll">
  <table>
    <thead><tr><th>Tarih</th><th>Depo</th><th>Ürün</th><th>Tür</th><th class="num">Miktar Değişimi</th><th>Açıklama</th></tr></thead>
    <tbody>
      <?php foreach ($movements as $mv): ?>
      <tr>
        <td><?= e($mv['created_at']) ?></td>
        <td><?= e($mv['depo_adi']) ?></td>
        <td><?= e($mv['stok_kodu']) ?> — <?= e($mv['urun_adi']) ?></td>
        <td><span class="badge badge-blue"><?= e($mv['hareket_turu']) ?></span></td>
        <td class="num" style="color:<?= $mv['miktar_degisimi'] < 0 ? '#dc2626' : '#16a34a' ?>;font-weight:600;"><?= number_format((float)$mv['miktar_degisimi'], 2, ',', '.') ?></td>
        <td><?= e($mv['aciklama'] ?? '-') ?></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</div>
