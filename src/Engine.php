<?php

declare(strict_types=1);

namespace PqcAgility;

/** The runtime engine of one service: the library's adapters read keys and policies. */
final class Engine extends Handle
{
    use Backends;
    use FileSteps;

    protected const KIND = 'engine';

    /**
     * Encrypts and signs a field value; returns the stored form (ciphertext, signature, blind
     * index, key binding) for the application to write.
     *
     * Example:
     *
     * ```php
     * $engine = new Engine(json_decode(file_get_contents('pqc-agility.json'), true));
     * $stored = $engine->protectField('customers', 'email', [$customerId], 'alice@example.com', orgId: $orgId);
     * // Write $stored['ciphertext'], $stored['signature'], $stored['blind_index'], and the key
     * // binding to the row's columns.
     * ```
     *
     * Guide: https://pqcagility.dev/docs/guides/fields/
     *
     * @param list<string> $recordPk
     * @return array<string, mixed>
     */
    public function protectField(
        string $table,
        string $column,
        array $recordPk,
        #[\SensitiveParameter] string $plaintext,
        ?string $orgId = null,
        ?int $rowVersion = null,
    ): array {
        return $this->call('protect_field', [
            'table' => $table, 'column' => $column, 'record_pk' => array_values($recordPk),
            'row_version' => $rowVersion, 'org_id' => $orgId, 'plaintext_b64' => self::b64($plaintext),
        ]);
    }

    /**
     * Verifies, then decrypts a stored value of this record and column.
     *
     * Example:
     *
     * ```php
     * // $value is the stored form read back from the row (as protectField returned it).
     * $plaintext = $engine->openField('customers', 'email', [$customerId], $value);
     * ```
     *
     * Guide: https://pqcagility.dev/docs/guides/fields/
     *
     * @param list<string> $recordPk
     * @param array<string, mixed> $value
     */
    public function openField(
        string $table,
        string $column,
        array $recordPk,
        array $value,
        ?int $rowVersion = null,
    ): string {
        return self::unb64($this->call('open_field', [
            'table' => $table, 'column' => $column, 'record_pk' => array_values($recordPk),
            'row_version' => $rowVersion, 'value' => $value,
        ])['plaintext_b64']);
    }

    /**
     * Blind indexes to search a column for `$value`, one per usable key version.
     *
     * Example:
     *
     * ```php
     * // One value per usable key version; ' Alice@Example.com' finds 'alice@example.com'
     * // when the field policy normalizes with nfc_trim_lower.
     * $search = $engine->blindIndexQuery('customers', 'email', ' Alice@Example.com', orgId: $orgId);
     * ```
     *
     * Guide: https://pqcagility.dev/docs/guides/fields/
     *
     * @return list<string>
     */
    public function blindIndexQuery(
        string $table,
        string $column,
        #[\SensitiveParameter] string $value,
        ?string $orgId = null,
    ): array {
        return $this->call('blind_index_query', [
            'table' => $table, 'column' => $column, 'value' => $value, 'org_id' => $orgId,
        ])['blind_indexes'];
    }

    /**
     * Mode C: encrypts with the data subject's key (created on first use) and signs.
     *
     * Example:
     *
     * ```php
     * $stored = $engine->protectSubjectField('customers', 'tax_id', [$customerId], 'ABCDE1234F',
     *     dataSubjectId: $customerId, orgId: $orgId);
     * $plaintext = $engine->openSubjectField('customers', 'tax_id', [$customerId], $stored,
     *     dataSubjectId: $customerId);
     * ```
     *
     * Guide: https://pqcagility.dev/docs/guides/erasure/
     *
     * @param list<string> $recordPk
     * @return array<string, mixed>
     */
    public function protectSubjectField(
        string $table,
        string $column,
        array $recordPk,
        #[\SensitiveParameter] string $plaintext,
        string $dataSubjectId,
        ?string $orgId = null,
        ?int $rowVersion = null,
    ): array {
        return $this->call('protect_subject_field', [
            'table' => $table, 'column' => $column, 'record_pk' => array_values($recordPk),
            'row_version' => $rowVersion, 'org_id' => $orgId, 'data_subject_id' => $dataSubjectId,
            'plaintext_b64' => self::b64($plaintext),
        ]);
    }

