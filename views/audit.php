<div class="topbar">
  <h2>İşlem Kayıtları (Audit Log)</h2>
</div>
<div class="card">
  <div class="table-scroll">
  <table>
    <thead><tr><th>Zaman</th><th>Kullanıcı (Rol)</th><th>İşlem</th><th>Tablo / Kayıt</th><th>Detay</th><th>IP</th></tr></thead>
    <tbody>
      <?php foreach ($logs as $lg): ?>
      <tr>
        <td><?= e($lg['created_at']) ?></td>
        <td><?= e($lg['username'] ?? 'anonim') ?> (<?= e($lg['user_role'] ?? '-') ?>)</td>
        <td><span class="badge badge-blue"><?= e($lg['action']) ?></span></td>
        <td><code><?= e($lg['entity_type']) ?>#<?= e($lg['entity_id'] ?? '-') ?></code></td>
        <td style="max-width:360px;overflow-wrap:anywhere;font-size:12px;"><?= e($lg['new_values'] ?? $lg['old_values'] ?? '-') ?></td>
        <td><?= e($lg['ip_address'] ?? '-') ?></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</div>
