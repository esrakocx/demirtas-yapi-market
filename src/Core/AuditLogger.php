<?php

declare(strict_types=1);

namespace App\Core;

final class AuditLogger
{
    public function __construct(private Database $db)
    {
    }

    public function log(
        ?array $user,
        string $action,
        string $entityType,
        string|int|null $entityId = null,
        ?array $oldValues = null,
        ?array $newValues = null,
        ?string $ipAddress = null
    ): void {
        $this->db->insert(
            'INSERT INTO audit_logs (user_id, username, user_role, action, entity_type, entity_id, old_values, new_values, ip_address)
             VALUES (:uid, :uname, :urole, :action, :etype, :eid, :old_val, :new_val, :ip)',
            [
                ':uid' => $user['id'] ?? null,
                ':uname' => $user['username'] ?? null,
                ':urole' => $user['role'] ?? null,
                ':action' => $action,
                ':etype' => $entityType,
                ':eid' => $entityId !== null ? (string)$entityId : null,
                ':old_val' => $oldValues !== null ? json_encode($oldValues, JSON_UNESCAPED_UNICODE) : null,
                ':new_val' => $newValues !== null ? json_encode($newValues, JSON_UNESCAPED_UNICODE) : null,
                ':ip' => $ipAddress ?? ($_SERVER['REMOTE_ADDR'] ?? 'cli'),
            ]
        );
    }
}
