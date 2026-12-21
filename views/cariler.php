<?php
use App\Core\Rbac;
use App\Core\Security;
$csrf = Security::csrfToken();
$role = $currentUser['role'];
?>
<div class="topbar">
  <h2>Cari Hesaplar</h2>
  <div style="display:flex;gap:8px;align-items:center;">
    <span class="badge badge-blue">EUR Kur: <?= number_format((float)$eur['forex_selling'], 4, ',', '.') ?> TL (<?= e($eur['source']) ?>)</span>
    <?php if (Rbac::can($role, 'cariler.fx')): ?>
    <form method="post" action="/cariler" style="display:inline;">
      <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
      <button name="action" value="refresh_tcmb" class="btn btn-sm btn-outline">TCMB Kur Güncelle</button>
    </form>
    <?php endif; ?>
  </div>
</div>

<div style="margin-bottom:14px;display:flex;gap:8px;">
  <a href="/cariler?tab=liste" class="btn btn-sm <?= $tab === 'liste' ? 'btn-amber' : 'btn-outline' ?>">Cari Listesi (<?= count($cariler) ?>)</a>
  <?php if ($aging !== null): ?>
    <a href="/cariler?tab=yaslandirma" class="btn btn-sm <?= $tab === 'yaslandirma' ? 'btn-amber' : 'btn-outline' ?>">Yaşlandırma Raporu (<?= count($aging['rows']) ?>)</a>
  <?php endif; ?>
</div>

<?php if ($tab === 'yaslandirma' && $aging !== null): ?>
<div class="card">
  <h3 style="margin-top:0;">Açık Alacaklar Yaşlandırma Raporu (0-30, 31-60, 61-90, 90+ Gün)</h3>
  <div class="table-scroll">
  <table>
    <thead>
      <tr><th>Kod</th><th>Ünvan</th><th class="num">Vadesi Gelmemiş</th><th class="num">0-30 Gün</th><th class="num">31-60 Gün</th><th class="num">61-90 Gün</th><th class="num">90+ Gün</th><th class="num">Toplam Açık</th></tr>
    </thead>
    <tbody>
      <?php foreach ($aging['rows'] as $row): $ag = $row['aging']; ?>
      <tr>
        <td><?= e($row['cari_kodu']) ?></td>
        <td><a href="/cariler/<?= (int)$row['cari_id'] ?>"><?= e($row['unvan']) ?></a></td>
        <td class="num"><?= format_money($ag['vadesi_gelmemis']) ?></td>
        <td class="num"><?= format_money($ag['0_30']) ?></td>
        <td class="num"><?= format_money($ag['31_60']) ?></td>
        <td class="num"><?= format_money($ag['61_90']) ?></td>
        <td class="num" style="color:#dc2626;font-weight:600;"><?= format_money($ag['90_plus']) ?></td>
        <td class="num"><strong><?= format_money($ag['toplam_acik_alacak']) ?></strong></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</div>
<?php else: ?>

<div class="card">
  <form method="get" action="/cariler" class="form-row">
    <div class="form-group">
      <label>Ara (Kod, Ünvan, VKN)</label>
      <input type="text" name="q" value="<?= e($q ?? '') ?>" placeholder="Örn: Tekin, 120.01">
    </div>
    <div class="form-group">
      <label>Tipi</label>
      <select name="tipi">
        <option value="">Tümü</option>
        <option value="musteri" <?= ($tipi ?? '') === 'musteri' ? 'selected' : '' ?>>Müşteri</option>
        <option value="tedarikci" <?= ($tipi ?? '') === 'tedarikci' ? 'selected' : '' ?>>Tedarikçi</option>
      </select>
    </div>
    <button type="submit" class="btn">Filtrele</button>
  </form>
</div>

<?php if (Rbac::can($role, 'cariler.write')): ?>
<div class="card">
  <details>
    <summary style="cursor:pointer;font-weight:600;color:#0f213d;">+ Yeni Cari Kartı Ekle</summary>
    <form method="post" action="/cariler" class="form-row" style="margin-top:14px;">
      <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
      <input type="hidden" name="action" value="create">
      <div class="form-group"><label>Cari Kodu</label><input name="cari_kodu" required placeholder="120.01.999"></div>
      <div class="form-group"><label>Ünvan</label><input name="unvan" required style="width:220px;"></div>
      <div class="form-group"><label>Tipi</label><select name="tipi"><option value="musteri">Müşteri</option><option value="tedarikci">Tedarikçi</option></select></div>
      <div class="form-group"><label>VKN / TCKN</label><input name="vkn_tckn"></div>
      <div class="form-group"><label>Vergi Dairesi</label><input name="vergi_dairesi"></div>
      <div class="form-group"><label>İl</label><input name="il" value="Sivas"></div>
      <div class="form-group"><label>Risk Limiti (TL)</label><input type="number" step="0.01" name="risk_limiti" placeholder="Boş = limitsiz"></div>
      <div class="form-group"><label>Döviz</label><select name="doviz"><option value="TRY">TRY</option><option value="EUR">EUR</option></select></div>
      <button type="submit" class="btn btn-amber">Kaydet</button>
    </form>
  </details>
</div>
<?php endif; ?>

<div class="card">
  <div class="table-scroll">
  <table>
    <thead>
      <tr><th>Kod</th><th>Ünvan</th><th>Tipi</th><th>Döviz</th><th>Durum</th><th class="num">Risk Limiti</th><th class="num">Bakiye (TRY)</th><th>İşlem</th></tr>
    </thead>
    <tbody>
      <?php foreach ($cariler as $c): ?>
      <tr>
        <td><code><?= e($c['cari_kodu']) ?></code></td>
        <td><a href="/cariler/<?= (int)$c['id'] ?>"><strong><?= e($c['unvan']) ?></strong></a></td>
        <td><?= e($c['tipi']) ?></td>
        <td><?= e($c['doviz']) ?></td>
        <td>
          <?php if ($c['durum'] === 'konkordato'): ?><span class="badge badge-red">KONKORDATO</span>
          <?php elseif ($c['durum'] === 'kapali'): ?><span class="badge badge-gray">KAPALI</span>
          <?php else: ?><span class="badge badge-green">Aktif</span><?php endif; ?>
        </td>
        <td class="num"><?= $c['risk_limiti'] !== null ? format_money((float)$c['risk_limiti']) : 'Limitsiz' ?></td>
        <td class="num"><strong><?= format_money((float)$c['bakiye_try']) ?></strong></td>
        <td><a href="/cariler/<?= (int)$c['id'] ?>" class="btn btn-sm btn-outline">Detay</a></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</div>
<?php endif; ?>
