<?php
use App\Core\Security;
$csrf = Security::csrfToken();
?>
<div class="topbar">
  <h2>Yapay Zekâ Asistanı (Salt-Okunur Patron Sorgu Motoru)</h2>
  <span class="badge badge-green">Salt-Okunur Korumalı (SELECT Only)</span>
</div>

<div class="card">
  <form method="post" action="/assistant" class="form-row">
    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
    <div class="form-group" style="flex:1;min-width:280px;">
      <label>Doğal Dille Sorunuz</label>
      <input type="text" name="question" value="<?= e($question) ?>" required placeholder="Örn: Bu ay en çok borcu olan 5 müşteri kim?">
    </div>
    <button type="submit" class="btn btn-amber">Sorgula</button>
  </form>
  <div style="margin-top:10px;display:flex;gap:6px;flex-wrap:wrap;">
    <?php
    $examples = [
      'Bu ay en çok borcu olan 5 müşteri kim?',
      'Geçen haftaya göre çimento satışı ne durumda?',
      'Kritik stoktaki ürünler hangileri?',
      'Vadesi yaklaşan çekler neler?',
      'Onay bekleyen siparişler var mı?',
    ];
    foreach ($examples as $ex): ?>
      <form method="post" action="/assistant" style="display:inline;">
        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
        <input type="hidden" name="question" value="<?= e($ex) ?>">
        <button type="submit" class="btn btn-sm btn-outline"><?= e($ex) ?></button>
      </form>
    <?php endforeach; ?>
  </div>
</div>

<?php if ($result !== null): ?>
<div class="card">
  <h3 style="margin-top:0;"><?= e($result['summary']) ?></h3>
  <details style="margin-bottom:12px;">
    <summary style="cursor:pointer;font-size:12px;color:#64748b;">Nasıl hesaplandı? Teknik detay (<?= $result['used_llm'] ? 'LLM API' : 'Dahili Türkçe sorgu motoru' ?>)</summary>
    <pre style="background:#0f213d;color:#e2e8f0;padding:12px;border-radius:8px;overflow:auto;font-size:12px;"><?= e($result['sql']) ?></pre>
  </details>
  <?php if (!empty($result['rows'])): ?>
  <div class="table-scroll">
  <table>
    <thead>
      <tr>
        <?php foreach (array_keys($result['rows'][0]) as $col): ?>
          <th><?= e($col) ?></th>
        <?php endforeach; ?>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($result['rows'] as $row): ?>
      <tr>
        <?php foreach ($row as $val): ?>
          <td><?= e((string)($val ?? '-')) ?></td>
        <?php endforeach; ?>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php endif; ?>
</div>
<?php endif; ?>
