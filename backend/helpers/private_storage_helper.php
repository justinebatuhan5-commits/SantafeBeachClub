<?php
require_once __DIR__ . '/../config/env_loader.php';
load_env(__DIR__ . '/../../.env');

function private_path_within(string $path, string $base): bool
{
    $path = rtrim(str_replace('\\', '/', $path), '/');
    $base = rtrim(str_replace('\\', '/', $base), '/');
    if (PHP_OS_FAMILY === 'Windows') {
        $path = strtolower($path);
        $base = strtolower($base);
    }
    return $path === $base || str_starts_with($path, $base . '/');
}

/** Resolve storage outside both the application and the server document root. */
function private_storage_root(bool $create = false): string
{
    $project = realpath(__DIR__ . '/../..');
    $envDocRoot = getenv('PRIVATE_STORAGE_DOCUMENT_ROOT') ?: ($_ENV['PRIVATE_STORAGE_DOCUMENT_ROOT'] ?? ($_SERVER['PRIVATE_STORAGE_DOCUMENT_ROOT'] ?? null));
    $documentRoot = realpath($envDocRoot ?: (($_SERVER['DOCUMENT_ROOT'] ?? '') ?: dirname($project)));
    if ($documentRoot === false) {
        throw new RuntimeException('Cannot resolve the document root.');
    }
    $envStorageDir = getenv('PRIVATE_STORAGE_DIR') ?: ($_ENV['PRIVATE_STORAGE_DIR'] ?? ($_SERVER['PRIVATE_STORAGE_DIR'] ?? null));
    $configured = $envStorageDir ?: dirname($documentRoot) . '/SantaBeachClub-private';
    if (!preg_match('~^(?:[A-Za-z]:[/\\\\]|/)~', $configured) || preg_match('~(?:^|[/\\\\])\.\.(?:[/\\\\]|$)~', $configured)) {
        throw new RuntimeException('Private storage requires an absolute path without parent segments.');
    }
    // Resolve the existing ancestor before creating anything, including symlinks.
    $ancestor = $configured;
    while (!file_exists($ancestor) && dirname($ancestor) !== $ancestor) {
        $ancestor = dirname($ancestor);
    }
    $resolvedAncestor = realpath($ancestor);
    if ($resolvedAncestor === false) {
        throw new RuntimeException('PHP cannot resolve the private storage path. Check folder permissions and the hosting open_basedir restriction.');
    }
    // Validate the future path through its nearest existing ancestor before
    // mkdir, including cases where that ancestor resolves through a symlink.
    $suffix = substr($configured, strlen($ancestor));
    $prospective = rtrim($resolvedAncestor, '/\\') . $suffix;
    if (private_path_within($prospective, $documentRoot) || private_path_within($prospective, $project)) {
        throw new RuntimeException('Private storage must be outside the web root.');
    }
    // If the configured folder already exists, ensure it is outside documentRoot and project.
    if (file_exists($configured)) {
        $resolvedConfigured = realpath($configured);
        if ($resolvedConfigured !== false && (private_path_within($resolvedConfigured, $documentRoot) || private_path_within($resolvedConfigured, $project))) {
            throw new RuntimeException('Private storage must be outside the web root.');
        }
    }
    if (!is_dir($configured) && $create && !mkdir($configured, 0755, true) && !is_dir($configured)) {
        throw new RuntimeException('Cannot create private storage.');
    }
    $root = realpath($configured);
    if ($root === false || !is_dir($root) || private_path_within($root, $documentRoot) || private_path_within($root, $project)) {
        throw new RuntimeException('Private storage is unavailable or inside the web root.');
    }
    return $root;
}

function private_storage_directory(string $kind, bool $create = false): string
{
    if (!in_array($kind, ['receipts', 'avatars', 'discount_ids'], true)) {
        throw new RuntimeException('Invalid storage category.');
    }
    $root = private_storage_root($create);
    $directory = $root . DIRECTORY_SEPARATOR . $kind;
    if (!is_dir($directory) && $create && !mkdir($directory, 0755) && !is_dir($directory)) {
        throw new RuntimeException('Cannot create storage category.');
    }
    $resolved = realpath($directory);
    if ($resolved === false || !is_dir($resolved) || !private_path_within($resolved, $root)) {
        throw new RuntimeException('Invalid storage category path.');
    }
    return $resolved;
}

function private_storage_file(string $key): ?string
{
    if (!preg_match('~\A(receipts|avatars|discount_ids)/([a-zA-Z0-9_-]+\.(?:jpg|jpeg|png|webp|gif|pdf))\z~', $key, $parts)) {
        return null;
    }
    $directory = private_storage_directory($parts[1]);
    $path = realpath($directory . DIRECTORY_SEPARATOR . $parts[2]);
    return $path !== false && is_file($path) && private_path_within($path, $directory) ? $path : null;
}

function private_storage_valid_key(string $key): bool
{
    return (bool)preg_match('~\A(receipts|avatars|discount_ids)/([a-zA-Z0-9_-]+\.(?:jpg|jpeg|png|webp|gif|pdf))\z~', $key);
}

function private_storage_resolve_db(?mysqli $conn = null): ?mysqli
{
    if ($conn instanceof mysqli) {
        return $conn;
    }
    if (isset($GLOBALS['conn']) && $GLOBALS['conn'] instanceof mysqli) {
        return $GLOBALS['conn'];
    }
    return null;
}

