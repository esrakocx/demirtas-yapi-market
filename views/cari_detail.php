<?php
use App\Core\Rbac;
use App\Core\Security;
$csrf = Security::csrfToken();
$c = $statement['cari'];
$role = $currentUser['role'];
?>
<div class="topbar">
  <h2><?= e($c['cari_kodu']) ?> — <?= e($c['unvan']) ?></h2>
  <div style="display:flex;gap:8px;">
    <?php if (Rbac::can($role, 'cariler.statement')): ?>
      <a href="/cariler/<?= (int)$c['id'] ?>/pdf" class="btn btn-amber">PDF Ekstre İndir</a>
    <?php endif; ?>
    <?php if (strtoupper($c['doviz']) === 'EUR' && Rbac::can($role, 'cariler.fx')): ?>
      <form method="post" action="/cariler/<?= (int)$c['id'] ?>">
        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
        <button name="action" value="revalue_fx" class="btn">TCMB EUR Kur Farkı İşle</button>
      </form>
    <?php endif; ?>
  </div>
</div>

<div class="grid grid-4">
  <div class="card"><div class="kpi-label">Güncel Bakiye (TRY)</div><div class="kpi-val"><?= format_money($risk['bakiye_try']) ?></div></div>
  <div class="card"><div class="kpi-label">Kullanılan Risk (Bakiye + Çek + Sipariş)</div><div class="kpi-val <?= $risk['limit_asildi'] ? 'danger' : '' ?>"><?= format_money($risk['kullanilan_risk']) ?></div></div>
  <div class="card"><div class="kpi-label">Risk Limiti</div><div class="kpi-val"><?= $risk['risk_limiti'] !== null ? format_money($risk['risk_limiti']) : 'Limitsiz' ?></div></div>
  <div class="card"><div class="kpi-label">Vadesi Geçen Alacak</div><div class="kpi-val danger"><?= format_money($statement['aging']['vadesi_gecmis_toplam']) ?></div></div>
</div>

<div class="card">
  <p><strong>VKN/TCKN:</strong> <?= e($c['vkn_tckn'] ?: '-') ?> | <strong>Vergi Dairesi:</strong> <?= e($c['vergi_dairesi'] ?: '-') ?> | <strong>İl/İlçe:</strong> <?= e(($c['il'] ?: '-') . ' / ' . ($c['ilce'] ?: '-')) ?> | <strong>Durum:</strong> <?= e($c['durum']) ?> | <strong>Ödeme Kısıtı:</strong> <?= e($c['odeme_kisiti']) ?></p>
  <?php if (!empty($c['notlar'])): ?>
    <p><strong>Not:</strong> <?= e($c['notlar']) ?></p>
  <?php endif; ?>
</div>

<div class="card">
  <h3 style="margin-top:0;">Cari Hareketler</h3>
  <div class="table-scroll">
  <table>
    <thead><tr><th>Tarih</th><th>Vade</th><th>Belge</th><th>Açıklama</th><th>Döviz</th><th class="num">Borç (TRY)</th><th class="num">Alacak (TRY)</th><th class="num">Bakiye (TRY)</th></tr></thead>
    <tbody>
      <tr>
        <td>-</td><td>-</td><td>DEVİR</td><td>Dönem Başı Bakiye</td><td>TRY</td>
        <td class="num">-</td><td class="num">-</td>
        <td class="num"><strong><?= format_money($statement['opening_balance']) ?></strong></td>
      </tr>
      <?php foreach ($statement['movements'] as $m): ?>
      <tr>
        <td><?= e($m['islem_tarihi']) ?></td>
        <td><?= e($m['vade_tarihi'] ?: '-') ?></td>
        <td><code><?= e($m['belge_no'] ?: $m['belge_turu']) ?></code></td>
        <td><?= e($m['aciklama']) ?></td>
        <td><?= e($m['doviz']) ?> (<?= number_format((float)$m['kur'], 2, ',', '.') ?>)</td>
        <td class="num"><?= format_money((float)$m['borc_try']) ?></td>
        <td class="num"><?= format_money((float)$m['alacak_try']) ?></td>
        <td class="num"><strong><?= format_money((float)$m['yuruyen_bakiye']) ?></strong></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</div>
