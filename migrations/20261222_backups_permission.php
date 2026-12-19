<?php

/**
 * Adds the dedicated backups.manage permission to the default admin role.
 */
class BackupsPermission
{
    public function irreversible(): bool
    {
        return false;
    }

    public function up(PDO $pdo): void
    {
        try {
            $rows = $pdo->query("SELECT id, name, permissions FROM roles")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return;
        }
        $update = $pdo->prepare("UPDATE roles SET permissions = ? WHERE id = ?");
        foreach ($rows as $row) {
            if ((string)($row['name'] ?? '') !== 'admin') {
                continue;
            }
            $perms = json_decode((string)($row['permissions'] ?? ''), true);
            if (!is_array($perms)) {
                $perms = [];
            }
            if (!in_array('backups.manage', $perms, true)) {
                $perms[] = 'backups.manage';
                $update->execute([json_encode(array_values(array_unique($perms))), $row['id']]);
            }
        }
    }

    public function down(PDO $pdo): void
    {
    }
}
