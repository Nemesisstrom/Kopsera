<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    http_response_code(403);
    exit('403 Forbidden - Direct access is not allowed.');
}

/**
 * Menjalankan operasi database dalam transaksi atomik (ACID).
 */
function runTransaction(PDO $pdo, callable $callback): mixed
{
    if ($pdo->inTransaction()) {
        return $callback($pdo);
    }

    try {
        $pdo->beginTransaction();
        $result = $callback($pdo);
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Validasi dan simpan file upload menggunakan UPLOAD_PATH & MAX_UPLOAD_SIZE_BYTES.
 */
function uploadSecureDocument(
    array $file,
    string $subDir = 'bast',
    int $maxBytes = MAX_UPLOAD_SIZE_BYTES
): string {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Gagal mengunggah berkas dokumen.');
    }

    if (($file['size'] ?? 0) > $maxBytes) {
        $maxMb = round($maxBytes / (1024 * 1024), 1);
        throw new RuntimeException("Ukuran berkas melebihi batas maksimal {$maxMb} MB.");
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime  = $finfo->file($file['tmp_name']);

    $allowedMimes = [
        'image/jpeg'      => 'jpg',
        'image/png'       => 'png',
        'image/webp'      => 'webp',
        'application/pdf' => 'pdf',
    ];

    if (!isset($allowedMimes[$mime])) {
        throw new RuntimeException('Format berkas tidak diizinkan. Gunakan JPG, PNG, WEBP, atau PDF.');
    }

    $cleanSubDir = trim($subDir, '/\\');
    $targetDir   = UPLOAD_PATH . DIRECTORY_SEPARATOR . $cleanSubDir;

    if (!is_dir($targetDir) && !mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
        throw new RuntimeException('Gagal membuat direktori penyimpanan unggahan.');
    }

    $filename   = sprintf('%s_%s.%s', date('YmdHis'), bin2hex(random_bytes(8)), $allowedMimes[$mime]);
    $targetPath = $targetDir . DIRECTORY_SEPARATOR . $filename;

    if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
        throw new RuntimeException('Gagal memindahkan berkas ke penyimpanan server.');
    }

    return 'uploads/' . $cleanSubDir . '/' . $filename;
}