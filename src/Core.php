<?php

declare(strict_types=1);

namespace PqcAgility;

/**
 * The sans-I/O core: the same byte formats and rules as {@see Engine}, with keys supplied by the
 * application and no database, network, or file access.
 *
 * A key set is the resolved keys of one key version: `encryption` (`binding`, `status`, `cipher`,
 * and `mode` `symmetric` with `key_b64`, or `kem` with `algorithm`, `public_key_b64` and, to read,
 * `private_key_b64`), `authentication` (`binding`, `status`, `algorithm`, `secret_b64` and/or
 * `public_key_b64`), and optional `blind_index` keys.
 */
final class Core extends Handle
{
    protected const KIND = 'core';

    /**
     * Imports one key set; returns its identifier.
     *
     * @param array<string, mixed> $encryption
     * @param array<string, mixed> $authentication
     * @param list<array<string, mixed>> $blindIndex
     */
    public function importFieldKeys(
        #[\SensitiveParameter] array $encryption,
        #[\SensitiveParameter] array $authentication,
        #[\SensitiveParameter] array $blindIndex = [],
    ): string {
        $request = ['encryption' => $encryption, 'authentication' => $authentication];
        if ($blindIndex !== []) {
            $request['blind_index'] = $blindIndex;
        }
        return $this->call('import_field_keys', $request)['keys_id'];
    }

    /** Drops a key set (its material is wiped); returns whether it was held. */
    public function releaseKeys(string $keysId): bool
    {
        return (bool) $this->call('release_keys', ['keys_id' => $keysId])['released'];
    }

    /**
     * Encrypts and signs a field value; returns `binding`, `ciphertext_b64`, `signature_b64`,
     * `blind_index_b64`, and `row_version`.
     *
     * Example:
     *
     * ```php
     * $core = new Core(['config_version' => 1, 'profile' => 'development', 'io' => 'native']);
     * $b = ['org_id' => '0190f1a2-0000-7000-8000-00000000000a', 'key_label' => 'customer-pii', 'key_version' => 1];
     * $keys = $core->importFieldKeys(
     *     ['binding' => $b, 'status' => 'active', 'cipher' => 'AES-256-CTR', 'mode' => 'symmetric',
     *      'key_b64' => base64_encode(random_bytes(32))],
     *     ['binding' => $b, 'status' => 'active', 'algorithm' => 'HMAC-SHA512',
     *      'secret_b64' => base64_encode(random_bytes(64))],
     * );
     * $value = $core->protectField($keys, 'customers', 'email', ['c-1'], 'alice@example.com');
     * var_dump($core->openField($keys, 'customers', 'email', ['c-1'], $value)); // string(17) "alice@example.com"
     * try {
     *     $core->openField($keys, 'customers', 'email', ['c-2'], $value); // moved to another row
     * } catch (PqcaException $e) {
     *     var_dump($e->reason); // string(11) "mac_invalid"
     * }
     * ```
     *
     * Guide: https://pqcagility.dev/docs/guides/fields/
     *
     * @param list<string> $recordPk
     * @return array<string, mixed>
     */
    public function protectField(
        string $keysId,
        string $table,
        string $column,
        array $recordPk,
        #[\SensitiveParameter] string $plaintext,
        #[\SensitiveParameter] ?string $normalizedForIndex = null,
        ?int $rowVersion = null,
    ): array {
        return $this->call('protect_field', [
            'keys_id' => $keysId, 'table' => $table, 'column' => $column, 'record_pk' => array_values($recordPk),
            'row_version' => $rowVersion, 'plaintext_b64' => self::b64($plaintext),
            'normalized_for_index' => $normalizedForIndex,
        ]);
    }

    /**
     * Verifies, then decrypts a value of this record and column.
     *
     * @param list<string> $recordPk
     * @param array<string, mixed> $value
     */
    public function openField(
        string $keysId,
        string $table,
        string $column,
        array $recordPk,
        array $value,
        ?int $rowVersion = null,
    ): string {
        return self::unb64($this->call('open_field', [
            'keys_id' => $keysId, 'table' => $table, 'column' => $column, 'record_pk' => array_values($recordPk),
            'row_version' => $rowVersion, 'value' => $value,
        ])['plaintext_b64']);
    }

