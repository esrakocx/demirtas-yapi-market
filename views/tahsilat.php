<?php
use App\Core\Rbac;
use App\Core\Security;
$csrf = Security::csrfToken();
$role = $currentUser['role'];
?>
<div class="topbar">
  <h2>Tahsilat, Ödeme & Çek Vade Takibi</h2>
</div>

<?php if (Rbac::can($role, 'tahsilat.create')): ?>
<div class="card">
  <h3 style="margin-top:0;">Yeni Tahsilat / Ödeme Kaydı</h3>
  <form method="post" action="/tahsilat" class="form-row">
    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
    <input type="hidden" name="action" value="create">
    <div class="form-group"><label>Cari Hesap</label>
      <select name="cari_id" required style="min-width:250px;">
        <?php foreach ($cariler as $c): ?><option value="<?= (int)$c['id'] ?>"><?= e($c['cari_kodu']) ?> — <?= e($c['unvan']) ?> (<?= e($c['doviz']) ?>)</option><?php endforeach; ?>
      </select>
    </div>
    <div class="form-group"><label>Yön</label>
      <select name="islem_yonu"><option value="tahsilat">Tahsilat (Müşteriden)</option><option value="odeme">Ödeme (Tedarikçiye)</option></select>
    </div>
    <div class="form-group"><label>Yöntem</label>
      <select name="yontem" id="yontem-select" onchange="document.getElementById('cek-fields').style.display = this.value === 'cek' ? 'flex' : 'none';">
        <option value="nakit">Nakit</option>
        <option value="havale_eft">Havale / EFT</option>
        <option value="kredi_karti">Kredi Kartı</option>
        <option value="cek">Çek</option>
      </select>
    </div>
    <div class="form-group"><label>Tarih</label><input type="date" name="islem_tarihi" value="<?= date('Y-m-d') ?>"></div>
    <div class="form-group"><label>Tutar</label><input type="number" step="0.01" name="tutar" required style="width:110px;"></div>
    <div class="form-group"><label>Döviz</label><select name="doviz"><option value="TRY">TRY</option><option value="EUR">EUR</option></select></div>
    <div class="form-group"><label>Kur</label><input type="number" step="0.0001" name="kur" value="1.0000" style="width:90px;"></div>
    <div class="form-group"><label>Açıklama</label><input name="aciklama" placeholder="Makbuz / dekont no"></div>

    <div id="cek-fields" class="form-row" style="display:none;width:100%;padding-top:8px;border-top:1px dashed #cbd5e1;">
      <div class="form-group"><label>Çek No</label><input name="cek_no" placeholder="Örn: 4589123"></div>
      <div class="form-group"><label>Banka</label><input name="banka" placeholder="Örn: Ziraat Bankası"></div>
      <div class="form-group"><label>Çek Vade Tarihi</label><input type="date" name="vade_tarihi" value="<?= date('Y-m-d', strtotime('+20 days')) ?>"></div>
    </div>

    <button type="submit" class="btn btn-amber">Kaydet</button>
  </form>
</div>
<?php endif; ?>

<div class="grid grid-2">
  <div class="card">
    <h3 style="margin-top:0;">Çek Portföyü & Vade Takibi</h3>
    <div class="table-scroll">
    <table>
      <thead><tr><th>Çek No</th><th>Cari</th><th>Banka</th><th>Vade</th><th class="num">Tutar</th><th>Durum</th></tr></thead>
      <tbody>
        <?php foreach ($cheques as $ck): ?>
        <tr>
          <td><code><?= e($ck['cek_no']) ?></code></td>
          <td><?= e($ck['unvan']) ?></td>
          <td><?= e($ck['banka']) ?></td>
          <td><?= e($ck['vade_tarihi']) ?></td>
          <td class="num"><?= format_money((float)$ck['tutar']) ?></td>
          <td>
            <?php if (Rbac::can($role, 'tahsilat.create')): ?>
            <form method="post" action="/tahsilat" style="display:inline-flex;gap:4px;">
              <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
              <input type="hidden" name="action" value="cek_status">
              <input type="hidden" name="cek_id" value="<?= (int)$ck['id'] ?>">
              <select name="durum" onchange="this.form.submit()" style="padding:3px 6px;font-size:12px;">
                <option value="portfoyde" <?= $ck['durum'] === 'portfoyde' ? 'selected' : '' ?>>Portföyde</option>
                <option value="tahsil_edildi" <?= $ck['durum'] === 'tahsil_edildi' ? 'selected' : '' ?>>Tahsil Edildi</option>
                <option value="karsiliksiz" <?= $ck['durum'] === 'karsiliksiz' ? 'selected' : '' ?>>Karşılıksız</option>
                <option value="ciro_edildi" <?= $ck['durum'] === 'ciro_edildi' ? 'selected' : '' ?>>Ciro Edildi</option>
              </select>
            </form>
            <?php else: ?>
              <span class="badge badge-blue"><?= e($ck['durum']) ?></span>
            <?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  </div>

  <div class="card">
    <h3 style="margin-top:0;">Son Tahsilat / Ödeme Hareketleri</h3>
    <div class="table-scroll">
    <table>
      <thead><tr><th>Makbuz</th><th>Tarih</th><th>Cari</th><th>Yöntem</th><th class="num">Tutar (TRY)</th></tr></thead>
      <tbody>
        <?php foreach ($collections as $col): ?>
        <tr>
          <td><code><?= e($col['makbuz_no']) ?></code></td>
          <td><?= e($col['islem_tarihi']) ?></td>
          <td><?= e($col['unvan']) ?></td>
          <td><span class="badge badge-gray"><?= e($col['yontem']) ?></span></td>
          <td class="num"><?= format_money((float)$col['tutar_try']) ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  </div>
</div>
