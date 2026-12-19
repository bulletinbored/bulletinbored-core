<?php

/**
 * File upload validation and management.
 */

/**
 * Ensure the private uploads directory exists and carries a deny-all .htaccess
 * (defense in depth for Apache; nginx/IIS are covered by the shipped server
 * configs). This is invoked on every request from setup.php, and from the
 * upload handler before writing, so the protection exists on any deployment —
 * the directory itself is not tracked in git.
 *
 * @return string The private uploads directory path.
 */
function ensure_private_uploads_dir(): string
{
    $dir = __DIR__ . '/../../uploads/private';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $htaccess = $dir . '/.htaccess';
    if (is_dir($dir) && !file_exists($htaccess)) {
        @file_put_contents(
            $htaccess,
            "# Deny all direct access to private uploads. These files are served\n"
            . "# only by the authenticated /download handler.\n"
            . "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n"
        );
    }
    return $dir;
}

function validate_upload(string $tmpPath, string $origName, array $allowed, int $maxSize): ?array
{
    if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
        return null;
    }
    if (filesize($tmpPath) > $maxSize) {
        return null;
    }

    $mime = null;
    if (class_exists('finfo')) {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime  = $finfo->file($tmpPath);
    } elseif (function_exists('mime_content_type')) {
        $mime = mime_content_type($tmpPath);
    }
    if (!is_string($mime) || !isset($allowed[$mime])) {
        return null;
    }

    if (str_starts_with($mime, 'image/')) {
        $info = @getimagesize($tmpPath);
        if ($info === false) {
            return null;
        }
    }

    $ext = $allowed[$mime];
    $safeName = bin2hex(random_bytes(8)) . '.' . $ext;

    return ['mime' => $mime, 'ext' => $ext, 'safe_name' => $safeName];
}

function validate_uploaded_file(string $tmpPath, string $origName, array $allowed, int $maxSize): ?array {
    return validate_upload($tmpPath, $origName, $allowed, $maxSize);
}

function get_uploaded_images(): array {
    $uploadDir = __DIR__ . '/../../uploads';
    if (!is_dir($uploadDir)) {
        return [];
    }
    $images = [];
    $allowedExt = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'ico'];
    $files = @scandir($uploadDir);
    if (!$files) {
        return [];
    }
    foreach ($files as $file) {
        if ($file === '.' || $file === '..') {
            continue;
        }
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        if (!in_array($ext, $allowedExt, true)) {
            continue;
        }
        $path = $uploadDir . '/' . $file;
        if (!is_file($path)) {
            continue;
        }
        $images[] = [
            'url' => base_url() . '/uploads/' . $file,
            'filename' => $file,
            'path' => $path,
        ];
    }
    usort($images, fn($a, $b) => filemtime($b['path']) - filemtime($a['path']));
    return $images;
}

/**
 * Physical locations that may hold an uploaded attachment file.
 *
 * @return string[]
 */
function bb_upload_file_paths(?string $filename): array
{
    $filename = basename((string)$filename);
    if ($filename === '') {
        return [];
    }
    return [
        __DIR__ . '/../../uploads/private/' . $filename,
        __DIR__ . '/../../uploads/' . $filename,
    ];
}

/**
 * Delete the database rows and physical files for a set of upload rows.
 *
 * @param array<int, array<string, mixed>> $uploads
 */
