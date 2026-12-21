<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\Rbac;
use App\Core\Response;
use App\Core\Security;
use App\Services\AiAssistantService;
use App\Services\CariService;
use App\Services\DashboardService;
use App\Services\DemoRequestService;
use App\Services\ExcelImportService;
use App\Services\OrderWorkflowService;
use App\Services\PdfGenerator;
use App\Services\StockService;
use App\Services\TcmbService;
use App\Services\UblTrGenerator;
use Throwable;

final class WebController
{
    public function __construct(
        private Database $db,
        private AuditLogger $audit,
        private AuthController $auth,
        private CariService $cari,
        private StockService $stock,
        private OrderWorkflowService $orders,
        private DashboardService $dashboard,
        private ExcelImportService $importer,
        private TcmbService $tcmb,
        private UblTrGenerator $ubl,
        private AiAssistantService $ai,
        private DemoRequestService $demoRequests,
        private array $config
    ) {
    }

    public function handle(string $method, string $path): void
    {
        Security::startSession();

        if ($path === '/login') {
            if ($method === 'POST') {
                if (!Security::verifyCsrf($_POST['csrf_token'] ?? null)) {
                    $this->flash('error', 'Güvenlik doğrulaması (CSRF) başarısız.');
                    Response::redirect('/login');
                }
                $u = $this->auth->attemptWebLogin((string)($_POST['username'] ?? ''), (string)($_POST['password'] ?? ''));
                if ($u) {
                    Response::redirect($this->defaultHomeForRole($u['role']));
                }
                $this->flash('error', 'Kullanıcı adı veya parola hatalı (veya hesap pasif).');
                Response::redirect('/login');
            }
            Response::render('login', ['flash' => $this->consumeFlash()]);
            return;
        }

        $user = $this->auth->currentWebUser();
        if (!$user) {
            Response::redirect('/login');
        }

        if ($path === '/logout' && $method === 'POST') {
            $this->verifyCsrfOrFail();
            $this->auth->logoutWeb($user);
        }

        if ($path === '/') {
            Response::redirect($this->defaultHomeForRole($user['role']));
        }

        try {
            match (true) {
                $path === '/dashboard' => $this->dashboard($user),
                $path === '/cariler' => $this->cariler($method, $user),
                preg_match('#^/cariler/(\d+)$#', $path, $m) === 1 => $this->cariDetail((int)$m[1], $method, $user),
                preg_match('#^/cariler/(\d+)/pdf$#', $path, $m) === 1 => $this->cariPdf((int)$m[1], $user),
                $path === '/stok' => $this->stok($method, $user),
                $path === '/siparisler' => $this->siparisler($method, $user),
                preg_match('#^/siparisler/(\d+)$#', $path, $m) === 1 => $this->siparisDetail((int)$m[1], $method, $user),
                $path === '/faturalar' => $this->faturalar($method, $user),
                preg_match('#^/faturalar/(\d+)/ubl$#', $path, $m) === 1 => $this->faturaUbl((int)$m[1], $user),
                $path === '/tahsilat' => $this->tahsilat($method, $user),
                $path === '/import' => $this->import($method, $user),
                $path === '/import/csv' => $this->importCsv($user),
                $path === '/assistant' => $this->assistant($method, $user),
                $path === '/demo-talepleri' => $this->demoTalepleri($method, $user),
                $path === '/audit' => $this->auditLogs($user),
                default => $this->notFound($user),
            };
        } catch (Throwable $e) {
            $code = $e->getCode() === 403 ? 403 : 400;
            http_response_code($code);
            $this->flash('error', $e->getMessage());
            $ref = $_SERVER['HTTP_REFERER'] ?? $this->defaultHomeForRole($user['role']);
            if ($code === 403) {
                Response::render('error', ['title' => 'Yetkisiz Erişim (403)', 'message' => $e->getMessage()], $user);
                return;
            }
            Response::redirect($ref);
        }
    }

    private function dashboard(array $user): void
    {
        Rbac::requirePermission($user, 'dashboard.view');
        $data = $this->dashboard->getPatronDashboard();
        $eur = $this->tcmb->getLatestEurRate();
        Response::render('dashboard', [
            'dash' => $data,
            'eur' => $eur,
            'flash' => $this->consumeFlash(),
        ], $user);
    }

