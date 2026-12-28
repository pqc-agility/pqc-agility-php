<?php

declare(strict_types=1);

namespace PqcAgility;

/**
 * Loads the PQC Agility C library through PHP FFI.
 *
 * The declarations mirror `crates/pqc-agility-ffi/include/pqc_agility.h` of the Rust repository;
 * a test checks that they declare the same functions.
 *
 * @internal
 */
final class Library
{
    public const OK = 0;

    /** The C ABI major version this package is written for (`PQCA_ABI_MAJOR` in the header). */
    public const ABI_MAJOR = 2;

    public const CDEF = <<<'C'
        typedef uint64_t pqca_engine;
        typedef uint64_t pqca_provisioning;
        typedef uint64_t pqca_erasure;
        typedef uint64_t pqca_core;

        const char *pqca_version(void);
        int pqca_abi_major(void);

        int pqca_engine_open(const char *config_json, pqca_engine *out, char **error_json);
        void pqca_engine_close(pqca_engine engine);
        int pqca_engine_call(pqca_engine engine, const char *operation, const char *request_json,
                             char **response_json, char **error_json);

        int pqca_provisioning_open(const char *config_json, pqca_provisioning *out, char **error_json);
        void pqca_provisioning_close(pqca_provisioning handle);
        int pqca_provisioning_call(pqca_provisioning handle, const char *operation,
                                   const char *request_json, char **response_json, char **error_json);

        int pqca_erasure_open(const char *config_json, pqca_erasure *out, char **error_json);
        void pqca_erasure_close(pqca_erasure handle);
        int pqca_erasure_call(pqca_erasure handle, const char *operation, const char *request_json,
                              char **response_json, char **error_json);

        int pqca_core_open(const char *config_json, pqca_core *out, char **error_json);
        void pqca_core_close(pqca_core core);
        int pqca_core_call(pqca_core core, const char *operation, const char *request_json,
                           char **response_json, char **error_json);

        void pqca_string_free(char *s);
        C;

    private static ?\FFI $ffi = null;

    private function __construct()
    {
    }

    /**
     * Why FFI refused to load the library. PHP's default `ffi.enable=preload` allows FFI only on the
     * command line and in preloaded files, so a web server that does not preload the package
     * lands here; so does a library from 0.1.0-beta.4 or older, which lacks pqca_abi_major.
     */
    private static function loadError(\FFI\Exception $e, string $path): PqcaException
    {
        if (str_contains($e->getMessage(), 'ffi.enable')) {
            return new PqcaException(
                'unsupported',
                'PHP allows FFI here only in preloaded files (ffi.enable=' . ini_get('ffi.enable') . '): '
                . 'preload this package with opcache.preload=vendor/pqc-agility/pqc-agility/preload.php, '
                . 'see https://pqcagility.dev/docs/php/#in-applications',
            );
        }
        if (str_contains($e->getMessage(), 'pqca_abi_major')) {
            return new PqcaException(
                'unsupported',
                'the installed native library has C ABI 1; this package needs C ABI '
                . self::ABI_MAJOR . ': run vendor/bin/pqca-install',
            );
        }
        return new PqcaException('library_not_found', "the native library at {$path} could not be loaded");
    }

    /** The library version. */
    public static function version(): string
    {
        return self::ffi()->pqca_version();
    }

    /**
     * The loaded library (loaded once per process or thread). A library built for another C ABI
     * major version is refused (0.1.0-beta.4 and older have no pqca_abi_major).
     */
    public static function ffi(): \FFI
    {
        if (self::$ffi === null) {
            $path = self::locate();
            try {
                $ffi = \FFI::cdef(self::CDEF, $path);
            } catch (\FFI\Exception $e) {
                throw self::loadError($e, $path);
            }
            try {
                $major = $ffi->pqca_abi_major();
            } catch (\FFI\Exception) {
                $major = 1;
            }
            if ($major !== self::ABI_MAJOR) {
                throw new PqcaException(
                    'unsupported',
                    "the installed native library has C ABI {$major}; this package needs C ABI "
                    . self::ABI_MAJOR . ': run vendor/bin/pqca-install',
                );
            }
            self::$ffi = $ffi;
        }
        return self::$ffi;
    }

    /**
     * Reads a string returned by the library, then has the library wipe and free it.
     *
     * Outputs are plain pointers passed with `FFI::addr()`: reading an element of a new `char *[1]`
     * leaks its type in PHP's FFI (seen in 8.5 and 8.6), which a long-running worker would accumulate.
     *
     * @param \FFI\CData $text a `char *` output
     */
    public static function take(\FFI\CData $text): ?string
    {
        if (\FFI::isNull($text)) {
            return null;
        }
        try {
            return \FFI::string($text);
        } finally {
            self::ffi()->pqca_string_free($text);
        }
    }

    /** The library's file name on an operating system. */
    public static function fileName(string $family = PHP_OS_FAMILY): string
    {
        return match ($family) {
            'Windows' => 'pqc_agility.dll',
            'Darwin' => 'libpqc_agility.dylib',
            default => 'libpqc_agility.so',
        };
    }

    /** `PQCA_LIBRARY` if set, else the copy bundled in this package's `lib` folder. */
    private static function locate(): string
    {
        $explicit = getenv('PQCA_LIBRARY');
        if (is_string($explicit) && $explicit !== '') {
            // An absolute path only: a bare name would be searched for in system folders.
            if (!preg_match('~^(/|[A-Za-z]:[\\\\/]|\\\\\\\\)~', $explicit) || !is_file($explicit)) {
                throw new PqcaException('library_not_found', 'PQCA_LIBRARY is not the absolute path of a file');
            }
            return $explicit;
        }
        $name = self::fileName();
        $bundled = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . $name;
        if (!is_file($bundled)) {
            throw new PqcaException(
                'library_not_found',
                "run vendor/bin/pqca-install, or set PQCA_LIBRARY to the path of {$name}",
            );
        }
        return $bundled;
    }
}
