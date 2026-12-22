<?php

declare(strict_types=1);

namespace PqcAgility;

/** The provisioning service (provisioning or policy administration credential). */
final class Provisioning extends Handle
{
    protected const KIND = 'provisioning';

    /**
     * Adds the next key version of a label; returns its binding.
     *
     * Example:
     *
     * ```php
     * $provisioning = new Provisioning($config); // connects as the provisioning database user
     * $actor = new Actor(actorId: $adminId, correlationId: $requestId, requestRef: 'CHG-1001');
     * $binding = $provisioning->addKeyVersion('customer-pii', $actor, orgId: $orgId,
     *     dsAlgorithm: 'HMAC-SHA512', blindIndexAlgorithm: 'HMAC-SHA512');
     * echo $binding['key_version'], "\n";
     * ```
     *
     * Guide: https://pqcagility.dev/docs/guides/fields/
     *
     * @return array<string, mixed>
     */
    public function addKeyVersion(
        string $keyLabel,
        Actor $actor,
        ?string $orgId = null,
        string $encryptionAlgorithm = 'AES-256-CTR',
        string $dsAlgorithm = 'ML-DSA-65',
        ?string $kemAlgorithm = null,
        ?string $blindIndexAlgorithm = null,
        bool $subjectKek = false,
    ): array {
        return $this->call('add_key_version', [
            'org_id' => $orgId, 'key_label' => $keyLabel, 'encryption_algorithm' => $encryptionAlgorithm,
            'kem_algorithm' => $kemAlgorithm, 'ds_algorithm' => $dsAlgorithm,
            'blind_index_algorithm' => $blindIndexAlgorithm, 'subject_kek' => $subjectKek, 'actor' => $actor,
        ]);
    }

    /** Changes a key version's lifecycle status. */
    public function changeKeyStatus(
        string $keyLabel,
        int $keyVersion,
        string $status,
        string $reason,
        Actor $actor,
        ?string $orgId = null,
    ): void {
        $this->call('change_key_status', [
            'org_id' => $orgId, 'key_label' => $keyLabel, 'key_version' => $keyVersion,
            'status' => $status, 'reason' => $reason, 'actor' => $actor,
        ]);
    }

    /** Registers a partner organization; returns its counterparty identifier. */
    public function registerCounterparty(
        string $partnerOrgId,
        string $displayName,
        Actor $actor,
        ?string $orgId = null,
    ): string {
        return $this->call('register_counterparty', [
            'org_id' => $orgId, 'partner_org_id' => $partnerOrgId, 'display_name' => $displayName, 'actor' => $actor,
        ])['counterparty_id'];
    }

    /** Suspends, reactivates, or offboards a counterparty. */
    public function setCounterpartyStatus(string $counterpartyId, string $status, string $reason, Actor $actor): void
    {
        $this->call('set_counterparty_status', [
            'counterparty_id' => $counterpartyId, 'status' => $status, 'reason' => $reason, 'actor' => $actor,
        ]);
    }

    /**
     * Registers a partner's public keys, as {@see Engine::publicKeys()} returns them.
     *
     * Example:
     *
     * ```php
     * $partner = $provisioning->registerCounterparty($partnerOrgId, 'Partner Bank', $actor, orgId: $orgId);
     * $keys = $partnerEngine->publicKeys('payments-in', 1, orgId: $partnerOrgId); // received from the partner
     * $provisioning->importCounterpartyKeys($partner, 'payments-in', 1, $actor,
     *     encryption: $keys['encryption'], signature: $keys['signature']);
     * ```
     *
     * Guide: https://pqcagility.dev/docs/guides/messages/
     *
     * @param array<string, string>|null $encryption `cipher`, `kem_algorithm`, `public_key_b64`
     * @param array<string, string>|null $signature `algorithm`, `public_key_b64`
     */
    public function importCounterpartyKeys(
        string $counterpartyId,
        string $keyLabel,
        int $keyVersion,
        Actor $actor,
        ?array $encryption = null,
        ?array $signature = null,
    ): void {
        $this->call('import_counterparty_keys', [
            'counterparty_id' => $counterpartyId, 'key_label' => $keyLabel, 'key_version' => $keyVersion,
            'encryption' => $encryption, 'signature' => $signature, 'actor' => $actor,
        ]);
    }

    /**
     * Inserts or updates a wire channel policy.
     *
     * @param array<string, mixed> $policy `org_id`, `counterparty_id`, `channel`, `direction`,
     *                                     `signer_key_label`, `recipient_key_label`, `replay_window_seconds`
     */
    public function upsertWireChannelPolicy(Actor $actor, array $policy): void
    {
        $this->call('upsert_wire_channel_policy', ['actor' => $actor] + $policy);
    }

    /**
     * Inserts or updates a field policy.
     *
     * Example:
     *
     * ```php
     * $provisioning->upsertFieldPolicy($actor, [
     *     'service_name' => 'customer-service', 'table_name' => 'customers', 'column_name' => 'email',
     *     'classification' => 'sensitive_searchable', 'key_label' => 'customer-pii',
     *     'blind_index_mode' => 'standalone', 'normalization_rule' => 'nfc_trim_lower',
     * ]);
     * ```
     *
     * Guide: https://pqcagility.dev/docs/guides/fields/
     *
     * @param array<string, mixed> $policy `service_name`, `table_name`, `column_name`, `classification`,
     *                                     `key_label`, and optional settings
     */
    public function upsertFieldPolicy(Actor $actor, array $policy): void
    {
        $this->call('upsert_field_policy', ['actor' => $actor] + $policy);
    }

    /**
     * Assigns a policy profile to a tenant, or as the default when `$orgId` is null.
     *
     * Example:
     *
     * ```php
     * $provisioning->assignProfile('NIST_FIPS', '2026-01-01', $actor, orgId: $orgId);
     * ```
     *
     * Guide: https://pqcagility.dev/docs/guides/fields/
     */
    public function assignProfile(string $profileName, string $effectiveFrom, Actor $actor, ?string $orgId = null): string
    {
        return $this->call('assign_profile', [
            'profile_name' => $profileName, 'effective_from' => $effectiveFrom, 'org_id' => $orgId, 'actor' => $actor,
        ])['assignment_id'];
    }

    /**
     * Evaluates active key versions against their profiles; records transition actions.
     *
     * @return array<string, int>
     */
    public function evaluatePolicy(string $asOf, Actor $actor): array
    {
        return $this->call('evaluate_policy', ['as_of' => $asOf, 'actor' => $actor]);
    }

    /**
     * The live CBOM (CycloneDX 1.6) of the current keys, algorithms, and crypto modules. Never
     * contains key material or secret-store references; tenant identifiers and node names are left
     * out unless asked for.
     *
     * Example:
     *
     * ```php
     * $cbom = $provisioning->exportCbom();
     * file_put_contents('live-cbom.json', json_encode($cbom, JSON_PRETTY_PRINT));
     * ```
     *
     * Guide: https://pqcagility.dev/docs/guides/cbom/
     *
     * @return array<string, mixed>
     */
    public function exportCbom(bool $includeTenants = false, bool $includeNodes = false): array
    {
        return $this->call('export_cbom', ['include_tenants' => $includeTenants, 'include_nodes' => $includeNodes]);
    }

    /**
     * Verifies the audit hash chain; returns the number of events.
     *
     * Example:
     *
     * ```php
     * $events = $provisioning->verifyAuditChain(); // throws if an event was altered or removed
     * ```
     */
    public function verifyAuditChain(): int
    {
        return (int) $this->call('verify_audit_chain')['events'];
    }
}