    private function cariler(string $method, array $user): void
    {
        Rbac::requirePermission($user, 'cariler.view');
        if ($method === 'POST') {
            $this->verifyCsrfOrFail();
            Rbac::requirePermission($user, 'cariler.write');
            $action = $_POST['action'] ?? 'create';
            if ($action === 'refresh_tcmb') {
                Rbac::requirePermission($user, 'cariler.fx');
                $rate = $this->tcmb->getLatestEurRate(true);
                $this->flash('success', "EUR Kuru güncellendi: {$rate['forex_selling']} ({$rate['source']})");
                Response::redirect('/cariler');
            }
            $this->cari->createCari($_POST, $user);
            $this->flash('success', 'Cari kartı oluşturuldu.');
            Response::redirect('/cariler');
        }

        $q = $_GET['q'] ?? null;
        $tipi = $_GET['tipi'] ?? null;
        $tab = $_GET['tab'] ?? 'liste';
        $cariler = $this->cari->listCariler($q, $tipi);
        $aging = Rbac::can($user['role'], 'cariler.aging') ? $this->cari->getAgingReport() : null;
        $eur = $this->tcmb->getLatestEurRate();

        Response::render('cariler', [
            'cariler' => $cariler,
            'aging' => $aging,
            'eur' => $eur,
            'q' => $q,
            'tipi' => $tipi,
            'tab' => $tab,
            'flash' => $this->consumeFlash(),
        ], $user);
    }

    private function cariDetail(int $id, string $method, array $user): void
    {
        Rbac::requirePermission($user, 'cariler.view');
        if ($method === 'POST' && ($_POST['action'] ?? '') === 'revalue_fx') {
            $this->verifyCsrfOrFail();
            Rbac::requirePermission($user, 'cariler.fx');
            $res = $this->cari->revalueEurAccount($id, $user);
            $this->flash('success', $res['posted']
                ? sprintf('Kur farkı işlendi: %.2f TL (Kur: %.4f)', $res['diff_try'], $res['rate'])
                : 'Kur farkı bulunmadı.');
            Response::redirect('/cariler/' . $id);
        }

        $from = $_GET['from'] ?? null;
        $to = $_GET['to'] ?? null;
        $statement = $this->cari->getStatement($id, $from, $to);
        $risk = $this->cari->getRiskSummary($id);

        Response::render('cari_detail', [
            'statement' => $statement,
            'risk' => $risk,
            'from' => $from,
            'to' => $to,
            'flash' => $this->consumeFlash(),
        ], $user);
    }

    private function cariPdf(int $id, array $user): void
    {
        Rbac::requirePermission($user, 'cariler.statement');
        $statement = $this->cari->getStatement($id, $_GET['from'] ?? null, $_GET['to'] ?? null);
        $pdf = PdfGenerator::generateCariStatement($statement, $this->config['company']);
        $code = preg_replace('/[^A-Za-z0-9._-]/', '_', $statement['cari']['cari_kodu']);
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="ekstre_' . $code . '.pdf"');
        echo $pdf;
    }

    private function stok(string $method, array $user): void
    {
        Rbac::requirePermission($user, 'stok.view');
        if ($method === 'POST') {
            $this->verifyCsrfOrFail();
            $action = $_POST['action'] ?? '';
            if ($action === 'transfer') {
                Rbac::requirePermission($user, 'stok.transfer');
                $this->stock->transferBetweenWarehouses(
                    (int)$_POST['urun_id'],
                    (int)$_POST['from_warehouse_id'],
                    (int)$_POST['to_warehouse_id'],
                    (float)$_POST['quantity'],
                    $_POST['note'] ?? null,
                    $user
                );
                $this->flash('success', 'Depolar arası transfer tamamlandı.');
            } elseif ($action === 'adjust') {
                Rbac::requirePermission($user, 'stok.write');
                $this->stock->adjustStock(
                    (int)$_POST['urun_id'],
                    (int)$_POST['warehouse_id'],
                    (float)$_POST['delta'],
                    trim((string)($_POST['reason'] ?? 'Sayım düzeltme')),
                    $user
                );
                $this->flash('success', 'Stok hareketi kaydedildi.');
            }
            Response::redirect('/stok');
        }

        $q = $_GET['q'] ?? null;
        $asOf = $_GET['tarih'] ?? null;
        $onlyCritical = ($_GET['kritik'] ?? '') === '1';

        $products = $this->stock->listProductsWithStock($q, $asOf);
        if ($onlyCritical) {
            $products = array_values(array_filter($products, static fn($p) => (float)$p['kritik_stok'] > 0 && (float)$p['toplam_stok'] <= (float)$p['kritik_stok']));
        }
        $warehouses = $this->stock->getWarehouses();
        $recentMovements = $this->db->fetchAll(
            'SELECT sh.*, u.stok_kodu, u.urun_adi, w.name AS depo_adi
             FROM stok_hareketleri sh
             JOIN urunler u ON u.id = sh.urun_id
             JOIN warehouses w ON w.id = sh.warehouse_id
             ORDER BY sh.id DESC LIMIT 25'
        );

        Response::render('stok', [
            'products' => $products,
            'warehouses' => $warehouses,
            'movements' => $recentMovements,
            'q' => $q,
            'asOf' => $asOf,
            'onlyCritical' => $onlyCritical,
            'flash' => $this->consumeFlash(),
        ], $user);
    }

