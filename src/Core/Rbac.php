<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

final class Rbac
{
    private const PERMISSIONS = [
        'patron' => [
            'dashboard.view',
            'cariler.view', 'cariler.write', 'cariler.aging', 'cariler.statement', 'cariler.fx',
            'stok.view', 'stok.write', 'stok.transfer',
            'siparis.view', 'siparis.create', 'siparis.approve_risk',
            'irsaliye.view', 'irsaliye.create',
            'fatura.view', 'fatura.create', 'fatura.ubl',
            'tahsilat.view', 'tahsilat.create',
            'import.run',
            'assistant.query',
            'demo.view', 'demo.manage',
            'audit.view',
        ],
        'muhasebe' => [
            'cariler.view', 'cariler.write', 'cariler.aging', 'cariler.statement', 'cariler.fx',
            'stok.view',
            'siparis.view',
            'irsaliye.view',
            'fatura.view', 'fatura.create', 'fatura.ubl',
            'tahsilat.view', 'tahsilat.create',
            'import.run',
        ],
        'depo' => [
            'stok.view', 'stok.write', 'stok.transfer',
            'siparis.view',
            'irsaliye.view', 'irsaliye.create',
        ],
        'satisci' => [
            'cariler.view',
            'stok.view',
            'siparis.view', 'siparis.create',
        ],
    ];

    public static function can(string $role, string $permission): bool
    {
        $perms = self::PERMISSIONS[$role] ?? [];
        return in_array($permission, $perms, true);
    }

    public static function requirePermission(array $user, string $permission): void
    {
        if (!self::can((string)($user['role'] ?? ''), $permission)) {
            throw new RuntimeException('Bu işlem için yetkiniz yok: ' . $permission, 403);
        }
    }

    public static function permissionsForRole(string $role): array
    {
        return self::PERMISSIONS[$role] ?? [];
    }
}
