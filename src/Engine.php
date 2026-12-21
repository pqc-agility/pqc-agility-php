<?php

declare(strict_types=1);

namespace PqcAgility;

/** The runtime engine of one service: the library's adapters read keys and policies. */
final class Engine extends Handle
{
    protected const KIND = 'engine';

    /**
     * Encrypts and signs a field value; returns the stored form (ciphertext, signature, blind
     * index, key binding) for the application to write.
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
     * Mode C: verifies, then decrypts. Fails with `subject_erased` once the data subject is erased.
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

    /** Seals an outbound message under the channel policy; returns the envelope JSON text. */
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
    public function clearWireCache(): void
    {
        $this->call('clear_wire_cache');
    }
}