    private function siparisler(string $method, array $user): void
    {
        Rbac::requirePermission($user, 'siparis.view');
        if ($method === 'POST') {
            $this->verifyCsrfOrFail();
            Rbac::requirePermission($user, 'siparis.create');
            $lines = [];
            $urunIds = $_POST['urun_id'] ?? [];
            $miktars = $_POST['miktar'] ?? [];
            $birims = $_POST['birim'] ?? [];
            $fiyats = $_POST['birim_fiyat'] ?? [];
            $iskontos = $_POST['satir_iskonto'] ?? [];

            for ($i = 0; $i < count($urunIds); $i++) {
                if (empty($urunIds[$i]) || (float)($miktars[$i] ?? 0) <= 0) {
                    continue;
                }
                $lines[] = [
                    'urun_id' => (int)$urunIds[$i],
                    'miktar' => (float)$miktars[$i],
                    'birim' => $birims[$i] ?? '',
                    'birim_fiyat' => $fiyats[$i] ?? '',
                    'satir_iskonto_orani' => (float)($iskontos[$i] ?? 0),
                ];
            }

            $res = $this->orders->createOrder([
                'cari_id' => (int)$_POST['cari_id'],
                'warehouse_id' => (int)$_POST['warehouse_id'],
                'genel_iskonto_orani' => (float)($_POST['genel_iskonto_orani'] ?? 0),
                'notlar' => $_POST['notlar'] ?? null,
                'lines' => $lines,
            ], $user, 'web');

            $msg = $res['order']['durum'] === 'patron_onayi_bekliyor'
                ? "Sipariş oluşturuldu ({$res['order']['siparis_no']}) ancak RİSK LİMİTİ AŞILDIĞI için Patron Onayına düştü!"
                : "Sipariş onaylı olarak oluşturuldu: {$res['order']['siparis_no']}";
            $this->flash('success', $msg);
            Response::redirect('/siparisler/' . $res['order']['id']);
        }

        $orders = $this->db->fetchAll(
            'SELECT s.*, c.unvan, c.cari_kodu, w.name AS depo_adi
             FROM siparisler s
             JOIN cariler c ON c.id = s.cari_id
             JOIN warehouses w ON w.id = s.warehouse_id
             ORDER BY s.id DESC LIMIT 100'
        );
        $customers = $this->db->fetchAll("SELECT id, cari_kodu, unvan, durum, risk_limiti FROM cariler WHERE tipi IN ('musteri','her_ikisi') ORDER BY unvan");
        $products = $this->db->fetchAll('SELECT id, stok_kodu, urun_adi, birim, alt_birim, cevrim_katsayisi, satis_fiyati, kdv_orani FROM urunler WHERE aktif = 1 ORDER BY urun_adi');
        $warehouses = $this->stock->getWarehouses();

        Response::render('siparisler', [
            'orders' => $orders,
            'customers' => $customers,
            'products' => $products,
            'warehouses' => $warehouses,
            'flash' => $this->consumeFlash(),
        ], $user);
    }

