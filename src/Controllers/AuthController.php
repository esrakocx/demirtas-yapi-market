<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\Response;
use App\Core\Security;

final class AuthController
{
    public function __construct(
        private Database $db,
        private AuditLogger $audit,
        private array $config
    ) {
    }

    public function currentWebUser(): ?array
    {
        Security::startSession();
        $uid = $_SESSION['user_id'] ?? null;
        if (!$uid) {
            return null;
        }
        $user = $this->db->fetchOne('SELECT id, username, full_name, role, is_active FROM users WHERE id = :id', [':id' => (int)$uid]);
        if (!$user || (int)$user['is_active'] !== 1) {
            unset($_SESSION['user_id']);
            return null;
        }
        return $user;
    }

    public function currentApiUser(): ?array
    {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if (!preg_match('/^Bearer\s+(.+)$/i', $header, $m)) {
            return null;
        }
        $payload = Security::verifyApiToken(trim($m[1]), $this->config['secret_key']);
        if (!$payload) {
            return null;
        }
        $user = $this->db->fetchOne('SELECT id, username, full_name, role, is_active FROM users WHERE id = :id', [':id' => (int)$payload['uid']]);
        if (!$user || (int)$user['is_active'] !== 1) {
            return null;
        }
        return $user;
    }

    public function attemptWebLogin(string $username, string $password): ?array
    {
        $user = $this->db->fetchOne('SELECT * FROM users WHERE username = :u', [':u' => trim($username)]);
        if (!$user || (int)$user['is_active'] !== 1 || !Security::verifyPassword($password, $user['password_hash'])) {
            $this->audit->log(null, 'login_failed', 'users', null, null, ['username' => $username]);
            return null;
        }
        Security::startSession();
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int)$user['id'];
        $this->audit->log($user, 'login', 'users', $user['id']);
        return $user;
    }

    public function logoutWeb(?array $user): never
    {
        if ($user) {
            $this->audit->log($user, 'logout', 'users', $user['id']);
        }
        Security::startSession();
        $_SESSION = [];
        session_destroy();
        Response::redirect('/login');
    }
}
