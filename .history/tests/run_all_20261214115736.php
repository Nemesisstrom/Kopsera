<?php
declare(strict_types=1);

// Wajib dijalankan melalui terminal (CLI), bukan browser
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: Jalankan skrip testing melalui terminal CLI.');
}

// Aktifkan exception otomatis saat fungsi assert() gagal
ini_set('zend.assertions', '1');
ini_set('assert.exception', '1');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../includes/system_helper.php';

$passed = 0;
$failed = 0;

/**
 * Helper sederhana untuk menjalankan satu skenario pengujian.
 */
function testCase(string $testName, callable $callback): void
{
    global $passed, $failed;
    try {
        $callback();
        $passed++;
        echo "[PASS] {$testName}\n";
    } catch (Throwable $e) {
        $failed++;
        echo "[FAIL] {$testName}\n";
        echo "       -> Error: {$e->getMessage()} (Baris {$e->getLine()})\n";
    }
}

echo "=== MEMULAI INTERNAL TESTING KOPSERA ===\n\n";

// ----------------------------------------------------------------------------
// 1. UNIT TEST: Perhitungan Logika Bisnis & Keamanan CSRF
// ----------------------------------------------------------------------------
testCase('Perhitungan berat neto dan deteksi batas toleransi susut', function (): void {
    $grossWeight  = 1000.0;
    $shrinkage    = 25.0; // 2.5% (di atas DEFAULT_SHRINKAGE_TOLERANCE_PCT = 2.00%)
    $netWeight    = max(0.0, round($grossWeight - $shrinkage, 2));
    $shrinkagePct = round(($shrinkage / $grossWeight) * 100, 2);

    assert($netWeight === 975.0, 'Berat neto seharusnya 975.0 kg');
    assert($shrinkagePct > DEFAULT_SHRINKAGE_TOLERANCE_PCT, 'Susut 2.5% harus terdeteksi melebihi toleransi');
});

testCase('Validasi CSRF token menolak token palsu dan menerima token sah', function (): void {
    $_SESSION = [];
    $validToken = generate_csrf_token();

    assert(verify_csrf_token($validToken) === true, 'Token CSRF asli harus diterima');
    assert(verify_csrf_token('token_palsu_123') === false, 'Token CSRF palsu harus ditolak');
    assert(verify_csrf_token(null) === false, 'Token CSRF null harus ditolak');
});

// ----------------------------------------------------------------------------
// 2. NEGATIVE TEST: Validasi Penolakan Input Tidak Sah
// ----------------------------------------------------------------------------
testCase('writeAuditLog() wajib menolak jika alasan (reason) kosong', function (): void {
    $pdo = getDB();
    $exceptionThrown = false;

    try {
        writeAuditLog($pdo, 1, 'supply_tickets', 999, 'TEST_ACTION', null, ['status' => 'OK'], '   ');
    } catch (InvalidArgumentException $e) {
        $exceptionThrown = true;
    }

    assert($exceptionThrown === true, 'Seharusnya melempar InvalidArgumentException saat reason kosong');
});

// ----------------------------------------------------------------------------
// 3. INTEGRATION TEST: Transaksi Database & Rollback Otomatis
// ----------------------------------------------------------------------------
testCase('Integrasi writeAuditLog() menyimpan JSON ke database dan rollback bersih', function (): void {
    $pdo = getDB();
    $pdo->beginTransaction();

    try {
        // Ambil user ID yang ada atau buat user sementara di dalam transaksi uji
        $actorId = (int) $pdo->query("SELECT id FROM users LIMIT 1")->fetchColumn();
        if ($actorId === 0) {
            $pdo->exec("
                INSERT INTO users (name, email, password_hash, role, is_active, created_at)
                VALUES ('Tester CLI', 'tester@kopsera.local', 'hash_dummy', 'SEKUNDER_ADMIN', 1, NOW())
            ");
            $actorId = (int) $pdo->lastInsertId();
        }

        writeAuditLog(
            $pdo,
            $actorId,
            'supply_tickets',
            88888,
            'UNIT_TEST_AUDIT',
            ['status' => 'PENDING'],
            ['status' => 'APPROVED'],
            'Pengujian otomatis internal via CLI'
        );

        $stmt = $pdo->prepare("SELECT reason, new_value_json FROM audit_logs WHERE entity_id = 88888 AND action = 'UNIT_TEST_AUDIT'");
        $stmt->execute();
        $row = $stmt->fetch();

        assert($row !== false, 'Record audit log harus ditemukan setelah insert');
        assert($row['reason'] === 'Pengujian otomatis internal via CLI', 'Isi kolom reason tidak sesuai');

        $decoded = json_decode((string) $row['new_value_json'], true);
        assert(($decoded['status'] ?? '') === 'APPROVED', 'Payload JSON new_value_json tidak sesuai');
    } finally {
        // Batalkan transaksi agar data uji coba tidak tersimpan permanen di MySQL
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
});

echo "\n=== HASIL TESTING: {$passed} PASS, {$failed} FAIL ===\n";
exit($failed > 0 ? 1 : 0);