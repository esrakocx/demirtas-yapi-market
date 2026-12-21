<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\Rbac;
use App\Core\Response;
use App\Core\Security;
use App\Services\CariService;
use App\Services\DemoRequestService;
use App\Services\OrderWorkflowService;
use App\Services\StockService;
use Throwable;

final class ApiController
{
    public function __construct(
        private Database $db,
        private AuditLogger $audit,
        private AuthController $auth,
        private CariService $cari,
        private StockService $stock,
        private OrderWorkflowService $orders,
        private DemoRequestService $demoRequests,
        private array $config
    ) {
    }

    public function handle(string $method, string $path): never
    {
        // CORS headers for Expo / local mobile testing
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Headers: Content-Type, Authorization');
        header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
        if ($method === 'OPTIONS') {
            http_response_code(204);
            exit;
        }

        try {
            if ($path === '/api/v1/health' && $method === 'GET') {
                Response::json(['status' => 'ok', 'time' => date('c')]);
            }

            if ($path === '/api/v1/demo-requests' && $method === 'POST') {
                $body = $this->readJsonBody();
                if (empty($body) && !empty($_POST)) {
                    $body = $_POST;
                }
                $ip = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? ($_SERVER['REMOTE_ADDR'] ?? null);
                if (is_string($ip) && str_contains($ip, ',')) {
                    $ip = trim(explode(',', $ip)[0]);
                }
                $origin = $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? 'marketing-site');
                $saved = $this->demoRequests->create($body, $ip, (string)$origin);
                Response::json([
                    'ok' => true,
                    'id' => (int)$saved['id'],
                    'message' => 'Talebiniz alındı! Uzman ekibimiz aynı gün içinde sizi arayacaktır.',
                ], 201);
            }

            if ($path === '/api/v1/login' && $method === 'POST') {
                $body = $this->readJsonBody();
                $username = trim((string)($body['username'] ?? ''));
                $password = (string)($body['password'] ?? '');
                $user = $this->db->fetchOne('SELECT * FROM users WHERE username = :u', [':u' => $username]);
                if (!$user || (int)$user['is_active'] !== 1 || !Security::verifyPassword($password, $user['password_hash'])) {
                    $this->audit->log(null, 'api_login_failed', 'users', null, null, ['username' => $username]);
                    Response::json(['error' => 'Kullanıcı adı veya parola hatalı.'], 401);
                }
                $token = Security::createApiToken($user, $this->config['secret_key']);
                $this->audit->log($user, 'api_login', 'users', $user['id']);
                Response::json([
                    'token' => $token,
                    'user' => [
                        'id' => (int)$user['id'],
                        'username' => $user['username'],
                        'full_name' => $user['full_name'],
                        'role' => $user['role'],
                    ],
                    'permissions' => Rbac::permissionsForRole($user['role']),
                ]);
            }

            $user = $this->auth->currentApiUser();
            if (!$user) {
                Response::json(['error' => 'Yetkisiz erişim (Bearer token gerekli).'], 401);
            }

            if ($path === '/api/v1/sync' && $method === 'GET') {
                Rbac::requirePermission($user, 'cariler.view');
                Rbac::requirePermission($user, 'stok.view');
                $cariler = $this->cari->listCariler(null, null);
                $customers = array_values(array_filter($cariler, static fn($c) => in_array($c['tipi'], ['musteri', 'her_ikisi'], true)));
                foreach ($customers as &$c) {
                    $bal = max(0.0, (float)$c['bakiye_try']);
                    $used = round($bal + (float)$c['portfoy_cek_toplam'] + (float)$c['acik_siparis_toplam'], 2);
                    $c['kullanilan_risk'] = $used;
                    $c['limit_asildi'] = $c['risk_limiti'] !== null && $used > (float)$c['risk_limiti'];
                }
                unset($c);

                $products = array_values(array_filter($this->stock->listProductsWithStock(), static fn($p) => (int)$p['aktif'] === 1));
                $warehouses = $this->stock->getWarehouses();
                Response::json([
                    'server_time' => date('c'),
                    'customers' => $customers,
                    'products' => $products,
                    'warehouses' => $warehouses,
                ]);
            }

            if ($path === '/api/v1/orders' && $method === 'GET') {
                Rbac::requirePermission($user, 'siparis.view');
                $rows = $this->db->fetchAll(
                    'SELECT s.*, c.unvan, c.cari_kodu FROM siparisler s JOIN cariler c ON c.id = s.cari_id ORDER BY s.id DESC LIMIT 50'
                );
                Response::json(['orders' => $rows]);
            }

            if ($path === '/api/v1/orders' && $method === 'POST') {
                Rbac::requirePermission($user, 'siparis.create');
                $body = $this->readJsonBody();
                $res = $this->orders->createOrder($body, $user, 'mobil');
                Response::json($res, $res['duplicate_skipped'] ? 200 : 201);
            }

            if ($path === '/api/v1/orders/sync-batch' && $method === 'POST') {
                Rbac::requirePermission($user, 'siparis.create');
                $body = $this->readJsonBody();
                $items = $body['orders'] ?? [];
                $results = [];
                foreach ($items as $item) {
                    $uuid = $item['client_uuid'] ?? null;
                    try {
                        $res = $this->orders->createOrder($item, $user, 'mobil');
                        $results[] = [
                            'client_uuid' => $uuid,
                            'ok' => true,
                            'duplicate_skipped' => $res['duplicate_skipped'],
                            'siparis_no' => $res['order']['siparis_no'],
                            'durum' => $res['order']['durum'],
                        ];
                    } catch (Throwable $e) {
                        $results[] = [
                            'client_uuid' => $uuid,
                            'ok' => false,
                            'error' => $e->getMessage(),
                        ];
                    }
                }
                Response::json(['results' => $results]);
            }

            Response::json(['error' => 'API endpoint bulunamadı.'], 404);
        } catch (Throwable $e) {
            $code = $e->getCode();
            $status = ($code >= 400 && $code < 600) ? (int)$code : 400;
            Response::json(['error' => $e->getMessage()], $status);
        }
    }

    private function readJsonBody(): array
    {
        $raw = file_get_contents('php://input');
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }
}