    /**
     * Blind indexes (raw bytes) of a normalized value, one per usable blind-index key.
     *
     * @return list<string>
     */
    public function blindIndexes(
        string $keysId,
        string $table,
        string $column,
        #[\SensitiveParameter] string $normalized,
    ): array {
        $r = $this->call('blind_indexes', [
            'keys_id' => $keysId, 'table' => $table, 'column' => $column, 'normalized' => $normalized,
        ]);
        return array_map(self::unb64(...), $r['blind_indexes_b64']);
    }

    /**
     * Encrypts and signs a log field.
     *
     * @return array<string, mixed>
     */
    public function protectLogField(
        string $keysId,
        string $logStream,
        string $fieldName,
        string $logEventId,
        #[\SensitiveParameter] string $plaintext,
    ): array {
        return $this->call('protect_log_field', [
            'keys_id' => $keysId, 'log_stream' => $logStream, 'field_name' => $fieldName,
            'log_event_id' => $logEventId, 'plaintext_b64' => self::b64($plaintext),
        ]);
    }

    /**
     * Verifies, then decrypts a log field.
     *
     * @param array<string, mixed> $value
     */
    public function openLogField(
        string $keysId,
        string $logStream,
        string $fieldName,
        string $logEventId,
        array $value,
    ): string {
        return self::unb64($this->call('open_log_field', [
            'keys_id' => $keysId, 'log_stream' => $logStream, 'field_name' => $fieldName,
            'log_event_id' => $logEventId, 'value' => $value,
        ])['plaintext_b64']);
    }

    // Files: constant memory; the application moves the bytes.

    /**
     * Seals the readable stream `$source` into `$target`; returns `file_id`, `binding`,
     * `file_signature_b64`, `chunk_count`, and `plaintext_length`.
     *
     * Example:
     *
     * ```php
     * $core = new Core(['config_version' => 1, 'profile' => 'development', 'io' => 'native']);
     * $b = ['org_id' => '0190f1a2-0000-7000-8000-00000000000a', 'key_label' => 'documents', 'key_version' => 1];
     * $keys = $core->importFieldKeys(
     *     ['binding' => $b, 'status' => 'active', 'cipher' => 'AES-256-CTR', 'mode' => 'symmetric',
     *      'key_b64' => base64_encode(random_bytes(32))],
     *     ['binding' => $b, 'status' => 'active', 'algorithm' => 'HMAC-SHA512',
     *      'secret_b64' => base64_encode(random_bytes(64))],
     * );
     * $document = random_bytes(3 * 4096 + 7);
     * $source = fopen('php://memory', 'w+b');
     * fwrite($source, $document);
     * rewind($source);
     * $sealed = fopen('php://memory', 'w+b');
     * $info = $core->sealFile($keys, '0190f1a2-0000-7000-8000-0000000000f1', $source, $sealed, 4096);
     * var_dump((int) $info['chunk_count']); // int(4)
     * $opened = fopen('php://memory', 'w+b');
     * $core->openFile($keys, $sealed, $opened);
     * var_dump(stream_get_contents($opened, -1, 0) === $document); // bool(true)
     * ```
     *
     * Guide: https://pqcagility.dev/docs/guides/files/
     *
     * @param resource $source
     * @param resource $target
     * @param int $chunkSize a multiple of 16, at most 8 MiB
     * @return array<string, mixed>
     */
    public function sealFile(string $keysId, string $fileId, $source, $target, int $chunkSize = 1048576): array
    {
        $start = $this->call('seal_file_start', [
            'keys_id' => $keysId, 'file_id' => $fileId, 'chunk_size' => $chunkSize,
        ]);
        $state = $start['file_state_id'];
        try {
            self::write($target, self::unb64($start['prefix_b64']));
            $chunk = self::read($source, $chunkSize);
            do {
                $next = strlen($chunk) === $chunkSize ? self::read($source, $chunkSize) : '';
                $final = $next === '';
                $r = $this->call('seal_file_chunk', [
                    'file_state_id' => $state, 'plaintext_b64' => self::b64($chunk), 'is_final' => $final,
                ]);
                self::write($target, self::unb64($r['ciphertext_b64']));
                $chunk = $next;
            } while (!$final);
            $r = $this->call('seal_file_finish', ['file_state_id' => $state]);
        } catch (\Throwable $e) {
            $this->call('file_close', ['file_state_id' => $state]);
            throw $e;
        }
        self::write($target, self::unb64($r['suffix_b64']));
        unset($r['suffix_b64']);
        return $r;
    }

