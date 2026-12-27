<?php

declare(strict_types=1);

namespace PqcAgility;

/**
 * An open handle of the library. Create it in the request (or worker) that uses it: the library
 * refuses a handle used after `fork()` (reason `forked`), and a handle cannot be cloned or
 * serialized. It closes when it goes out of scope.
 */
abstract class Handle
{
    /** The C name: `engine`, `provisioning`, `erasure`, or `core`. */
    protected const KIND = '';

    /**
     * Each handle kind's operations as the loaded library reports them, asked once per process
     * (per request under PHP-FPM); null for a library that does not report them
     * (0.1.0-beta.4 and older), which then gets every call.
     *
     * @var array<string, list<string>|null>
     */
    private static array $operations = [];

    /** The library's number for the handle; the library checks every use. */
    private ?int $handle = null;

    /**
     * @param array<string, mixed> $config a deployment configuration
     *                                     (spec: interfaces/schemas/deployment-config-v1.schema.json)
     */
    final public function __construct(array $config)
    {
        $ffi = Library::ffi();
        $out = $ffi->new('pqca_' . static::KIND);
        $error = $ffi->new('char *');
        $code = $ffi->{'pqca_' . static::KIND . '_open'}(
            self::encode($config),
            \FFI::addr($out),
            \FFI::addr($error),
        );
        if ($code !== Library::OK) {
            throw self::failure($code, $error);
        }
        $this->handle = $out->cdata;
    }

    /**
     * Runs a named operation; returns the response.
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    final public function call(string $operation, #[\SensitiveParameter] array $request = []): array
    {
        if ($this->handle === null) {
            throw new PqcaException('closed', 'the handle is closed');
        }
        if (str_contains($operation, "\0")) {
            throw new PqcaException('invalid_request', 'operation name');
        }
        if ($operation !== 'operations') {
            if (!array_key_exists(static::KIND, self::$operations)) {
                try {
                    self::$operations[static::KIND] = $this->raw('operations', [])['operations'];
                } catch (PqcaException $e) {
                    if ($e->reason !== 'invalid_request') {
                        throw $e;
                    }
                    self::$operations[static::KIND] = null;
                }
            }
            $known = self::$operations[static::KIND];
            if ($known !== null && !in_array($operation, $known, true)) {
                throw new PqcaException(
                    'unsupported',
                    'the native library ' . Library::version() . ' has no ' . static::KIND
                    . ' operation ' . self::shown($operation),
                );
            }
        }
        return $this->raw($operation, $request);
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    private function raw(string $operation, #[\SensitiveParameter] array $request): array
    {
        $ffi = Library::ffi();
        $response = $ffi->new('char *');
        $error = $ffi->new('char *');
        $code = $ffi->{'pqca_' . static::KIND . '_call'}(
            $this->handle,
            $operation,
            self::encode($request),
            \FFI::addr($response),
            \FFI::addr($error),
        );
        $text = Library::take($response);
        if ($code !== Library::OK) {
            throw self::failure($code, $error);
        }
        return $text === null ? [] : json_decode($text, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    }

    /**
     * Releases the handle; later calls fail with reason `closed`. In a child process after
     * `fork()` the library releases nothing shared with the parent. Closing twice does nothing.
     */
    final public function close(): void
    {
        $handle = $this->handle;
        $this->handle = null;
        if ($handle !== null) {
            Library::ffi()->{'pqca_' . static::KIND . '_close'}($handle);
        }
    }

    final public function __destruct()
    {
        $this->close();
    }

    private function __clone()
    {
    }

    final public function __serialize(): array
    {
        throw new \LogicException('a PQC Agility handle cannot be serialized');
    }

    /** @return array<string, string> nothing sensitive in dumps */
    final public function __debugInfo(): array
    {
        return ['state' => $this->handle !== null ? 'open' : 'closed'];
    }

    final protected static function b64(#[\SensitiveParameter] string $bytes): string
    {
        return base64_encode($bytes);
    }

    final protected static function unb64(#[\SensitiveParameter] mixed $text): string
    {
        $bytes = is_string($text) ? base64_decode($text, true) : false;
        if ($bytes === false) {
            throw new PqcaException('internal', 'unexpected response');
        }
        return $bytes;
    }

    /** @param array<string, mixed> $value */
    /**
     * An operation name for an error message: echoed only when it looks like one (lowercase
     * letters and `_`, at most 40 characters), so a secret passed by mistake is never echoed.
     */
    private static function shown(string $name): string
    {
        return preg_match('/^[a-z_]{1,40}$/D', $name) === 1 ? $name : '(name not shown)';
    }

    private static function encode(#[\SensitiveParameter] array $value): string
    {
        try {
            return json_encode((object) $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (\JsonException) {
            // The original message and trace could carry the value. JSON has no NaN or infinity,
            // and its text must be UTF-8.
            throw new PqcaException('invalid_request', 'the request cannot be written as JSON: text that is not UTF-8, or a number that is NaN or infinite');
        }
    }

    private static function failure(int $code, \FFI\CData $error): PqcaException
    {
        $text = Library::take($error);
        $e = $text === null ? null : json_decode($text, true);
        if (!is_array($e)) {
            return new PqcaException('internal', "call failed with status {$code}");
        }
        return new PqcaException($e['reason'] ?? 'internal', $e['message'] ?? '', $e['correlation_id'] ?? null);
    }
}
