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

    public const CDEF = <<<'C'
        typedef struct pqca_engine pqca_engine;
        typedef struct pqca_provisioning pqca_provisioning;
        typedef struct pqca_core pqca_core;

        const char *pqca_version(void);

        int pqca_engine_open(const char *config_json, pqca_engine **out, char **error_json);
        void pqca_engine_close(pqca_engine *engine);
        int pqca_engine_call(const pqca_engine *engine, const char *operation, const char *request_json,
                             char **response_json, char **error_json);

        int pqca_provisioning_open(const char *config_json, pqca_provisioning **out, char **error_json);
        void pqca_provisioning_close(pqca_provisioning *handle);
        int pqca_provisioning_call(const pqca_provisioning *handle, const char *operation,
                                   const char *request_json, char **response_json, char **error_json);

        int pqca_core_open(const char *config_json, pqca_core **out, char **error_json);
        void pqca_core_close(pqca_core *core);
        int pqca_core_call(const pqca_core *core, const char *operation, const char *request_json,
                           char **response_json, char **error_json);

        void pqca_string_free(char *s);
        C;

    /**
     * The erasure functions, declared apart and loaded on first use: libraries up to 0.1.0-beta.4
     * do not have them, and PHP's FFI refuses a library that lacks a declared function.
     */
    public const ERASURE_CDEF = <<<'C'
        typedef struct pqca_erasure pqca_erasure;

        int pqca_erasure_open(const char *config_json, pqca_erasure **out, char **error_json);
        void pqca_erasure_close(pqca_erasure *handle);
        int pqca_erasure_call(const pqca_erasure *handle, const char *operation, const char *request_json,
                              char **response_json, char **error_json);

        void pqca_string_free(char *s);
        C;

    private static ?\FFI $ffi = null;
    private static ?\FFI $erasure = null;

    private function __construct()
    {
    }

    /** The library version. */
    public static function version(): string
    {
        return self::ffi()->pqca_version();
    }

    /** The loaded library (loaded once per process or thread). */
    public static function ffi(): \FFI
    {
        return self::$ffi ??= \FFI::cdef(self::CDEF, self::locate());
    }

    /** The erasure functions of the loaded library; fails with `unsupported` on older libraries. */
    public static function erasureFfi(): \FFI
    {
        try {
            return self::$erasure ??= \FFI::cdef(self::ERASURE_CDEF, self::locate());
        } catch (\FFI\Exception) {
            throw new PqcaException(
                'unsupported',
                'the installed native library has no erasure functions (released after 0.1.0-beta.4)',
            );
        }
    }

    /**
     * Reads a string returned by the library, then has the library wipe and free it.
     *
     * Outputs are plain pointers passed with `FFI::addr()`: reading an element of a new `char *[1]`
     * leaks its type in PHP's FFI (seen in 8.5 and 8.6), which a long-running worker would accumulate.
     *
     * @param \FFI\CData $text a `char *` output
     * @param \FFI|null $ffi the declarations the string came from (default: the main ones)
     */
    public static function take(\FFI\CData $text, ?\FFI $ffi = null): ?string
    {
        if (\FFI::isNull($text)) {
            return null;
        }
        try {
            return \FFI::string($text);
        } finally {
            ($ffi ?? self::ffi())->pqca_string_free($text);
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
