<?php
use App\Core\Security;
$csrf = Security::csrfToken();
?>
<div class="dashboard-hero">
  <div>
    <div class="eyebrow">YÖNETİM ÖZETİ</div>
    <h2>Patron Özeti & Nakit Akışı</h2>
    <p>Bugünkü satış, tahsilat, risk ve nakit görünümünü tek yerden takip edin.</p>
  </div>
  <div class="rate-card">
    <span>TCMB EUR satış kuru</span>
    <strong><?= number_format((float)$eur['forex_selling'], 4, ',', '.') ?> <small>TL</small></strong>
    <em><?= e($eur['source']) ?></em>
  </div>
</div>

<div class="grid grid-4">
  <div class="card metric-card metric-blue">
    <div class="kpi-label">Bugünkü Satış (<?= e($dash['today']) ?>)</div>
    <div class="kpi-val"><?= format_money((float)$dash['daily_sales']) ?></div>
  </div>
  <div class="card metric-card metric-green">
    <div class="kpi-label">Bugünkü Tahsilat</div>
    <div class="kpi-val success"><?= format_money((float)$dash['daily_collections']) ?></div>
  </div>
  <div class="card metric-card metric-red">
    <div class="kpi-label">Vadesi Geçen Alacaklar</div>
    <div class="kpi-val danger"><?= format_money((float)$dash['overdue_total']) ?></div>
  </div>
  <div class="card metric-card metric-amber">
    <div class="kpi-label">30 Gün Beklenen Nakit Girişi</div>
    <div class="kpi-val warn"><?= format_money((float)$dash['cash_flow_30']['total_expected_inflow']) ?></div>
  </div>
</div>

<?php if (!empty($dash['pending_approvals'])): ?>
<div class="card" style="border-left:4px solid #dc2626;">
  <h3 style="margin-top:0;color:#dc2626;">Risk Limiti Aşımı — Patron Onayı Bekleyen Siparişler</h3>
  <div class="table-scroll">
  <table>
    <thead><tr><th>Sipariş No</th><th>Müşteri</th><th>Tarih</th><th class="num">Tutar</th><th>Uyarı</th><th>İşlem</th></tr></thead>
    <tbody>
    <?php foreach ($dash['pending_approvals'] as $po): ?>
      <tr>
        <td><a href="/siparisler/<?= (int)$po['id'] ?>"><?= e($po['siparis_no']) ?></a></td>
        <td><?= e($po['unvan']) ?></td>
        <td><?= e($po['siparis_tarihi']) ?></td>
        <td class="num"><?= format_money((float)$po['genel_toplam']) ?></td>
        <td><span class="badge badge-red"><?= e($po['risk_uyari_notu']) ?></span></td>
        <td>
          <form method="post" action="/siparisler/<?= (int)$po['id'] ?>" style="display:inline;">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <button name="action" value="approve_risk" class="btn btn-sm btn-amber">Onayla</button>
            <button name="action" value="reject_risk" class="btn btn-sm btn-danger">Reddet</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</div>
<?php endif; ?>