    /**
     * Mode C: verifies, then decrypts. Fails with `key_not_found` once the data subject's key for the
     * label is erased.
     *
     * @param list<string> $recordPk
     * @param array<string, mixed> $value
     */
    public function openSubjectField(
        string $table,
        string $column,
        array $recordPk,
        array $value,
        string $dataSubjectId,
        ?int $rowVersion = null,
    ): string {
        return self::unb64($this->call('open_subject_field', [
            'table' => $table, 'column' => $column, 'record_pk' => array_values($recordPk),
            'row_version' => $rowVersion, 'value' => $value, 'data_subject_id' => $dataSubjectId,
        ])['plaintext_b64']);
    }

    /**
     * Seals an outbound message under the channel policy; returns the envelope JSON text.
     *
     * Example:
     *
     * ```php
     * $envelope = $engine->sealWire('b2b', $senderOrgId, '{"amount":"10.00","currency":"EUR"}',
     *     counterpartyId: $receiverId, endpoint: 'POST /v1/payments');
     * // Send $envelope (JSON text) as the request body.
     * ```
     *
     * Guide: https://pqcagility.dev/docs/guides/messages/
     */
    public function sealWire(
        string $channel,
        string $orgId,
        #[\SensitiveParameter] string $payload,
        ?string $counterpartyId = null,
        ?string $messageId = null,
        ?string $endpoint = null,
        ?string $sessionId = null,
        ?int $streamId = null,
        ?int $sequence = null,
        ?string $internalReceiverOrgId = null,
    ): string {
        return $this->call('seal_wire', [
            'channel' => $channel, 'org_id' => $orgId, 'counterparty_id' => $counterpartyId,
            'internal_receiver_org_id' => $internalReceiverOrgId, 'message_id' => $messageId,
            'endpoint' => $endpoint, 'session_id' => $sessionId,
            'stream_id' => $streamId === null ? null : (string) $streamId,
            'sequence' => $sequence === null ? null : (string) $sequence,
            'payload_b64' => self::b64($payload),
        ])['envelope'];
    }

    /**
     * Opens an inbound envelope; replay state is recorded only on success. Returns
     * `sender_org_id`, `message_id`, `sequence`, and `payload`.
     *
     * Example:
     *
     * ```php
     * $opened = $engine->openWire($requestBody, 'b2b', $receiverOrgId, endpoint: 'POST /v1/payments');
     * echo $opened['sender_org_id'], ': ', $opened['payload'], "\n";
     * ```
     *
     * Guide: https://pqcagility.dev/docs/guides/messages/
     *
     * @return array<string, mixed>
     */
    public function openWire(string $envelope, string $channel, string $orgId, ?string $endpoint = null): array
    {
        $r = $this->call('open_wire', [
            'envelope' => $envelope, 'channel' => $channel, 'org_id' => $orgId, 'endpoint' => $endpoint,
        ]);
        $r['payload'] = self::unb64($r['payload_b64']);
        unset($r['payload_b64']);
        return $r;
    }

    /**
     * This organization's public keys of a key version, to give to partners.
     *
     * Example:
     *
     * ```php
     * // Read from the key metadata only: no private key is loaded.
     * $keys = $engine->publicKeys('payments-in', 1, orgId: $orgId);
     * // Give $keys to the partner, who registers them with Provisioning::importCounterpartyKeys().
     * // Each key carries its 'fingerprint' (SHA-256, 64 lowercase hex characters): read it
     * // to the partner over a second channel, such as a call, so they can check the key.
     * ```
     *
     * Guide: https://pqcagility.dev/docs/guides/messages/
     *
     * @return array<string, mixed>
     */
    public function publicKeys(string $keyLabel, int $keyVersion, ?string $orgId = null): array
    {
        return $this->call('public_keys', [
            'org_id' => $orgId, 'key_label' => $keyLabel, 'key_version' => $keyVersion,
        ]);
    }

    /** Drops cached records and keys of a counterparty. */
    public function invalidateCounterparty(string $counterpartyId): void
    {
        $this->call('invalidate_counterparty', ['counterparty_id' => $counterpartyId]);
    }

