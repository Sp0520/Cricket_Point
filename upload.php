<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

function ensure_upload_dirs(): void
{
    if (!is_dir(UPLOAD_DIR_PLAYERS)) {
        mkdir(UPLOAD_DIR_PLAYERS, 0755, true);
    }
}

/**
 * Optional persistent Cloudinary upload for Render (where local disk resets on redeploy).
 * Set CLOUDINARY_CLOUD_NAME + either CLOUDINARY_UPLOAD_PRESET (unsigned)
 * or CLOUDINARY_API_KEY + CLOUDINARY_API_SECRET (signed) in Environment Variables.
 */
function upload_to_cloudinary(string $tmpFilePath, string $mimeType): ?string
{
    $cloudName = (string)env('CLOUDINARY_CLOUD_NAME', '');
    if ($cloudName === '' || !function_exists('curl_init')) {
        return null;
    }

    $preset = (string)env('CLOUDINARY_UPLOAD_PRESET', '');
    $apiKey = (string)env('CLOUDINARY_API_KEY', '');
    $apiSecret = (string)env('CLOUDINARY_API_SECRET', '');
    if ($preset === '' && ($apiKey === '' || $apiSecret === '')) {
        return null;
    }

    $post = [
        'file' => new CURLFile($tmpFilePath, $mimeType),
        'folder' => 'cricketpoints/players',
    ];
    if ($preset !== '') {
        $post['upload_preset'] = $preset;
    } else {
        $timestamp = time();
        $toSign = "folder=cricketpoints/players&timestamp={$timestamp}{$apiSecret}";
        $post['api_key'] = $apiKey;
        $post['timestamp'] = $timestamp;
        $post['signature'] = sha1($toSign);
    }

    $ch = curl_init("https://api.cloudinary.com/v1_1/{$cloudName}/image/upload");
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $post,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
    ]);
    $resp = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($resp === false || $httpCode < 200 || $httpCode >= 300) {
        return null;
    }
    $decoded = json_decode((string)$resp, true);
    return is_array($decoded) && !empty($decoded['secure_url']) ? (string)$decoded['secure_url'] : null;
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

    // Prefer persistent Cloudinary storage when configured
    $cloudUrl = upload_to_cloudinary($tmp, $detectedMime);
    if ($cloudUrl !== null) {
        return $cloudUrl;
    }

    ensure_upload_dirs();
    $name = bin2hex(random_bytes(12)) . '.' . $allowedMimes[$detectedMime];
    $dest = UPLOAD_DIR_PLAYERS . '/' . $name;

    if (!move_uploaded_file($tmp, $dest)) {
        return null;
    }

    return UPLOAD_URL_PLAYERS . '/' . $name;
}
