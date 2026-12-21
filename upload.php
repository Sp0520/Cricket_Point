<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

function ensure_upload_dirs(): void
{
    if (!is_dir(UPLOAD_DIR_PLAYERS)) {
        mkdir(UPLOAD_DIR_PLAYERS, 0755, true);
    }
}

function save_player_photo(array $file): ?string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
        return null;
    }

    $tmp = (string)($file['tmp_name'] ?? '');
    $orig = (string)($file['name'] ?? '');
    $size = (int)($file['size'] ?? 0);

    if ($tmp === '' || !is_uploaded_file($tmp)) {
        return null;
    }

    if ($size <= 0 || $size > 5000000) {
        return null;
    }

    $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
    $allowedExts = ['jpg', 'jpeg', 'png', 'webp'];
    if (!in_array($ext, $allowedExts, true)) {
        return null;
    }

    // Verify actual file content is a supported image, not just its extension.
    $allowedMimes = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];
    $detectedMime = '';
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo !== false) {
            $mime = finfo_file($finfo, $tmp);
            if (is_string($mime)) {
                $detectedMime = $mime;
            }
            finfo_close($finfo);
        }
    }
    if ($detectedMime === '') {
        $imgInfo = @getimagesize($tmp);
        if (is_array($imgInfo) && isset($imgInfo['mime'])) {
            $detectedMime = (string)$imgInfo['mime'];
        }
    }
    if (!isset($allowedMimes[$detectedMime])) {
        return null;
    }

    ensure_upload_dirs();

    $name = bin2hex(random_bytes(12)) . '.' . $allowedMimes[$detectedMime];

    $dest = UPLOAD_DIR_PLAYERS . '/' . $name;

    if (!move_uploaded_file($tmp, $dest)) {
        return null;
    }

    return UPLOAD_URL_PLAYERS . '/' . $name;
}