<?php
use App\Core\Security;
$csrf = Security::csrfToken();
?>
<div class="topbar">
  <h2>Eski Verilerin Aktarılması (Excel → Sistem)</h2>
  <?php if ($latestRun): ?>
    <a href="/import/csv" class="btn btn-outline">Aktarım Raporunu CSV İndir</a>
  <?php endif; ?>
</div>

<div class="card">
  <h3 style="margin-top:0;">demirtas_eski_kayitlar.xlsx Yükle (İdempotent Aktarım)</h3>
  <p style="color:#64748b;font-size:13px;">Aynı dosya tekrar çalıştırıldığında mevcut kayıtlar ve açılış bakiyeleri çoğalmaz; her satır gerekçesiyle raporlanır.</p>
  <form method="post" action="/import" enctype="multipart/form-data" class="form-row">
    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
    <div class="form-group"><label>.xlsx Dosyası</label><input type="file" name="xlsx_file" accept=".xlsx" required></div>
    <button type="submit" class="btn btn-amber">Aktarımı Başlat</button>
  </form>
</div>

<?php if ($summary): ?>
<div class="grid grid-2">
  <div class="card">
    <h3 style="margin-top:0;">Cariler Aktarım Özeti (<?= e($latestRun['filename']) ?>)</h3>
    <p>
      Toplam: <strong><?= (int)$summary['cariler']['toplam'] ?></strong> |
      <span class="badge badge-green">Temiz: <?= (int)$summary['cariler']['aktarildi'] ?></span>
      <span class="badge badge-amber">Düzeltildi: <?= (int)$summary['cariler']['duzeltildi'] ?></span>
      <span class="badge badge-red">Aktarılamadı: <?= (int)$summary['cariler']['aktarilamadi'] ?></span>
      <span class="badge badge-gray">Zaten Mevcut: <?= (int)$summary['cariler']['zaten_mevcut'] ?></span>
    </p>
  </div>
  <div class="card">
    <h3 style="margin-top:0;">Ürünler Aktarım Özeti</h3>
    <p>
      Toplam: <strong><?= (int)$summary['urunler']['toplam'] ?></strong> |
      <span class="badge badge-green">Temiz: <?= (int)$summary['urunler']['aktarildi'] ?></span>
      <span class="badge badge-amber">Düzeltildi: <?= (int)$summary['urunler']['duzeltildi'] ?></span>
      <span class="badge badge-red">Aktarılamadı: <?= (int)$summary['urunler']['aktarilamadi'] ?></span>
      <span class="badge badge-gray">Zaten Mevcut: <?= (int)$summary['urunler']['zaten_mevcut'] ?></span>
    </p>
  </div>
</div>

<div class="card">
  <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;">
    <h3 style="margin:0;">Satır Bazlı Veri Aktarım Raporu (<?= count($items) ?> satır)</h3>
    <div style="display:flex;gap:6px;">
      <a href="/import" class="btn btn-sm <?= $statusFilter === '' ? 'btn-amber' : 'btn-outline' ?>">Tümü</a>
      <a href="/import?status=duzeltildi" class="btn btn-sm <?= $statusFilter === 'duzeltildi' ? 'btn-amber' : 'btn-outline' ?>">Düzeltilenler</a>
      <a href="/import?status=aktarilamadi" class="btn btn-sm <?= $statusFilter === 'aktarilamadi' ? 'btn-amber' : 'btn-outline' ?>">Aktarılamayanlar</a>
      <a href="/import?status=aktarildi" class="btn btn-sm <?= $statusFilter === 'aktarildi' ? 'btn-amber' : 'btn-outline' ?>">Temiz</a>
    </div>
  </div>
  <div class="table-scroll">
  <table>
    <thead><tr><th>Sayfa</th><th>Satır</th><th>Kod</th><th>Ünvan / Ürün</th><th>Durum</th><th>Gerekçe / Yapılan İşlem</th></tr></thead>
    <tbody>
      <?php foreach (array_slice($items, 0, 500) as $it): ?>
      <tr>
        <td><?= e($it['sheet']) ?></td>
        <td><?= (int)$it['row'] ?></td>
        <td><code><?= e($it['code'] ?: '-') ?></code></td>
        <td><?= e($it['name']) ?></td>
        <td>
          <?php if ($it['status'] === 'aktarildi'): ?><span class="badge badge-green">Aktarıldı</span>
          <?php elseif ($it['status'] === 'duzeltildi'): ?><span class="badge badge-amber">Düzeltildi</span>
          <?php elseif ($it['status'] === 'aktarilamadi'): ?><span class="badge badge-red">Aktarılamadı</span>
          <?php else: ?><span class="badge badge-gray">Zaten Mevcut</span><?php endif; ?>
        </td>
        <td><?= e(implode(' | ', $it['reasons'])) ?></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</div>
<?php endif; ?>