    private function siparisDetail(int $id, string $method, array $user): void
    {
        Rbac::requirePermission($user, 'siparis.view');
        if ($method === 'POST') {
            $this->verifyCsrfOrFail();
            $action = $_POST['action'] ?? '';
            if ($action === 'approve_risk' || $action === 'reject_risk') {
                $this->orders->decideRiskApproval($id, $action === 'approve_risk', $user);
                $this->flash('success', $action === 'approve_risk' ? 'Sipariş patron tarafından onaylandı.' : 'Sipariş reddedildi.');
            } elseif ($action === 'dispatch') {
                Rbac::requirePermission($user, 'irsaliye.create');
                $qtys = $_POST['sevk_miktar'] ?? [];
                $this->orders->createDispatch($id, $qtys, $user, $_POST['sevk_tarihi'] ?? null, $_POST['notlar'] ?? null);
                $this->flash('success', 'İrsaliye kesildi ve stoktan düşüldü.');
            } elseif ($action === 'invoice_dispatch') {
                Rbac::requirePermission($user, 'fatura.create');
                $irsId = (int)$_POST['irsaliye_id'];
                $faturaId = $this->orders->createInvoiceFromDispatch($irsId, $user, $_POST['fatura_tarihi'] ?? null, $_POST['vade_tarihi'] ?? null);
                $this->flash('success', 'İrsaliye faturalandı (çift stok düşümü yapılmadı) ve cari borçlandırıldı.');
                Response::redirect('/faturalar?highlight=' . $faturaId);
            }
            Response::redirect('/siparisler/' . $id);
        }

        $order = $this->db->fetchOne(
            'SELECT s.*, c.unvan, c.cari_kodu, w.name AS depo_adi FROM siparisler s JOIN cariler c ON c.id = s.cari_id JOIN warehouses w ON w.id = s.warehouse_id WHERE s.id = :id',
            [':id' => $id]
        );
        if (!$order) {
            $this->notFound($user);
            return;
        }
        $lines = $this->db->fetchAll(
            'SELECT ss.*, u.stok_kodu, u.urun_adi, u.birim AS baz_birim FROM siparis_satirlari ss JOIN urunler u ON u.id = ss.urun_id WHERE ss.siparis_id = :oid',
            [':oid' => $id]
        );
        $dispatches = $this->db->fetchAll('SELECT * FROM irsaliyeler WHERE siparis_id = :oid ORDER BY id DESC', [':oid' => $id]);

        Response::render('siparis_detail', [
            'order' => $order,
            'lines' => $lines,
            'dispatches' => $dispatches,
            'flash' => $this->consumeFlash(),
        ], $user);
    }

    private function faturalar(string $method, array $user): void
    {
        Rbac::requirePermission($user, 'fatura.view');
        if ($method === 'POST') {
            $this->verifyCsrfOrFail();
            Rbac::requirePermission($user, 'fatura.create');
            $lines = [];
            $urunIds = $_POST['urun_id'] ?? [];
            $miktars = $_POST['miktar'] ?? [];
            $birims = $_POST['birim'] ?? [];
            $fiyats = $_POST['birim_fiyat'] ?? [];
            $iskontos = $_POST['satir_iskonto'] ?? [];

            for ($i = 0; $i < count($urunIds); $i++) {
                if (empty($urunIds[$i]) || (float)($miktars[$i] ?? 0) <= 0) {
                    continue;
                }
                $lines[] = [
                    'urun_id' => (int)$urunIds[$i],
                    'miktar' => (float)$miktars[$i],
                    'birim' => $birims[$i] ?? '',
                    'birim_fiyat' => $fiyats[$i] ?? '',
                    'satir_iskonto_orani' => (float)($iskontos[$i] ?? 0),
                ];
            }

            $fid = $this->orders->createDirectInvoice([
                'cari_id' => (int)$_POST['cari_id'],
                'warehouse_id' => (int)$_POST['warehouse_id'],
                'fatura_tarihi' => $_POST['fatura_tarihi'] ?? date('Y-m-d'),
                'vade_tarihi' => $_POST['vade_tarihi'] ?? date('Y-m-d', strtotime('+30 days')),
                'genel_iskonto_orani' => (float)($_POST['genel_iskonto_orani'] ?? 0),
                'lines' => $lines,
            ], $user);
            $this->flash('success', "Fatura kesildi (ID: {$fid}), stok düştü ve cari borçlandı.");
            Response::redirect('/faturalar');
        }

        $invoices = $this->db->fetchAll(
            'SELECT f.*, c.unvan, c.cari_kodu FROM faturalar f JOIN cariler c ON c.id = f.cari_id ORDER BY f.id DESC LIMIT 100'
        );
        $customers = $this->db->fetchAll("SELECT id, cari_kodu, unvan FROM cariler WHERE tipi IN ('musteri','her_ikisi') AND durum = 'aktif' ORDER BY unvan");
        $products = $this->db->fetchAll('SELECT id, stok_kodu, urun_adi, birim, alt_birim, cevrim_katsayisi, satis_fiyati, kdv_orani FROM urunler WHERE aktif = 1 ORDER BY urun_adi');
        $warehouses = $this->stock->getWarehouses();

        Response::render('faturalar', [
            'invoices' => $invoices,
            'customers' => $customers,
            'products' => $products,
            'warehouses' => $warehouses,
            'flash' => $this->consumeFlash(),
        ], $user);
    }