    /** Drops every cached wire record and key. */
    /**
     * One batch of a rotation job: re-protects values under `$targetVersion` and writes them back
     * (in place), or to the same layout in the database named by `$targetEnvPrefix`. Returns
     * `rotated`, `failed` (record keys and reasons), `next_after`, and `done`.
     *
     * `$layout` says where the values live: `['kind' => 'inline', 'table' => ..., 'pk_columns' => [...],
     * 'fields' => [['column' => ..., 'searchable' => true]]]` (columns of the business table; optional
     * `org_column` (null for single-tenant tables), `subject_column`, `row_version_column`, and per
     * field `ds_column`, `bi_column`, `label_column` with `version_column`), or
     * `['kind' => 'sidecar', 'table' => 'crypto_envelopes']`. It is checked against the database once
     * and kept by the engine.
     *
     * Example:
     *
     * ```php
     * $layout = ['kind' => 'inline', 'table' => 'customers', 'pk_columns' => ['customer_id'],
     *     'fields' => [['column' => 'email', 'searchable' => true]]];
     * $after = null;
     * do {
     *     $progress = $engine->rotateBatch($layout, 'customers', 'email', 2, orgId: $orgId, after: $after);
     *     $after = $progress['next_after'];
     * } while (!$progress['done']);
     * ```
     *
     * Guide: https://pqcagility.dev/docs/guides/rotation/
     *
     * @param array<string, mixed> $layout
     * @param list<string>|null $after
     * @return array<string, mixed>
     */
    // Files (Blueprint Section 9.4): constant memory; the application's streams carry the bytes,
    // and the engine resolves the keys by key label.

    /**
     * Seals the readable stream `$source` into `$target` under the current version of
     * `$keyLabel`; returns `file_id` (a new UUIDv7: keep it with the object's reference),
     * `binding`, `file_signature_b64`, `chunk_count`, `plaintext_length`, and `object_length`.
     *
     * Example:
     *
     * ```php
     * $info = $engine->protectFile($source, $target, 'documents', orgId: $orgId);
     * // Store $info['file_id'] with the object's reference.
     * ```
     *
     * Guide: https://pqcagility.dev/docs/guides/files/
     *
     * @param resource $source
     * @param resource $target
     * @param int $chunkSize a multiple of 16, at most 8 MiB
     * @return array<string, mixed>
     */
    public function protectFile($source, $target, string $keyLabel, ?string $orgId = null, int $chunkSize = 1048576): array
    {
        $start = ['key_label' => $keyLabel];
        if ($orgId !== null) {
            $start['org_id'] = $orgId;
        }
        return $this->sealStream($start, $source, $target, $chunkSize);
    }

    /**
     * Verifies and opens the sealed object in the seekable stream `$source` into `$target`;
     * returns the plaintext length. The object's key label must be `$keyLabel`
     * (binding_mismatch otherwise); with `$fileId`, another file fails with context_mismatch
     * before anything is written. `$mode`: "whole_file" (the default) checks every chunk before
     * writing any plaintext (two passes over `$source`); "progressive" writes each chunk once it is
     * checked, so if this throws, discard what was written.
     *
     * @param resource $source
     * @param resource $target
     */
    public function openFile($source, $target, string $keyLabel, string $mode = 'whole_file', ?string $fileId = null): int
    {
        return $this->openStream(['key_label' => $keyLabel], $source, $target, $mode, $fileId);
    }

    /**
     * Writes `$length` plaintext bytes from `$offset` of the sealed object in the seekable stream
     * `$source` to `$target`, reading only the chunks that hold them (the file signature first,
     * then each chunk checked); returns the number of bytes written.
     *
     * @param resource $source
     * @param resource $target
     */
    public function openFileRange($source, int $offset, int $length, $target, string $keyLabel, ?string $fileId = null): int
    {
        return $this->openRange(['key_label' => $keyLabel], $source, $offset, $length, $target, $fileId);
    }

    public function rotateBatch(
        array $layout,
        string $table,
        string $column,
        int $targetVersion,
        ?string $orgId = null,
        ?array $after = null,
        int $limit = 500,
        ?string $targetEnvPrefix = null,
    ): array {
        return $this->call('rotate_batch', [
            'layout' => $layout, 'target_env_prefix' => $targetEnvPrefix, 'table' => $table,
            'column' => $column, 'org_id' => $orgId, 'target_version' => $targetVersion,
            'after' => $after === null ? null : array_values($after), 'limit' => $limit,
        ]);
    }

