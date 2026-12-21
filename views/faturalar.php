<?php
use App\Core\Rbac;
use App\Core\Security;
$csrf = Security::csrfToken();
$role = $currentUser['role'];
?>
<div class="topbar">
  <h2>Faturalar & UBL-TR 1.2 e-Fatura</h2>
</div>

<?php if (Rbac::can($role, 'fatura.create')): ?>
<div class="card">
  <details>
    <summary style="cursor:pointer;font-weight:600;color:#0f213d;">+ Doğrudan Satış Faturası Kes (Stok Düşer & Cari Borçlanır)</summary>
    <form method="post" action="/faturalar" style="margin-top:14px;">
      <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
      <div class="form-row" style="margin-bottom:12px;">
        <div class="form-group"><label>Müşteri</label>
          <select name="cari_id" required style="min-width:250px;">
            <?php foreach ($customers as $c): ?><option value="<?= (int)$c['id'] ?>"><?= e($c['cari_kodu']) ?> — <?= e($c['unvan']) ?></option><?php endforeach; ?>
          </select>
        </div>
        <div class="form-group"><label>Depo</label>
          <select name="warehouse_id">
            <?php foreach ($warehouses as $w): ?><option value="<?= (int)$w['id'] ?>"><?= e($w['name']) ?></option><?php endforeach; ?>
          </select>
        </div>
        <div class="form-group"><label>Fatura Tarihi</label><input type="date" name="fatura_tarihi" value="<?= date('Y-m-d') ?>"></div>
        <div class="form-group"><label>Vade Tarihi</label><input type="date" name="vade_tarihi" value="<?= date('Y-m-d', strtotime('+30 days')) ?>"></div>
        <div class="form-group"><label>Genel İskonto (%)</label><input type="number" step="0.01" name="genel_iskonto_orani" value="0" style="width:100px;"></div>
      </div>
      <?php for ($r = 0; $r < 3; $r++): ?>
      <div class="form-row" style="margin-bottom:8px;">
        <div class="form-group"><label>Ürün <?= $r + 1 ?></label>
          <select name="urun_id[]" style="min-width:270px;">
            <option value="">-- Seçiniz --</option>
            <?php foreach ($products as $p): ?><option value="<?= (int)$p['id'] ?>"><?= e($p['stok_kodu']) ?> — <?= e($p['urun_adi']) ?> (<?= e($p['birim']) ?> | %<?= (int)$p['kdv_orani'] ?>)</option><?php endforeach; ?>
          </select>
        </div>
        <div class="form-group"><label>Miktar</label><input type="number" step="0.01" name="miktar[]" style="width:90px;"></div>
        <div class="form-group"><label>Birim</label><input name="birim[]" style="width:90px;" placeholder="Varsayılan"></div>
        <div class="form-group"><label>Fiyat (ops.)</label><input type="number" step="0.01" name="birim_fiyat[]" style="width:100px;"></div>
        <div class="form-group"><label>Satır İsk. (%)</label><input type="number" step="0.01" name="satir_iskonto[]" value="0" style="width:90px;"></div>
      </div>
      <?php endfor; ?>
      <button type="submit" class="btn btn-amber" style="margin-top:8px;">Fatura Kes</button>
    </form>
  </details>
</div>
<?php endif; ?>

<div class="card">
  <div class="table-scroll">
  <table>
    <thead>
      <tr><th>Fatura No</th><th>Tarih</th><th>Vade</th><th>Müşteri</th><th class="num">Matrah</th><th class="num">İskonto</th><th class="num">KDV</th><th class="num">Genel Toplam</th><th>e-Fatura</th></tr>
    </thead>
    <tbody>
      <?php foreach ($invoices as $f): ?>
      <tr>
        <td><code><?= e($f['fatura_no']) ?></code></td>
        <td><?= e($f['fatura_tarihi']) ?></td>
        <td><?= e($f['vade_tarihi']) ?></td>
        <td><a href="/cariler/<?= (int)$f['cari_id'] ?>"><?= e($f['unvan']) ?></a></td>
        <td class="num"><?= format_money((float)$f['kdv_matrahi']) ?></td>
        <td class="num"><?= format_money((float)$f['iskonto_toplam']) ?></td>
        <td class="num"><?= format_money((float)$f['kdv_toplam']) ?></td>
        <td class="num"><strong><?= format_money((float)$f['genel_toplam']) ?></strong></td>
        <td>
          <?php if (Rbac::can($role, 'fatura.ubl')): ?>
            <a href="/faturalar/<?= (int)$f['id'] ?>/ubl" class="btn btn-sm btn-outline">UBL-TR 1.2 XML</a>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</div>
