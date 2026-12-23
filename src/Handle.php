<?php

declare(strict_types=1);

namespace PqcAgility;

/**
 * An open handle of the library. Create it in the request (or worker) that uses it: a handle must
 * not cross `fork()`, and cannot be cloned or serialized. It closes when it goes out of scope.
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

    private ?\FFI\CData $handle;
    private readonly int $pid;

    /**
     * @param array<string, mixed> $config a deployment configuration
     *                                     (spec: interfaces/schemas/deployment-config-v1.schema.json)
     */
    final public function __construct(array $config)
    {
        $ffi = static::library();
        $out = $ffi->new('pqca_' . static::KIND . ' *');
        $error = $ffi->new('char *');
        $code = $ffi->{'pqca_' . static::KIND . '_open'}(
            self::encode($config),
            \FFI::addr($out),
            \FFI::addr($error),
        );
        if ($code !== Library::OK) {
            throw self::failure($code, $error);
        }
        $this->handle = $out;
        $this->pid = (int) getmypid();
    }

    /**
     * Runs a named operation; returns the response.
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    final public function call(string $operation, #[\SensitiveParameter] array $request = []): array
    {
        if (!isset($this->handle)) {
            throw new PqcaException('closed', 'the handle is closed');
        }
        if ($this->pid !== getmypid()) {
            throw new PqcaException('forked', 'open the handle in the process that uses it');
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
                    . " operation {$operation}",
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
        $ffi = static::library();
        $response = $ffi->new('char *');
        $error = $ffi->new('char *');
        $code = $ffi->{'pqca_' . static::KIND . '_call'}(
            $this->handle,
            $operation,
            self::encode($request),
            \FFI::addr($response),
            \FFI::addr($error),
        );
        $text = Library::take($response, static::library());
        if ($code !== Library::OK) {
            throw self::failure($code, $error);
        }
        return $text === null ? [] : json_decode($text, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    }

    /** Releases the handle; later calls fail with reason `closed`. */
    final public function close(): void
    {
        $handle = $this->handle ?? null;
        $this->handle = null;
        // A forked child shares the parent's connections: only the opening process closes them.
        if ($handle !== null && $this->pid === getmypid()) {
            static::library()->{'pqca_' . static::KIND . '_close'}($handle);
        }
    }

    /** The declarations this handle's functions are in. */
    protected static function library(): \FFI
    {
        return Library::ffi();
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
        return ['state' => isset($this->handle) ? 'open' : 'closed'];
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
    private static function encode(#[\SensitiveParameter] array $value): string
    {
        try {
            return json_encode((object) $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (\JsonException) {
            // The original message and trace could carry the value.
            throw new PqcaException('invalid_request', 'the request is not valid UTF-8 JSON');
        }
    }

    private static function failure(int $code, \FFI\CData $error): PqcaException
    {
        $text = Library::take($error, static::library());
        $e = $text === null ? null : json_decode($text, true);
        if (!is_array($e)) {
            return new PqcaException('internal', "call failed with status {$code}");
        }
        return new PqcaException($e['reason'] ?? 'internal', $e['message'] ?? '', $e['correlation_id'] ?? null);
    }
}