    /**
     * Verifies and opens a sealed object from the seekable stream `$source` into `$target`;
     * returns the plaintext length. The file signature is verified before any decryption, and each
     * chunk is checked before its plaintext is written. If this throws, discard what was written.
     * With `$fileId` (the file_id stored with the object's reference), another file, even a valid
     * one under the same keys, fails with context_mismatch before anything is written.
     *
     * @param resource $source
     * @param resource $target
     */
    public function openFile(string $keysId, $source, $target, ?string $fileId = null): int
    {
        self::seek($source, 0, SEEK_END);
        $end = ftell($source);
        if ($end === false || $end < 16) {
            throw new PqcaException('invalid_request', 'the sealed object is too short');
        }
        self::seek($source, 0);
        $prefixLength = (int) $this->call('file_prefix_length', [
            'head_b64' => self::b64(self::readExactly($source, 8)),
        ])['length'];
        self::seek($source, $end - 8);
        $footerLength = (int) $this->call('file_footer_length', [
            'tail_b64' => self::b64(self::readExactly($source, 8)),
        ])['length'];
        if ($prefixLength + $footerLength + 8 > $end) {
            throw new PqcaException('invalid_request', 'the sealed object is truncated');
        }
        self::seek($source, 0);
        $prefix = self::readExactly($source, $prefixLength);
        self::seek($source, $end - 8 - $footerLength);
        $footer = self::readExactly($source, $footerLength);
        $request = ['keys_id' => $keysId, 'prefix_b64' => self::b64($prefix), 'footer_b64' => self::b64($footer)];
        if ($fileId !== null) {
            $request['file_id'] = $fileId;
        }
        $info = $this->call('open_file_start', $request);
        $state = $info['file_state_id'];
        try {
            for ($index = 0, $count = (int) $info['chunk_count']; $index < $count; $index++) {
                $at = $this->call('file_chunk_location', ['file_state_id' => $state, 'index' => $index]);
                self::seek($source, (int) $at['offset']);
                $r = $this->call('open_file_chunk', [
                    'file_state_id' => $state, 'index' => $index,
                    'ciphertext_b64' => self::b64(self::readExactly($source, (int) $at['length'])),
                ]);
                self::write($target, self::unb64($r['plaintext_b64']));
            }
        } finally {
            $this->call('file_close', ['file_state_id' => $state]);
        }
        return (int) $info['plaintext_length'];
    }

    // Mode C subject fields: the application unwraps the subject key, and only after
    // verifySubjectField() succeeds.

    /**
     * Encrypts with the subject key and signs with the purpose key version.
     *
     * @param list<string> $recordPk
     * @return array<string, mixed>
     */
    public function protectSubjectField(
        string $keysId,
        string $table,
        string $column,
        array $recordPk,
        string $dataSubjectId,
        string $subjectKeyId,
        #[\SensitiveParameter] string $subjectKey,
        #[\SensitiveParameter] string $plaintext,
        #[\SensitiveParameter] ?string $normalizedForIndex = null,
    ): array {
        return $this->call('protect_subject_field', [
            'keys_id' => $keysId, 'table' => $table, 'column' => $column, 'record_pk' => array_values($recordPk),
            'data_subject_id' => $dataSubjectId, 'subject_key_id' => $subjectKeyId,
            'subject_key_b64' => self::b64($subjectKey), 'plaintext_b64' => self::b64($plaintext),
            'normalized_for_index' => $normalizedForIndex,
        ]);
    }

    /**
     * Verifies a Mode C value; returns a single-use identifier for {@see decryptSubjectField()}.
     *
     * @param list<string> $recordPk
     * @param array<string, mixed> $value
     */
    public function verifySubjectField(
        string $keysId,
        string $table,
        string $column,
        array $recordPk,
        string $dataSubjectId,
        string $subjectKeyId,
        array $value,
    ): string {
        return $this->call('verify_subject_field', [
            'keys_id' => $keysId, 'table' => $table, 'column' => $column, 'record_pk' => array_values($recordPk),
            'data_subject_id' => $dataSubjectId, 'subject_key_id' => $subjectKeyId, 'value' => $value,
        ])['verified_id'];
    }