<div class="grid grid-2">
  <div class="card">
    <h3 style="margin-top:0;">Önümüzdeki 30 Günün Nakit Akışı Tahmini</h3>
    <p style="color:#64748b;font-size:12px;">Portföy çek vadeleri (<?= format_money((float)$dash['cash_flow_30']['total_cheque_inflow']) ?>) + açık fatura vadeleri (<?= format_money((float)$dash['cash_flow_30']['total_invoice_inflow']) ?>)</p>
    <div class="table-scroll">
    <table>
      <thead><tr><th>Dönem</th><th class="num">Çek Vadeleri</th><th class="num">Açık Faturalar</th><th class="num">Toplam Giriş</th></tr></thead>
      <tbody>
        <?php foreach ($dash['cash_flow_30']['weekly_buckets'] as $wb): ?>
        <tr>
          <td><?= e($wb['label']) ?></td>
          <td class="num"><?= format_money((float)$wb['cek']) ?></td>
          <td class="num"><?= format_money((float)$wb['fatura']) ?></td>
          <td class="num"><strong><?= format_money((float)$wb['toplam']) ?></strong></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  </div>

  <div class="card">
    <h3 style="margin-top:0;">Alacak Yaşlandırma Özeti</h3>
    <div class="table-scroll">
    <table>
      <thead><tr><th>Vade Dilimi</th><th class="num">Tutar (TRY)</th></tr></thead>
      <tbody>
        <tr><td>Vadesi Gelmemiş</td><td class="num"><?= format_money((float)$dash['aging_totals']['vadesi_gelmemis']) ?></td></tr>
        <tr><td>0 – 30 Gün</td><td class="num"><?= format_money((float)$dash['aging_totals']['0_30']) ?></td></tr>
        <tr><td>31 – 60 Gün</td><td class="num"><?= format_money((float)$dash['aging_totals']['31_60']) ?></td></tr>
        <tr><td>61 – 90 Gün</td><td class="num"><?= format_money((float)$dash['aging_totals']['61_90']) ?></td></tr>
        <tr><td>90+ Gün</td><td class="num" style="color:#dc2626;font-weight:700;"><?= format_money((float)$dash['aging_totals']['90_plus']) ?></td></tr>
        <tr><td><strong>Toplam Açık Alacak</strong></td><td class="num"><strong><?= format_money((float)$dash['aging_totals']['toplam_acik_alacak']) ?></strong></td></tr>
      </tbody>
    </table>
    </div>
  </div>
</div>

<div class="grid grid-2">
  <div class="card">
    <h3 style="margin-top:0;">Ürün Bazında Kârlılık (Faturalanan Satışlar)</h3>
    <?php if (empty($dash['product_profitability'])): ?>
      <p style="color:#64748b;">Henüz faturalanmış satış yok.</p>
    <?php else: ?>
    <div class="table-scroll">
    <table>
      <thead><tr><th>Ürün</th><th class="num">Miktar</th><th class="num">Net Ciro</th><th class="num">Maliyet</th><th class="num">Kâr (%)</th></tr></thead>
      <tbody>
      <?php foreach ($dash['product_profitability'] as $pp): ?>
        <tr>
          <td><?= e($pp['stok_kodu']) ?> — <?= e($pp['urun_adi']) ?></td>
          <td class="num"><?= number_format((float)$pp['satilan_miktar'], 2, ',', '.') ?></td>
          <td class="num"><?= format_money((float)$pp['net_ciro']) ?></td>
          <td class="num"><?= format_money((float)$pp['toplam_maliyet']) ?></td>
          <td class="num <?= $pp['kar'] < 0 ? 'danger' : 'success' ?>"><?= format_money((float)$pp['kar']) ?> (<?= e($pp['kar_marji_pct']) ?>%)</td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <?php endif; ?>
  </div>

  <div class="card">
    <h3 style="margin-top:0;">Katalog Zarar Uyarıları & Kritik Stok (<?= (int)$dash['critical_stock_count'] ?>)</h3>
    <?php if (!empty($dash['below_cost_catalog'])): ?>
      <p style="color:#dc2626;font-weight:600;font-size:12px;">Alış fiyatının altında satış fiyatı girilmiş ürünler:</p>
      <div class="table-scroll">
      <table>
        <thead><tr><th>Kod</th><th>Ürün</th><th class="num">Alış</th><th class="num">Satış</th></tr></thead>
        <tbody>
        <?php foreach (array_slice($dash['below_cost_catalog'], 0, 6) as $bc): ?>
          <tr>
            <td><?= e($bc['stok_kodu']) ?></td>
            <td><?= e($bc['urun_adi']) ?></td>
            <td class="num"><?= format_money((float)$bc['alis_fiyati']) ?></td>
            <td class="num" style="color:#dc2626;"><?= format_money((float)$bc['satis_fiyati']) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      </div>
    <?php endif; ?>
    <p style="margin-top:12px;"><a href="/stok?kritik=1" class="btn btn-sm btn-outline">Kritik Stokları Gör (<?= (int)$dash['critical_stock_count'] ?>)</a></p>
  </div>
</div>
