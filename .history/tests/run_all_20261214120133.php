<?php
declare(strict_types=1);

require_once __DIR__ . '/TestRunner.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../includes/system_helper.php';

$runner = new TestRunner();
$pdo    = getDB();

echo "=== MENJALANKAN INTERNAL TEST SUITE (" . APP_NAME . ") ===\n\n";

// ----------------------------------------------------------------------------
// 1. UNIT TESTING (Keamanan & Kalkulasi Aturan Bisnis)
// ----------------------------------------------------------------------------
$runner->test('Unit: Generate dan validasi CSRF token berjalan akurat', function (TestRunner $t): void {
    $_SESSION = [];
    $token = generate_csrf_token();

    $t->assertTrue(strlen($token) === 64, 'Panjang token hex harus 64 karakter.');
    $t->assertTrue(verify_csrf_token($token), 'Token valid harus terverifikasi true.');
    $t->assertFalse(verify_csrf_token('token_palsu_123'), 'Token salah harus ditolak.');
    $t->assertFalse(verify_csrf_token(null), 'Token null harus ditolak.');
});

$runner->test('Unit: Helper sanitasi e() menetralkan tag HTML/XSS', function (TestRunner $t): void {
    $malicious = '<script>alert("xss")</script>';
    $sanitized = e($malicious);

    $t->assertFalse(str_contains($sanitized, '<script>'), 'Tag script tidak boleh lolos dalam bentuk mentah.');
    $t->assertEquals('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;', $sanitized);
});

$runner->test('Unit: Perhitungan tonase netto dan deteksi batas susut', function (TestRunner $t): void {
    $grossKg      = 1000.0;
    $shrinkageKg  = 25.0; // 2.5% (di atas DEFAULT_SHRINKAGE_TOLERANCE_PCT = 2.00%)
    $netKg        = max(0.0, round($grossKg - $shrinkageKg, 2));
    $shrinkagePct = round(($shrinkageKg / $grossKg) * 100, 2);

    $t->assertEquals(975.0, $netKg);
    $t->assertTrue($shrinkagePct > DEFAULT_SHRINKAGE_TOLERANCE_PCT, 'Susut 2.5% harus terdeteksi melebihi toleransi 2%.');
});

// ----------------------------------------------------------------------------
// 2. VALIDATION & EXCEPTION TESTING
// ----------------------------------------------------------------------------
$runner->test('Validasi: writeAuditLog wajib menolak alasan (reason) kosong', function (TestRunner $t) use ($pdo): void {
    $t->assertThrows(InvalidArgumentException::class, function () use ($pdo): void {
        writeAuditLog($pdo, SYSTEM_USER_ID, 'cooperatives', 1, 'TEST_ACTION', null, ['test' => 1], '   ');
    });
});

// ----------------------------------------------------------------------------
// 3. INTEGRATION TESTING DATABASE (Dengan Auto-Rollback agar DB Tetap Bersih)
// ----------------------------------------------------------------------------
$runner->test('Integrasi DB: Transaksi atomik & pencatatan audit_logs berhasil lalu di-rollback', function (TestRunner $t) use ($pdo): void {
    $pdo->beginTransaction();

    try {
        // Ambil 1 user valid dari database agar foreign key actor_user_id terpenuhi
        $actorId = (int) $pdo->query("SELECT id FROM users LIMIT 1")->fetchColumn();
        $t->assertTrue($actorId > 0, 'Minimal harus ada 1 akun di tabel users untuk pengujian.');

        $beforeCount = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs")->fetchColumn();

        runTransaction($pdo, function (PDO $db) use ($actorId): void {
            writeAuditLog(
                $db,
                $actorId,
                'supply_tickets',
                999999,
                'INTERNAL_TEST_QC',
                ['status' => 'PENDING_QC'],
                ['status' => 'READY_FOR_SETTLEMENT'],
                'Pengujian otomatis internal via CLI'
            );
        });

        $afterCount = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs")->fetchColumn();
        $t->assertEquals($beforeCount + 1, $afterCount, 'Jumlah baris audit_logs harus bertambah 1 selama transaksi.');
    } finally {
        // Batalkan semua perubahan data sehingga database tetap bersih seperti semula
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }

    $finalCount = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs")->fetchColumn();
    $t->assertEquals($beforeCount, $finalCount, 'Data uji harus terhapus otomatis setelah rollback.');
});

$runner->test('Integrasi DB: Pengecekan kesiapan jaringan koperasi primer', function (TestRunner $t) use ($pdo): void {
    $verifiedCount = getVerifiedPrimerCount($pdo);
    $isReady       = isNetworkReadyForContracts($pdo);

    $t->assertEquals($verifiedCount >= MIN_VERIFIED_PRIMERS, $isReady);
});

exit($runner->summary());