    /** Decrypts a verified Mode C value with the (now unwrapped) subject key. */
    public function decryptSubjectField(string $verifiedId, #[\SensitiveParameter] string $subjectKey): string
    {
        return self::unb64($this->call('decrypt_subject_field', [
            'verified_id' => $verifiedId, 'subject_key_b64' => self::b64($subjectKey),
        ])['plaintext_b64']);
    }

    // Wire envelopes.

    /**
     * Imports the signer key (authentication shape) and the recipient key (encryption shape).
     *
     * @param array<string, mixed> $signer
     * @param array<string, mixed> $recipient
     */
    public function importWireKeys(
        #[\SensitiveParameter] array $signer,
        #[\SensitiveParameter] array $recipient,
    ): string {
        return $this->call('import_wire_keys', ['signer' => $signer, 'recipient' => $recipient])['keys_id'];
    }

    /**
     * Checks an envelope's form; returns its header, naming the keys to resolve.
     *
     * @return array<string, mixed>
     */
    public function parseWire(string $envelope): array
    {
        return $this->call('parse_wire', ['envelope' => $envelope])['header'];
    }

    /**
     * Seals a payload; returns the envelope JSON text.
     *
     * @param array<string, mixed> $header
     */
    public function sealWire(string $keysId, array $header, #[\SensitiveParameter] string $payload): string
    {
        return $this->call('seal_wire', [
            'keys_id' => $keysId, 'header' => $header, 'payload_b64' => self::b64($payload),
        ])['envelope'];
    }

    /**
     * Opens an envelope. Record `message_id` or `sequence` in the replay store only after this
     * returns.
     *
     * @return array<string, mixed>
     */
    public function openWire(
        string $keysId,
        string $envelope,
        string $receiverOrgId,
        string $channel,
        int $nowEpochMs,
        int $windowMs,
        bool $messageIdSeen = false,
        ?int $lastSequence = null,
        ?string $endpoint = null,
    ): array {
        $r = $this->call('open_wire', [
            'keys_id' => $keysId, 'envelope' => $envelope, 'receiver_org_id' => $receiverOrgId,
            'channel' => $channel, 'now_epoch_ms' => (string) $nowEpochMs, 'window_ms' => (string) $windowMs,
            'message_id_seen' => $messageIdSeen,
            'last_sequence' => $lastSequence === null ? null : (string) $lastSequence,
            'endpoint' => $endpoint,
        ]);
        $r['payload'] = self::unb64($r['payload_b64']);
        unset($r['payload_b64']);
        return $r;
    }

    // Provider form: single primitives, keys in their stored formats.

    /**
     * A new key: its secret, and its public key (null for symmetric algorithms).
     *
     * @return array{secret: string, public: ?string}
     */
    public function generateKey(string $algorithm): array
    {
        $r = $this->call('generate_key', ['algorithm' => $algorithm]);
        return [
            'secret' => self::unb64($r['secret_b64']),
            'public' => isset($r['public_key_b64']) ? self::unb64($r['public_key_b64']) : null,
        ];
    }

    /**
     * @return array{ciphertext: string, shared_secret: string}
     *
     * Example:
     *
     * ```php
     * $core = new Core(['config_version' => 1, 'profile' => 'development', 'io' => 'native']);
     * $receiver = $core->generateKey('ML-KEM-768');
     * $sent = $core->kemEncapsulate('ML-KEM-768', $receiver['public']);
     * $received = $core->kemDecapsulate('ML-KEM-768', $receiver['secret'], $sent['ciphertext']);
     * var_dump($received === $sent['shared_secret']); // bool(true)
     * ```
     *
     * Guide: https://pqcagility.dev/docs/guides/core/
     */
    public function kemEncapsulate(string $algorithm, string $publicKey): array
    {
        $r = $this->call('kem_encapsulate', ['algorithm' => $algorithm, 'public_key_b64' => self::b64($publicKey)]);
        return [
            'ciphertext' => self::unb64($r['ciphertext_b64']),
            'shared_secret' => self::unb64($r['shared_secret_b64']),
        ];
    }

    /** The shared secret. */
    public function kemDecapsulate(
        string $algorithm,
        #[\SensitiveParameter] string $privateKey,
        string $ciphertext,
    ): string {
        return self::unb64($this->call('kem_decapsulate', [
            'algorithm' => $algorithm, 'private_key_b64' => self::b64($privateKey),
            'ciphertext_b64' => self::b64($ciphertext),
        ])['shared_secret_b64']);
    }

    /**
     * A signature (ML-DSA, SLH-DSA, or an RFC 10073 composite).
     *
     * Example:
     *
     * ```php
     * $core = new Core(['config_version' => 1, 'profile' => 'development', 'io' => 'native']);
     * $key = $core->generateKey('ML-DSA-65');
     * $message = 'Pay 10.00 EUR to account 12345';
     * $signature = $core->sign('ML-DSA-65', $key['secret'], $message);
     * var_dump($core->verify('ML-DSA-65', $key['public'], $message, $signature)); // bool(true)
     * var_dump($core->verify('ML-DSA-65', $key['public'], 'Pay 99.00 EUR to account 12345', $signature)); // bool(false)
     * ```
     *
     * Guide: https://pqcagility.dev/docs/guides/core/
     */
    public function sign(
        string $algorithm,
        #[\SensitiveParameter] string $privateKey,
        #[\SensitiveParameter] string $message,
        string $context = '',
    ): string {
        return self::unb64($this->call('sign', [
            'algorithm' => $algorithm, 'private_key_b64' => self::b64($privateKey),
            'message_b64' => self::b64($message), 'context_b64' => self::b64($context),
        ])['signature_b64']);
    }

    /** Whether the signature is valid. */
    public function verify(
        string $algorithm,
        string $publicKey,
        #[\SensitiveParameter] string $message,
        string $signature,
        string $context = '',
    ): bool {
        return $this->call('verify', [
            'algorithm' => $algorithm, 'public_key_b64' => self::b64($publicKey),
            'message_b64' => self::b64($message), 'signature_b64' => self::b64($signature),
            'context_b64' => self::b64($context),
        ])['valid'] === true;
    }

    /** A MAC tag (HMAC-SHA256/384/512, KMAC256). */
    public function mac(string $algorithm, #[\SensitiveParameter] string $key, #[\SensitiveParameter] string $data): string
    {
        return self::unb64($this->call('mac', [
            'algorithm' => $algorithm, 'key_b64' => self::b64($key), 'data_b64' => self::b64($data),
        ])['tag_b64']);
    }

    /** A SHA-2 digest. */
    public function digest(string $algorithm, #[\SensitiveParameter] string $data): string
    {
        return self::unb64($this->call('digest', [
            'algorithm' => $algorithm, 'data_b64' => self::b64($data),
        ])['digest_b64']);
    }

    /** Random bytes from the core's first provider. */
    public function randomBytes(int $length): string
    {
        return self::unb64($this->call('random_bytes', ['length' => $length])['bytes_b64']);
    }

    /**
     * Up to `$length` bytes, fewer only at the end of the stream.
     *
     * @param resource $stream
     */
    private static function read($stream, int $length): string
    {
        $bytes = '';
        while (($left = $length - strlen($bytes)) > 0 && !feof($stream)) {
            $part = fread($stream, $left);
            if ($part === false) {
                throw new PqcaException('io_error', 'the source stream cannot be read');
            }
            $bytes .= $part;
        }
        return $bytes;
    }

    /** @param resource $stream */
    private static function readExactly($stream, int $length): string
    {
        $bytes = self::read($stream, $length);
        if (strlen($bytes) !== $length) {
            throw new PqcaException('invalid_request', 'the sealed object is truncated');
        }
        return $bytes;
    }

    /** @param resource $stream */
    private static function write($stream, #[\SensitiveParameter] string $bytes): void
    {
        for ($done = 0, $length = strlen($bytes); $done < $length; $done += $n) {
            $n = fwrite($stream, $done === 0 ? $bytes : substr($bytes, $done));
            if ($n === false || $n === 0) {
                throw new PqcaException('io_error', 'the target stream cannot be written');
            }
        }
    }

    /** @param resource $stream */
    private static function seek($stream, int $offset, int $whence = SEEK_SET): void
    {
        if (fseek($stream, $offset, $whence) !== 0) {
            throw new PqcaException('io_error', 'the source stream is not seekable');
        }
    }
}