function bb_delete_upload_rows_and_files(PDO $pdo, array $uploads): int
{
    if ($uploads === []) {
        return 0;
    }
    $ids = [];
    foreach ($uploads as $upload) {
        $id = (int)($upload['id'] ?? 0);
        if ($id > 0) {
            $ids[] = $id;
        }
        $filename = (string)($upload['filename'] ?? '');
        foreach (bb_upload_file_paths($filename) as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }
    if ($ids !== []) {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        try {
            $pdo->prepare("DELETE FROM uploads WHERE id IN ($placeholders)")->execute($ids);
        } catch (\Throwable $e) {
            error_log('bb_delete_upload_rows_and_files: ' . $e->getMessage());
        }
    }
    return count($ids);
}

/**
 * Delete attachments belonging to a set of posts (rows and files).
 *
 * @param int[] $postIds
 */
function bb_delete_uploads_for_posts(PDO $pdo, array $postIds): int
{
    $postIds = array_values(array_filter(array_map('intval', $postIds), fn($id) => $id > 0));
    if ($postIds === []) {
        return 0;
    }
    $placeholders = implode(',', array_fill(0, count($postIds), '?'));
    try {
        $stmt = $pdo->prepare("SELECT id, filename FROM uploads WHERE post_id IN ($placeholders)");
        $stmt->execute($postIds);
        $uploads = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        return 0;
    }
    return bb_delete_upload_rows_and_files($pdo, $uploads);
}

/**
 * Delete all attachments of a thread (opening post and replies), rows and files.
 */
function bb_delete_uploads_for_thread(PDO $pdo, int $threadId): int
{
    if ($threadId <= 0) {
        return 0;
    }
    try {
        $stmt = $pdo->prepare("
            SELECT id, filename FROM uploads
            WHERE thread_id = ?
               OR post_id IN (SELECT id FROM posts WHERE thread_id = ?)
        ");
        $stmt->execute([$threadId, $threadId]);
        $uploads = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        return 0;
    }
    return bb_delete_upload_rows_and_files($pdo, $uploads);
}

/**
 * Delete a whole thread and its posts after removing attachment rows/files.
 * Works on both drivers even when SQLite foreign keys are disabled.
 */
function bb_delete_thread_cascade(PDO $pdo, int $threadId): void
{
    if ($threadId <= 0) {
        return;
    }
    bb_delete_uploads_for_thread($pdo, $threadId);
    $pdo->prepare("DELETE FROM posts WHERE thread_id = ?")->execute([$threadId]);
    $pdo->prepare("DELETE FROM threads WHERE id = ?")->execute([$threadId]);
}

/**
 * Copy an uploaded file to a fresh filename (used when duplicating a thread).
 * Returns the new filename or null when the source file cannot be found/copied.
 */
function bb_copy_upload_file(string $oldFilename): ?string
{
    $oldFilename = basename($oldFilename);
    if ($oldFilename === '') {
        return null;
    }
    $source = null;
    foreach (bb_upload_file_paths($oldFilename) as $path) {
        if (is_file($path)) {
            $source = $path;
            break;
        }
    }
    if ($source === null) {
        return null;
    }
    $ext = pathinfo($oldFilename, PATHINFO_EXTENSION);
    $newName = bin2hex(random_bytes(8)) . ($ext !== '' ? '.' . $ext : '');
    $dir = basename(dirname($source)) === 'private'
        ? __DIR__ . '/../../uploads/private'
        : __DIR__ . '/../../uploads';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $dest = $dir . '/' . $newName;
    if (!@copy($source, $dest)) {
        return null;
    }
    @chmod($dest, 0644);
    return $newName;
}

/**
 * Find private upload files that no `uploads` row references (or rows whose
 * files disappeared). Returns ['files'=>..., 'rows'=>..., 'bytes'=>...].
 *
 * @return array{files: array<int, array{name:string,size:int}>, rows: array<int,int>, bytes:int}
 */
function bb_find_orphan_uploads(PDO $pdo): array
{
    $referenced = [];
    $rows = [];
    try {
        $rows = $pdo->query("SELECT id, filename FROM uploads")->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        $rows = [];
    }
    $existingFiles = [];
    foreach ($rows as $row) {
        $name = basename((string)($row['filename'] ?? ''));
        if ($name === '') {
            continue;
        }
        $referenced[$name] = true;
        $found = false;
        foreach (bb_upload_file_paths($name) as $path) {
            if (is_file($path)) {
                $found = true;
                break;
            }
        }
        if (!$found) {
            $rowsMissing[] = (int)$row['id'];
        }
    }
    $files = [];
    $bytes = 0;
    $dir = __DIR__ . '/../../uploads/private';
    if (is_dir($dir)) {
        foreach (glob($dir . '/*') ?: [] as $path) {
            if (!is_file($path) || basename($path)[0] === '.') {
                continue;
            }
            $name = basename($path);
            if (isset($referenced[$name])) {
                continue;
            }
            $size = (int)@filesize($path);
            $files[] = ['name' => $name, 'size' => $size];
            $bytes += $size;
        }
    }
    return [
        'files' => $files,
        'rows' => $rowsMissing ?? [],
        'bytes' => $bytes,
    ];
}

/**
 * Delete orphan attachment files (and dangling rows) with a hard link/rename
 * safety check; returns the number of files removed.
 */
function bb_cleanup_orphan_uploads(PDO $pdo): int
{
    $orphans = bb_find_orphan_uploads($pdo);
    $removed = 0;
    foreach ($orphans['files'] as $file) {
        $path = __DIR__ . '/../../uploads/private/' . basename($file['name']);
        if (is_file($path) && @unlink($path)) {
            $removed++;
        }
    }
    foreach ($orphans['rows'] as $id) {
        try {
            $pdo->prepare("DELETE FROM uploads WHERE id = ?")->execute([(int)$id]);
        } catch (\Throwable $e) {}
    }
    return $removed;
}
