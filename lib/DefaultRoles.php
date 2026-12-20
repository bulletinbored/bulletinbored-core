<?php

/**
 * DefaultRoles — the single source of the default role permissions.
 *
 * Permissions use the canonical "resource.action" notation checked by AuthZ
 * (ownership is expressed as "resource.action_own").
 *
 * This list used to be duplicated: the migrations seeded the canonical names
 * while the web installer seeded the old "can_*" names, so an installation
 * created by the installer gave regular users no usable permission at all —
 * posting threw Forbidden and (with Errors.php not loaded) a 500. Both paths
 * now read this file, and 20261120_normalize_role_permissions.php repairs the
 * installations created before the fix.
 */

/**
 * @return array<string, string[]> role name => permissions
 */
function bb_default_role_permissions(): array
{
    return [
        'admin' => [
            'admin.access',
            'moderation.manage',
            'threads.approve', 'threads.delete', 'threads.edit', 'threads.lock',
            'threads.sticky', 'threads.move', 'threads.split', 'threads.merge', 'threads.copy',
            'posts.delete', 'posts.edit',
            'users.ban', 'users.create', 'users.delete', 'users.edit',
            'roles.manage', 'categories.manage', 'settings.manage',
            'plugins.manage', 'themes.manage', 'langs.manage', 'backups.manage',
        ],
        'moderator' => [
            'moderation.manage',
            'threads.create', 'threads.approve', 'threads.delete', 'threads.edit', 'threads.lock',
            'threads.sticky', 'threads.move', 'threads.split', 'threads.merge', 'threads.copy',
            'posts.create', 'posts.delete', 'posts.edit',
        ],
        'user' => [
            'threads.create', 'posts.create', 'posts.edit_own', 'posts.delete_own',
        ],
    ];
}

/**
 * Canonical permissions exposed by the role editor.
 *
 * @return array<string, string> permission => legacy language key for its label
 */
function bb_all_permissions(): array
{
    return [
        'admin.access' => 'can_access_admin',
        'threads.create' => 'can_create_threads',
        'threads.edit' => 'can_edit_threads',
        'threads.edit_own' => 'can_edit_threads',
        'threads.delete' => 'can_delete_threads',
        'threads.delete_own' => 'can_delete_threads',
        'threads.approve' => 'can_approve_threads',
        'threads.lock' => 'can_lock_threads',
        'threads.sticky' => 'can_sticky_threads',
        'threads.move' => 'can_move_threads',
        'threads.split' => 'can_split_threads',
        'threads.merge' => 'can_merge_threads',
        'threads.copy' => 'can_copy_threads',
        'posts.create' => 'can_create_posts',
        'posts.edit' => 'can_edit_posts',
        'posts.edit_own' => 'can_edit_own_posts',
        'posts.delete' => 'can_delete_posts',
        'posts.delete_own' => 'can_delete_own_posts',
        'users.create' => 'can_manage_users',
        'users.edit' => 'can_manage_users',
        'users.delete' => 'can_delete_users',
        'users.ban' => 'can_ban_users',
        'users.suspend' => 'can_suspend_users',
        'roles.manage' => 'can_manage_roles',
        'categories.manage' => 'can_manage_categories',
        'settings.manage' => 'can_manage_settings',
        'plugins.manage' => 'can_manage_plugins',
        'themes.manage' => 'can_manage_themes',
        'langs.manage' => 'can_manage_langs',
        'backups.manage' => 'can_manage_backups',
        'moderation.manage' => 'can_access_admin',
    ];
}

/**
 * Map legacy permission names to canonical ones and de-duplicate.
 *
 * @param array<int, mixed> $permissions
 * @return array<int, string>
 */
function bb_normalize_role_permissions(array $permissions): array
{
    $map = bb_legacy_permission_map();
    $out = [];
    foreach ($permissions as $permission) {
        if (!is_string($permission)) {
            continue;
        }
        $permission = trim($permission);
        if ($permission === '') {
            continue;
        }
        if (isset($map[$permission])) {
            $permission = $map[$permission];
        }
        $out[$permission] = true;
    }
    return array_keys($out);
}

/**
 * Old "can_*" permission names => canonical ones.
 * @return array<string, string>
 */
function bb_legacy_permission_map(): array
{
    return [
        'can_create_threads' => 'threads.create',
        'can_create_posts' => 'posts.create',
        'can_edit_threads' => 'threads.edit',
        'can_delete_threads' => 'threads.delete',
        'can_approve_threads' => 'threads.approve',
        'can_lock_threads' => 'threads.lock',
        'can_sticky_threads' => 'threads.sticky',
        'can_move_threads' => 'threads.move',
        'can_split_threads' => 'threads.split',
        'can_merge_threads' => 'threads.merge',
        'can_copy_threads' => 'threads.copy',
        'can_edit_posts' => 'posts.edit',
        'can_delete_posts' => 'posts.delete',
        'can_edit_own_posts' => 'posts.edit_own',
        'can_delete_own_posts' => 'posts.delete_own',
        'can_ban_users' => 'users.ban',
        'can_suspend_users' => 'users.suspend',
        'can_create_users' => 'users.create',
        'can_delete_users' => 'users.delete',
        'can_edit_users' => 'users.edit',
        'can_manage_roles' => 'roles.manage',
        'can_manage_categories' => 'categories.manage',
        'can_manage_settings' => 'settings.manage',
        'can_manage_plugins' => 'plugins.manage',
        'can_manage_themes' => 'themes.manage',
        'can_manage_langs' => 'langs.manage',
    ];
}