function private_storage_db_save(string $key, string $bytes, string $mimeType, ?mysqli $conn = null): bool
{
    if (!private_storage_valid_key($key) || $bytes === '') {
        return false;
    }
    $db = private_storage_resolve_db($conn);
    if (!$db) {
        return false;
    }
    try {
        $stmt = $db->prepare(
            "INSERT INTO private_files (file_key, mime_type, size_bytes, content)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE mime_type = VALUES(mime_type), size_bytes = VALUES(size_bytes), content = VALUES(content)"
        );
        if (!$stmt) {
            return false;
        }
        $size = strlen($bytes);
        $null = null;
        $stmt->bind_param('ssib', $key, $mimeType, $size, $null);
        $stmt->send_long_data(3, $bytes);
        $ok = $stmt->execute();
        $stmt->close();
        return $ok;
    } catch (Throwable $e) {
        error_log('private_storage_db_save failed: ' . $e->getMessage());
        return false;
    }
}

function private_storage_db_get(string $key, ?mysqli $conn = null): ?array
{
    if (!private_storage_valid_key($key)) {
        return null;
    }
    $db = private_storage_resolve_db($conn);
    if (!$db) {
        return null;
    }
    try {
        $stmt = $db->prepare("SELECT mime_type, size_bytes, content FROM private_files WHERE file_key = ? LIMIT 1");
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param('s', $key);
        $stmt->execute();
        $stmt->store_result();
        if ($stmt->num_rows === 0) {
            $stmt->close();
            return null;
        }
        $mime = '';
        $size = 0;
        $content = null;
        $stmt->bind_result($mime, $size, $content);
        $stmt->fetch();
        $stmt->close();
        if (!is_string($content) || $content === '') {
            return null;
        }
        return [
            'mime_type'  => (string)$mime,
            'size_bytes' => (int)$size,
            'content'    => $content,
        ];
    } catch (Throwable $e) {
        error_log('private_storage_db_get failed: ' . $e->getMessage());
        return null;
    }
}

function private_storage_db_exists(string $key, ?mysqli $conn = null): bool
{
    if (!private_storage_valid_key($key)) {
        return false;
    }
    $db = private_storage_resolve_db($conn);
    if (!$db) {
        return false;
    }
    try {
        $stmt = $db->prepare("SELECT 1 FROM private_files WHERE file_key = ? LIMIT 1");
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('s', $key);
        $stmt->execute();
        $stmt->store_result();
        $found = $stmt->num_rows > 0;
        $stmt->close();
        return $found;
    } catch (Throwable $e) {
        return false;
    }
}

function private_storage_exists(string $key, ?mysqli $conn = null): bool
{
    if (!private_storage_valid_key($key)) {
        return false;
    }
    try {
        if (private_storage_file($key) !== null) {
            return true;
        }
    } catch (Throwable $e) {
        // Fall through to DB check when disk storage is unavailable
    }
    return private_storage_db_exists($key, $conn);
}

function private_storage_delete(string $key, ?mysqli $conn = null): void
{
    if (!private_storage_valid_key($key)) {
        return;
    }
    try {
        $path = private_storage_file($key);
        if ($path !== null && is_file($path)) {
            @unlink($path);
        }
    } catch (Throwable $e) {
        // Ignore disk cleanup failure
    }
    $db = private_storage_resolve_db($conn);
    if ($db) {
        try {
            $stmt = $db->prepare("DELETE FROM private_files WHERE file_key = ? LIMIT 1");
            if ($stmt) {
                $stmt->bind_param('s', $key);
                $stmt->execute();
                $stmt->close();
            }
        } catch (Throwable $e) {
            // Ignore DB cleanup failure
        }
    }
}

function store_private_receipt(string $temporaryFile, string $filename, ?mysqli $conn = null): bool
{
    if (!preg_match('~\A[a-zA-Z0-9_-]+\.(?:jpg|jpeg|png|pdf)\z~', $filename)) return false;
    if (!is_file($temporaryFile) || !is_readable($temporaryFile)) return false;

    $bytes = @file_get_contents($temporaryFile);
    $mimeType = 'application/octet-stream';
    if (is_string($bytes) && $bytes !== '' && function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo) {
            $detected = finfo_buffer($finfo, $bytes);
            if (is_string($detected) && $detected !== '') {
                $mimeType = $detected;
            }
            finfo_close($finfo);
        }
    }

    $savedToDb = (is_string($bytes) && $bytes !== '')
        ? private_storage_db_save('receipts/' . $filename, $bytes, $mimeType, $conn)
        : false;

    $savedToDisk = false;
    try {
        $destination = private_storage_directory('receipts', true) . DIRECTORY_SEPARATOR . $filename;
        if (!file_exists($destination)) {
            $savedToDisk = move_uploaded_file($temporaryFile, $destination);
            if (!$savedToDisk && is_string($bytes) && $bytes !== '') {
                $savedToDisk = (@file_put_contents($destination, $bytes, LOCK_EX) !== false);
            }
        }
    } catch (RuntimeException $e) {
        error_log('Private receipt disk storage is unavailable: ' . $e->getMessage());
    }

    return $savedToDb || $savedToDisk;
}
