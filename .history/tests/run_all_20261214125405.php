<?php
declare(strict_types=1);

namespace Kopsera\Tests;

use AssertionError;
use Throwable;

// Wajib dijalankan hanya lewat terminal (CLI), bukan browser
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('403 Forbidden - Test suite hanya dapat dijalankan melalui CLI.');
}

final class TestRunner
{
    private int $passed = 0;
    private int $failed = 0;
    /** @var array<int, string> */
    private array $failures = [];

    public function test(string $description, callable $callback): void
    {
        try {
            $callback($this);
            $this->passed++;
            echo "[PASS] {$description}\n";
        } catch (Throwable $e) {
            $this->failed++;
            $detail = sprintf(
                "[FAIL] %s\n       -> %s (di %s baris %d)",
                $description,
                $e->getMessage(),
                basename($e->getFile()),
                $e->getLine()
            );
            $this->failures[] = $detail;
            echo $detail . "\n";
        }
    }

    public function assertTrue(bool $condition, string $message = 'Ekspektasi bernilai true, tetapi mendapat false.'): void
    {
        if (!$condition) {
            throw new AssertionError($message);
        }
    }

    public function assertFalse(bool $condition, string $message = 'Ekspektasi bernilai false, tetapi mendapat true.'): void
    {
        if ($condition) {
            throw new AssertionError($message);
        }
    }

    public function assertEquals(mixed $expected, mixed $actual, string $message = ''): void
    {
        if ($expected !== $actual) {
            $expStr = var_export($expected, true);
            $actStr = var_export($actual, true);
            $prefix = $message !== '' ? "{$message} | " : '';
            throw new AssertionError("{$prefix}Ekspektasi: {$expStr}, Aktual: {$actStr}");
        }
    }

    /**
     * Memastikan blok kode melempar exception tertentu (untuk pengujian validasi/error).
     */
    public function assertThrows(string $expectedExceptionClass, callable $callback, string $message = ''): void
    {
        try {
            $callback();
        } catch (Throwable $e) {
            if ($e instanceof $expectedExceptionClass) {
                return;
            }
            throw new AssertionError(
                sprintf('Ekspektasi exception %s, tetapi mendapat %s: %s', $expectedExceptionClass, $e::class, $e->getMessage())
            );
        }

        $prefix = $message !== '' ? "{$message} | " : '';
        throw new AssertionError("{$prefix}Ekspektasi exception {$expectedExceptionClass} tidak terjadi.");
    }

    public function summary(): int
    {
        $total = $this->passed + $this->failed;
        echo str_repeat('-', 55) . "\n";
        echo sprintf("Total Pengujian: %d | Lulus: %d | Gagal: %d\n", $total, $this->passed, $this->failed);

        return $this->failed > 0 ? 1 : 0;
    }
}