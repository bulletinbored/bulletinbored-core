<?php

/**
 * Ensures the default admin/moderator roles carry the moderation.manage
 * permission used by the moderation gateway.
 */
class ModerationPermissions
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
            $name = (string)($row['name'] ?? '');
            if ($name !== 'admin' && $name !== 'moderator') {
                continue;
            }
            $perms = json_decode((string)($row['permissions'] ?? ''), true);
            if (!is_array($perms)) {
                $perms = [];
            }
            if (!in_array('moderation.manage', $perms, true)) {
                $perms[] = 'moderation.manage';
                $update->execute([json_encode(array_values(array_unique($perms))), $row['id']]);
            }
        }
    }

    public function down(PDO $pdo): void
    {
    }
}