    private function faturaUbl(int $id, array $user): void
    {
        Rbac::requirePermission($user, 'fatura.ubl');
        $xml = $this->ubl->generateInvoiceXml($id);
        header('Content-Type: application/xml; charset=utf-8');
        header('Content-Disposition: attachment; filename="efatura_ubltr12_' . $id . '.xml"');
        echo $xml;
    }

    private function tahsilat(string $method, array $user): void
    {
        Rbac::requirePermission($user, 'tahsilat.view');
        if ($method === 'POST') {
            $this->verifyCsrfOrFail();
            Rbac::requirePermission($user, 'tahsilat.create');
            $action = $_POST['action'] ?? 'create';
            if ($action === 'cek_status') {
                $this->orders->updateChequeStatus((int)$_POST['cek_id'], (string)$_POST['durum'], $user);
                $this->flash('success', 'Çek durumu güncellendi.');
            } else {
                $this->orders->recordCollection($_POST, $user);
                $this->flash('success', 'Tahsilat/Ödeme kaydedildi ve cari bakiyeye işlendi.');
            }
            Response::redirect('/tahsilat');
        }

        $collections = $this->db->fetchAll(
            'SELECT t.*, c.unvan, c.cari_kodu FROM tahsilatlar t JOIN cariler c ON c.id = t.cari_id ORDER BY t.id DESC LIMIT 100'
        );
        $cheques = $this->db->fetchAll(
            'SELECT ck.*, c.unvan FROM cekler ck JOIN cariler c ON c.id = ck.cari_id ORDER BY ck.vade_tarihi ASC'
        );
        $cariler = $this->db->fetchAll('SELECT id, cari_kodu, unvan, doviz FROM cariler ORDER BY unvan');

        Response::render('tahsilat', [
            'collections' => $collections,
            'cheques' => $cheques,
            'cariler' => $cariler,
            'flash' => $this->consumeFlash(),
        ], $user);
    }

    private function import(string $method, array $user): void
    {
        Rbac::requirePermission($user, 'import.run');
        if ($method === 'POST') {
            $this->verifyCsrfOrFail();
            if (empty($_FILES['xlsx_file']['tmp_name'])) {
                $this->flash('error', 'Lütfen geçerli bir .xlsx dosyası seçin.');
                Response::redirect('/import');
            }
            $origName = basename((string)$_FILES['xlsx_file']['name']);
            $dest = __DIR__ . '/../../storage/uploads/' . date('Ymd_His') . '_' . preg_replace('/[^A-Za-z0-9._-]/', '_', $origName);
            move_uploaded_file($_FILES['xlsx_file']['tmp_name'], $dest);
            $res = $this->importer->importFromFile($dest, $origName, $user);
            $this->flash('success', sprintf(
                'Aktarım tamamlandı (%s): Cariler %d aktarıldı / %d düzeltildi / %d aktarılamadı.',
                $origName,
                $res['stats']['cariler']['aktarildi'],
                $res['stats']['cariler']['duzeltildi'],
                $res['stats']['cariler']['aktarilamadi']
            ));
            Response::redirect('/import');
        }

        $latestRun = $this->db->fetchOne('SELECT * FROM import_runs ORDER BY id DESC LIMIT 1');
        $summary = $latestRun ? json_decode($latestRun['summary_json'], true) : null;
        $items = $latestRun ? json_decode($latestRun['report_json'], true) : [];
        $statusFilter = $_GET['status'] ?? '';
        if ($statusFilter !== '' && $items) {
            $items = array_values(array_filter($items, static fn($it) => $it['status'] === $statusFilter));
        }

        Response::render('import', [
            'latestRun' => $latestRun,
            'summary' => $summary,
            'items' => $items,
            'statusFilter' => $statusFilter,
            'flash' => $this->consumeFlash(),
        ], $user);
    }