    /**
     * One batch of the validation before cutover: compares the target with the source (signatures,
     * plaintext digests, blind indexes; never plaintext). Pass back the `report` returned by the
     * previous batch; the result is `['report' => ..., 'checks' => ...]`, where `checks` is set on the
     * last batch (`report['done']`) for `Provisioning::recordChecks`.
     *
     * Example:
     *
     * ```php
     * $report = null;
     * $after = null;
     * do {
     *     $result = $engine->validateBatch($layout, 'customers', 'email', 2, report: $report,
     *         orgId: $orgId, after: $after);
     *     $report = $result['report'];
     *     $after = $report['next_after'];
     * } while (!$report['done']);
     * $provisioning->recordChecks($jobId, 'customers', $result['checks'], $actor);
     * ```
     *
     * Guide: https://pqcagility.dev/docs/guides/rotation/
     *
     * @param array<string, mixed> $layout
     * @param array<string, mixed>|null $report
     * @param list<string>|null $after
     * @return array<string, mixed>
     */
    public function validateBatch(
        array $layout,
        string $table,
        string $column,
        int $targetVersion,
        ?array $report = null,
        ?string $orgId = null,
        ?array $after = null,
        int $limit = 500,
        ?string $targetEnvPrefix = null,
    ): array {
        return $this->call('validate_batch', [
            'layout' => $layout, 'target_env_prefix' => $targetEnvPrefix, 'table' => $table,
            'column' => $column, 'org_id' => $orgId, 'target_version' => $targetVersion,
            'after' => $after === null ? null : array_values($after), 'limit' => $limit,
            'report' => $report,
        ]);
    }

    /**
     * Counts a per-person (Mode C) column's values by stored format, `$limit` rows per call:
     * `committed` (tied to their data subject's key), `uncommitted` (written by `0.1.0-beta.4` and
     * earlier; they open only while `subject_values.accept_v1` is true), and `unverifiable` (record
     * keys and reasons, for example an altered value or an erased data subject). Only signatures are
     * checked: no subject key is unwrapped and nothing is decrypted. `$layout` is as for
     * `rotateBatch`.
     *
     * Before setting `accept_v1` to false, count each Mode C column, run a rotation job where
     * `uncommitted` is not 0, and count again. Needs a native library released after
     * `0.1.0-beta.5`; with an older one it fails with reason `unsupported`.
     *
     * ```php
     * $sidecar = ['kind' => 'sidecar', 'table' => 'crypto_envelopes'];
     * $count = $engine->countSubjectValues($sidecar, 'patients', 'date_of_birth', orgId: $orgId);
     * if ($count['uncommitted'] > 0) {
     *     echo $count['uncommitted'], " values in the old format: run a rotation job first\n";
     * }
     * ```
     *
     * Guide: https://pqcagility.dev/docs/guides/erasure/
     *
     * @param array<string, mixed> $layout
     * @return array{committed: int, uncommitted: int, unverifiable: list<array<string, mixed>>}
     */
    public function countSubjectValues(
        array $layout,
        string $table,
        string $column,
        ?string $orgId = null,
        int $limit = 1000,
    ): array {
        $total = ['committed' => 0, 'uncommitted' => 0, 'unverifiable' => []];
        $after = null;
        do {
            $page = $this->call('count_subject_values', [
                'layout' => $layout, 'table' => $table, 'column' => $column, 'org_id' => $orgId,
                'after' => $after, 'limit' => $limit,
            ]);
            $total['committed'] += (int) $page['committed'];
            $total['uncommitted'] += (int) $page['uncommitted'];
            array_push($total['unverifiable'], ...$page['unverifiable']);
            $after = $page['next_after'];
        } while (!$page['done']);
        return $total;
    }

    public function clearWireCache(): void
    {
        $this->call('clear_wire_cache');
    }

    /**
     * Drops cached keys at once: every key, or every version of $keyLabel (of one organization
     * when $orgId is given). Call it when your queue or notification says a key was revoked,
     * disabled or destroyed; the next use reloads the key and checks its status.
     */
    public function invalidateKeys(?string $keyLabel = null, ?string $orgId = null): void
    {
        $this->call('invalidate_keys', ['key_label' => $keyLabel, 'org_id' => $orgId]);
    }

    /**
     * Failures since the engine opened: since_datetime_epoch (microseconds), failures, by_reason and by_operation. Read
     * them on your own schedule and export them to your monitoring.
     *
     * @return array{since_datetime_epoch: int, failures: int, by_reason: array<string, int>, by_operation: array<string, int>}
     */
    public function securityCounts(): array
    {
        return $this->call('security_counts');
    }
}
