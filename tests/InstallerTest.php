<?php

declare(strict_types=1);

namespace PqcAgility\Tests;

use PHPUnit\Framework\TestCase;
use PqcAgility\Installer;

/** The native-library installer, without the network. */
final class InstallerTest extends TestCase
{
    use Support;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pqca-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->dir . DIRECTORY_SEPARATOR . '*') ?: []);
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    private static function archive(string $path, string $bytes): string
    {
        $header = str_pad($path, 100, "\0") . "0000644\0" . "0000000\0" . "0000000\0"
            . sprintf("%011o\0", strlen($bytes)) . "00000000000\0" . '        ' . '0';
        $header = str_pad($header, 512, "\0");
        $header = substr_replace($header, sprintf("%06o\0 ", array_sum(array_map(ord(...), str_split($header)))), 148, 8);
        $padding = str_repeat("\0", (512 - strlen($bytes) % 512) % 512);
        return gzencode($header . $bytes . $padding . str_repeat("\0", 1024));
    }

    private function installer(string $archive): Installer
    {
        return new Installer(
            ['release' => 'v1.2.3', 'sha256' => ['x86_64-linux-gnu' => hash('sha256', $archive)]],
            $this->dir,
        );
    }

    public function testInstallsOnlyTheExpectedArchive(): void
    {
        $library = random_bytes(1500);
        $archive = self::archive('pqc-agility-c-1.2.3-x86_64-linux-gnu/libpqc_agility.so', $library);
        $installer = $this->installer($archive);
        $this->assertReason('hash_mismatch', fn () => $installer->install('x86_64-linux-gnu', $archive . 'x'));
        self::assertDirectoryDoesNotExist($this->dir);
        $this->assertReason('unsupported_platform', fn () => $installer->install('aarch64-macos', $archive));

        $path = $installer->install('x86_64-linux-gnu', $archive);
        self::assertSame($library, file_get_contents($path));
        // Again, over the existing file, leaving no temporary file.
        $installer->install('x86_64-linux-gnu', $archive);
        self::assertCount(1, glob($this->dir . DIRECTORY_SEPARATOR . '*'));
    }

    public function testRefusesAnArchiveWithoutTheLibrary(): void
    {
        foreach ([self::archive('../libpqc_agility.so', 'x'), 'not an archive', gzencode('')] as $archive) {
            // gzdecode() warns about bytes that are not gzip; the installer reports it as a reason.
            $this->assertReason('invalid_archive', fn () => $this->installer($archive)->install('x86_64-linux-gnu', $archive));
        }
    }

    public function testPlatforms(): void
    {
        self::assertSame('x86_64-linux-gnu', Installer::platform('Linux', 'x86_64', 8, false));
        self::assertSame('aarch64-linux-gnu', Installer::platform('Linux', 'aarch64', 8, false));
        self::assertSame('x86_64-linux-musl', Installer::platform('Linux', 'x86_64', 8, true));
        self::assertSame('aarch64-linux-musl', Installer::platform('Linux', 'aarch64', 8, true));
        self::assertSame('aarch64-macos', Installer::platform('Darwin', 'arm64', 8));
        self::assertSame('x86_64-windows', Installer::platform('Windows', 'AMD64', 8));
        foreach ([['Linux', 'riscv64', 8, true], ['Linux', 'riscv64', 8, false], ['Windows', 'AMD64', 4],
            ['Windows', 'ARM64', 8], ['BSD', 'x86_64', 8]] as $arguments) {
            $this->assertReason('unsupported_platform', fn () => Installer::platform(...$arguments));
        }
    }

    public function testNativeJsonCoversEveryPlatform(): void
    {
        $native = json_decode(file_get_contents(dirname(__DIR__) . '/native.json'), true, 8, JSON_THROW_ON_ERROR);
        self::assertMatchesRegularExpression('/^v\d+\.\d+\.\d+(-[a-z]+\.\d+)?$/', $native['release']);
        $platforms = array_keys($native['sha256']);
        sort($platforms);
        self::assertSame(
            ['aarch64-linux-gnu', 'aarch64-linux-musl', 'aarch64-macos',
                'x86_64-linux-gnu', 'x86_64-linux-musl', 'x86_64-macos', 'x86_64-windows'],
            $platforms,
        );
        foreach ($native['sha256'] as $hash) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hash);
        }
        self::assertStringStartsWith(
            'https://github.com/pqc-agility/pqc-agility-rust/releases/download/' . $native['release'] . '/',
            Installer::ofPackage()->url('x86_64-windows'),
        );
    }
}