    private function importCsv(array $user): void
    {
        Rbac::requirePermission($user, 'import.run');
        $latestRun = $this->db->fetchOne('SELECT * FROM import_runs ORDER BY id DESC LIMIT 1');
        $items = $latestRun ? json_decode($latestRun['report_json'], true) : [];
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="veri_aktarim_raporu.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Sayfa', 'Satır', 'Kod', 'Ad / Ünvan', 'Durum', 'Gerekçe']);
        foreach ($items as $it) {
            fputcsv($out, [$it['sheet'], $it['row'], $it['code'], $it['name'], $it['status'], implode(' | ', $it['reasons'])]);
        }
        fclose($out);
    }

    private function assistant(string $method, array $user): void
    {
        Rbac::requirePermission($user, 'assistant.query');
        $result = null;
        $question = '';
        if ($method === 'POST') {
            $this->verifyCsrfOrFail();
            $question = trim((string)($_POST['question'] ?? ''));
            $result = $this->ai->ask($question);
        }
        Response::render('assistant', [
            'question' => $question,
            'result' => $result,
            'flash' => $this->consumeFlash(),
        ], $user);
    }

    private function demoTalepleri(string $method, array $user): void
    {
        Rbac::requirePermission($user, 'demo.view');
        if ($method === 'POST') {
            $this->verifyCsrfOrFail();
            Rbac::requirePermission($user, 'demo.manage');
            $action = $_POST['action'] ?? '';
            if ($action === 'save_notify_email') {
                $this->demoRequests->saveNotifyEmail((string)($_POST['notify_email'] ?? ''), $user);
                $email = trim((string)($_POST['notify_email'] ?? ''));
                $this->flash('success', $email !== ''
                    ? "Bildirim e-posta adresi kaydedildi: {$email}"
                    : 'E-posta bildirimi kapatıldı; talepler yalnızca bu tabloda saklanacak.');
            } elseif ($action === 'update_status') {
                $this->demoRequests->updateStatus((int)($_POST['id'] ?? 0), (string)($_POST['durum'] ?? 'yeni'), $user);
                $this->flash('success', 'Talep durumu güncellendi.');
            }
            Response::redirect('/demo-talepleri');
        }

        $requests = $this->demoRequests->listAll();
        $notifyEmail = $this->demoRequests->getNotifyEmail();
        $resendConfigured = trim((string)($this->config['demo_notify']['resend_api_key'] ?? '')) !== '';

        Response::render('demo_talepleri', [
            'requests' => $requests,
            'notifyEmail' => $notifyEmail,
            'resendConfigured' => $resendConfigured,
            'flash' => $this->consumeFlash(),
        ], $user);
    }

    private function auditLogs(array $user): void
    {
        Rbac::requirePermission($user, 'audit.view');
        $logs = $this->db->fetchAll('SELECT * FROM audit_logs ORDER BY id DESC LIMIT 150');
        Response::render('audit', ['logs' => $logs, 'flash' => $this->consumeFlash()], $user);
    }

    private function notFound(array $user): void
    {
        http_response_code(404);
        Response::render('error', ['title' => 'Sayfa Bulunamadı (404)', 'message' => 'Aradığınız sayfa mevcut değil.'], $user);
    }

    private function defaultHomeForRole(string $role): string
    {
        return match ($role) {
            'patron' => '/dashboard',
            'muhasebe' => '/cariler',
            'depo' => '/stok',
            'satisci' => '/siparisler',
            default => '/login',
        };
    }

    private function verifyCsrfOrFail(): void
    {
        if (!Security::verifyCsrf($_POST['csrf_token'] ?? null)) {
            throw new \RuntimeException('Güvenlik doğrulaması (CSRF) başarısız.', 403);
        }
    }

    private function flash(string $type, string $message): void
    {
        Security::startSession();
        $_SESSION['flash'] = ['type' => $type, 'message' => $message];
    }

    private function consumeFlash(): ?array
    {
        Security::startSession();
        $f = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        return $f;
    }
}
