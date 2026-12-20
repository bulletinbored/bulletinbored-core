<?php

/**
 * Restores thread/reply creation permissions on the default moderator role.
 *
 * Moderators inherit the posting permissions of regular users in addition to
 * their moderation powers; without threads.create / posts.create a moderator
 * was refused when starting a new thread or replying.
 */
class ModeratorPostingPermissions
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
            if ((string)($row['name'] ?? '') !== 'moderator') {
                continue;
            }
            $perms = json_decode((string)($row['permissions'] ?? ''), true);
            if (!is_array($perms)) {
                $perms = [];
            }
            $changed = false;
            foreach (['threads.create', 'posts.create'] as $permission) {
                if (!in_array($permission, $perms, true)) {
                    $perms[] = $permission;
                    $changed = true;
                }
            }
            if ($changed) {
                $update->execute([json_encode(array_values(array_unique($perms))), $row['id']]);
            }
        }
    }

    public function down(PDO $pdo): void
    {
    }
}
