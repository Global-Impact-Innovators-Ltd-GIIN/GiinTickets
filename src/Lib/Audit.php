<?php
// GIIN Ticketing System - audit log. Every staff action is recorded.
// No em dashes or en dashes in this file.

namespace GTS\Lib;

class Audit
{
    public static function log(?int $userId, ?int $workspaceId, string $action, ?string $entity = null, ?int $entityId = null, ?string $details = null): void
    {
        Database::run(
            "INSERT INTO audit_log (user_id, workspace_id, action, entity, entity_id, ip, details, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
            [$userId, $workspaceId, $action, $entity, $entityId, Helpers::clientIp(), $details, Database::now()]
        );
    }

    public static function recent(?int $workspaceId, int $limit = 100): array
    {
        if ($workspaceId === null) {
            return Database::fetchAll(
                "SELECT a.*, u.name AS user_name FROM audit_log a LEFT JOIN users u ON u.id = a.user_id ORDER BY a.id DESC LIMIT ?",
                [$limit]
            );
        }
        return Database::fetchAll(
            "SELECT a.*, u.name AS user_name FROM audit_log a LEFT JOIN users u ON u.id = a.user_id WHERE a.workspace_id = ? ORDER BY a.id DESC LIMIT ?",
            [$workspaceId, $limit]
        );
    }

    /**
     * Remove audit entries older than the given number of days.
     * Returns how many entries were removed. Used by the Platform
     * Owner prune button in Settings, under the retention setting.
     */
    public static function pruneOlderThan(int $days): int
    {
        $cutoff = gmdate('Y-m-d H:i:s', time() - max(0, $days) * 86400);
        $stmt = Database::run("DELETE FROM audit_log WHERE created_at < ?", [$cutoff]);
        return $stmt->rowCount();
    }
}
