<?php

declare(strict_types=1);

namespace PqcAgility;

/**
 * Installs the native library of the Rust core into this package's `lib` folder: used by
 * `vendor/bin/pqca-install`.
 *
 * `native.json` names one release of the Rust repository and the SHA-256 of its archive for each
 * platform. An archive with another hash is never unpacked.
 *
 * @internal
 */
final class Installer
{
    private const RELEASES = 'https://github.com/pqc-agility/pqc-agility-rust/releases/download/';

    private const MAX_BYTES = 64 * 1024 * 1024;

    /** @param array{release: string, sha256: array<string, string>} $native */
    public function __construct(private readonly array $native, private readonly string $libDir)
    {
    }

    /** The installer of this package. */
    public static function ofPackage(): self
    {
        $root = dirname(__DIR__);
        $native = json_decode((string) file_get_contents("{$root}/native.json"), true, 8, JSON_THROW_ON_ERROR);
        return new self($native, "{$root}/lib");
    }

    /** The release name of a platform, such as `x86_64-linux-gnu`; by default, of this one. */
    public static function platform(
        string $family = PHP_OS_FAMILY,
        ?string $machine = null,
        int $intSize = PHP_INT_SIZE,
        ?bool $musl = null,
    ): string {
        $machine ??= php_uname('m');
        $arch = match (strtolower($machine)) {
            'x86_64', 'amd64' => 'x86_64',
            'aarch64', 'arm64' => 'aarch64',
            default => null,
        };
        $os = match ($family) {
            'Linux' => 'linux-gnu',
            'Darwin' => 'macos',
            'Windows' => 'windows',
            default => null,
        };
        if ($family === 'Linux' && ($musl ?? self::isMusl())) {
            throw new PqcaException('unsupported_platform', 'this Linux uses musl (such as Alpine); the library needs '
                . 'glibc 2.28 or later. Use a glibc-based image, or build the library and set PQCA_LIBRARY');
        }
        if ($arch === null || $os === null || $intSize !== 8 || ($os === 'windows' && $arch !== 'x86_64')) {
            throw new PqcaException('unsupported_platform', "there is no library for {$family} {$machine}, "
                . ($intSize * 8) . '-bit PHP; build it and set PQCA_LIBRARY');
        }
        return "{$arch}-{$os}";
    }

    /** The address of a platform's archive. */
    public function url(string $platform): string
    {
        return self::RELEASES . $this->native['release'] . '/' . $this->folder($platform) . '.tar.gz';
    }

    /** Downloads a platform's archive; {@see install()} checks it. */
    public function download(string $platform): string
    {
        if (!extension_loaded('openssl')) {
            throw new PqcaException('download_failed', 'the openssl extension is needed to download over HTTPS');
        }
        $context = stream_context_create([
            'http' => ['timeout' => 60, 'user_agent' => 'pqca-install'],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $bytes = @file_get_contents($this->url($platform), false, $context, 0, self::MAX_BYTES);
        if ($bytes === false || $bytes === '') {
            throw new PqcaException('download_failed', 'could not download ' . $this->url($platform)
                . '; download it another way and pass it with --from');
        }
        return $bytes;
    }

    /** Checks an archive's SHA-256, then unpacks the library; returns the library's path. */
    public function install(string $platform, string $archive): string
    {
        $expected = $this->native['sha256'][$platform] ?? null;
        if (!is_string($expected) || !preg_match('/^[0-9a-f]{64}$/', $expected)) {
            throw new PqcaException('unsupported_platform', "native.json has no SHA-256 for {$platform}");
        }
        $actual = hash('sha256', $archive);
        if (!hash_equals($expected, $actual)) {
            throw new PqcaException('hash_mismatch', "the archive's SHA-256 is {$actual}, not {$expected}; "
                . 'nothing was installed');
        }
        $name = Library::fileName(match (true) {
            str_ends_with($platform, 'windows') => 'Windows',
            str_ends_with($platform, 'macos') => 'Darwin',
            default => 'Linux',
        });
        $library = self::member($archive, $this->folder($platform) . '/' . $name);
        if (!is_dir($this->libDir) && !@mkdir($this->libDir, 0755, true) && !is_dir($this->libDir)) {
            throw new PqcaException('io_error', "cannot create {$this->libDir}");
        }
        $target = $this->libDir . DIRECTORY_SEPARATOR . $name;
        // Written beside the target, then renamed: a running application never sees half a file.
        $temporary = $target . '.' . bin2hex(random_bytes(6));
        if (@file_put_contents($temporary, $library) !== strlen($library) || !@rename($temporary, $target)) {
            @unlink($temporary);
            throw new PqcaException('io_error', "cannot write {$target}; is the library in use?");
        }
        @chmod($target, 0644);
        return $target;
    }

    private function folder(string $platform): string
    {
        return 'pqc-agility-c-' . substr($this->native['release'], 1) . '-' . $platform;
    }

    /** One regular file of a gzipped tar archive. */
    private static function member(string $archive, string $path): string
    {
        $tar = @gzdecode($archive, 4 * self::MAX_BYTES);
        for ($at = 0, $end = strlen((string) $tar); $at + 512 <= $end; $at += 512 + intdiv($size + 511, 512) * 512) {
            $header = substr((string) $tar, $at, 512);
            $size = (int) octdec(trim(substr($header, 124, 12), " \0"));
            if (rtrim(substr($header, 0, 100), "\0") === $path && ($header[156] === '0' || $header[156] === "\0")) {
                $bytes = substr((string) $tar, $at + 512, $size);
                if ($size > 0 && strlen($bytes) === $size) {
                    return $bytes;
                }
            }
        }
        throw new PqcaException('invalid_archive', "the archive does not contain {$path}");
    }

    private static function isMusl(): bool
    {
        return glob('/lib/ld-musl-*') && !glob('/lib*/ld-linux-*');
    }
}
