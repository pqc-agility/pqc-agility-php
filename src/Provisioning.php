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
     * When a key has a `fingerprint`, the key is checked against it and refused with
     * `fingerprint_mismatch` if it differs: set it to the fingerprint the partner confirmed over
     * a second channel.
     *
     * @param array<string, string>|null $encryption `cipher`, `kem_algorithm`, `public_key_b64`, optional `fingerprint`
     * @param array<string, string>|null $signature `algorithm`, `public_key_b64`, optional `fingerprint`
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
     * Evaluates active key versions against their profiles; records transition actions. Open
     * actions about a key version that a rotation has since cut over become `done` (`closed` in
     * the report). Needs the policy administration credential.
     *
     * @return array<string, int>
     */
    public function evaluatePolicy(string $asOf, Actor $actor): array
    {
        return $this->call('evaluate_policy', ['as_of' => $asOf, 'actor' => $actor]);
    }

    /**
     * Transition actions, oldest first: by default the open ones (proposed, approved, in
     * progress). Page with `$after`, the last `action_id` seen; at most 500 a call. Needs a
     * native library released after `0.1.0-beta.5`, as does `setActionState`; with an older one
     * both fail with reason `unsupported`.
     *
     * Example:
     *
     * ```php
     * $open = $provisioning->listActions(keyLabel: 'customer-pii');
     * ```
     *
     * @param list<string>|null $states
     * @return list<array<string, mixed>>
     */
    public function listActions(
        ?array $states = null,
        ?string $orgId = null,
        ?string $keyLabel = null,
        ?string $after = null,
        int $limit = 100,
    ): array {
        $request = ['org_id' => $orgId, 'key_label' => $keyLabel, 'after' => $after, 'limit' => $limit];
        if ($states !== null) {
            $request['states'] = array_values($states);
        }
        return $this->call('list_actions', $request)['actions'];
    }

    /**
     * Moves a transition action on: proposed to approved or dismissed; approved to in_progress,
     * done or dismissed; in_progress to done or dismissed. Needs the policy administration
     * credential; the database refuses the provisioning one (`store_refused`).
     */
    public function setActionState(string $actionId, string $state, string $reason, Actor $actor): void
    {
        $this->call('set_action_state', [
            'action_id' => $actionId, 'state' => $state, 'reason' => $reason, 'actor' => $actor,
        ]);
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
     * Plans a rotation job from one key version to the next; returns the job identifier. A second
     * person approves it (`approveRotation`) before it starts.
     *
     * Example:
     *
     * ```php
     * $jobId = $provisioning->planRotation('customer-pii', 1, 2, 'in-place', 'in-place', $planner,
     *     orgId: $orgId);
     * $provisioning->approveRotation($jobId, $approver); // a different person
     * $provisioning->startRotation($jobId, $planner);
     * // ... $engine->rotateBatch and $engine->validateBatch, then:
     * $provisioning->recordChecks($jobId, 'customers', $checks, $planner);
     * if ($provisioning->completeValidation($jobId, $planner)) {
     *     $provisioning->cutOver($jobId, 'validated', $approver);
     * }
     * ```
     *
     * Guide: https://pqcagility.dev/docs/guides/rotation/
     */
    public function planRotation(
        string $keyLabel,
        int $fromVersion,
        int $toVersion,
        string $sourceReplicaRef,
        string $targetDatabaseRef,
        Actor $actor,
        ?string $orgId = null,
    ): string {
        return (string) $this->call('plan_rotation', [
            'org_id' => $orgId, 'key_label' => $keyLabel, 'from_version' => $fromVersion,
            'to_version' => $toVersion, 'source_replica_ref' => $sourceReplicaRef,
            'target_database_ref' => $targetDatabaseRef, 'actor' => $actor,
        ])['job_id'];
    }

    /** Approves a planned job; refused (`same_actor`) for the person who planned it. */
    public function approveRotation(string $jobId, Actor $actor): void
    {
        $this->call('approve_rotation', ['job_id' => $jobId, 'actor' => $actor]);
    }

    /** Starts an approved job (batches may run). */
    public function startRotation(string $jobId, Actor $actor): void
    {
        $this->call('start_rotation', ['job_id' => $jobId, 'actor' => $actor]);
    }

    /** Cancels a job before cutover. */
    public function cancelRotation(string $jobId, Actor $actor): void
    {
        $this->call('cancel_rotation', ['job_id' => $jobId, 'actor' => $actor]);
    }

    /**
     * Records the validation checks of one table (from `Engine::validateBatch`).
     *
     * @param list<array<string, mixed>> $checks
     */
    public function recordChecks(string $jobId, string $tableName, array $checks, Actor $actor): void
    {
        $this->call('record_checks', [
            'job_id' => $jobId, 'table_name' => $tableName, 'checks' => array_values($checks), 'actor' => $actor,
        ]);
    }

    /** Ends validation; returns whether every recorded check passed. */
    public function completeValidation(string $jobId, Actor $actor): bool
    {
        return (bool) $this->call('complete_validation', ['job_id' => $jobId, 'actor' => $actor])['passed'];
    }

    /** Cuts over after a passed validation: the old version stops being used. */
    public function cutOver(string $jobId, string $reason, Actor $actor): void
    {
        $this->call('cut_over', ['job_id' => $jobId, 'reason' => $reason, 'actor' => $actor]);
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

    /**
     * Verifies the audit hash chain and checks it against signed checkpoints, under the
     * `audit_checkpoints.trusted_keys` of the configuration; returns the number of events. A
     * rebuilt chain, or removed events, throw.
     *
     * Pass the copies kept outside the database; `$includeStored` also checks the rows in
     * `audit_checkpoints`. `$minCheckpoints` (distinct checkpoints checked) and
     * `$minCoveredEvents` (events covered by the newest one) throw unless that much was checked.
     *
     * @param list<array<string, mixed>> $checkpoints
     */
    public function verifyAuditChainWith(
        array $checkpoints,
        bool $includeStored = false,
        ?int $minCheckpoints = null,
        ?int $minCoveredEvents = null,
    ): int {
        return $this->verifyAuditChainReport($checkpoints, $includeStored, $minCheckpoints, $minCoveredEvents)['events'];
    }

    /**
     * `verifyAuditChainWith`, returning the whole report: `events`, `checkpoints_checked`
     * (distinct checkpoints), `checkpoint_covered_events` (events covered by the newest one),
     * `checkpoints_skipped` (ids signed by a disabled key) and, when copies were given without
     * `$includeStored`, `stored_not_in_copies` (stored checkpoint ids missing from the copies).
     *
     * @param list<array<string, mixed>> $checkpoints
     * @return array{events: int, checkpoints_checked: int, checkpoint_covered_events: int, checkpoints_skipped: list<string>, stored_not_in_copies?: list<string>}
     */
    public function verifyAuditChainReport(
        array $checkpoints,
        bool $includeStored = false,
        ?int $minCheckpoints = null,
        ?int $minCoveredEvents = null,
    ): array {
        $r = $this->call('verify_audit_chain', [
            'checkpoints' => array_values($checkpoints),
            'include_stored' => $includeStored,
        ] + self::coverageRule($minCheckpoints, $minCoveredEvents));
        $report = [
            'events' => (int) $r['events'],
            'checkpoints_checked' => (int) $r['checkpoints_checked'],
            'checkpoint_covered_events' => (int) $r['checkpoint_covered_events'],
            'checkpoints_skipped' => array_values($r['checkpoints_skipped'] ?? []),
        ];
        if (array_key_exists('stored_not_in_copies', $r)) {
            $report['stored_not_in_copies'] = array_values($r['stored_not_in_copies']);
        }
        return $report;
    }

    /**
     * Writes a signed checkpoint of the audit chain with `audit_checkpoints.signer` (policy
     * administration credential). Keep the returned record outside the database too: a
     * write-once bucket, a ticket, or a log service.
     *
     * @return array<string, mixed>
     */
    public function writeCheckpoint(): array
    {
        return $this->call('write_checkpoint');
    }

    /**
     * The checkpoints stored in `audit_checkpoints`, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function checkpoints(): array
    {
        return array_values($this->call('checkpoints')['checkpoints']);
    }

    /**
     * Generates an ML-DSA-65 checkpoint key file: `key_file` (the private key: keep it in a
     * secrets store), `signer_key_id`, and `public_key_b64` for `audit_checkpoints.trusted_keys`.
     * Prefer a KMS key in production.
     *
     * @return array{key_file: string, signer_key_id: string, public_key_b64: string}
     */
    public function generateCheckpointKey(): array
    {
        return $this->call('generate_checkpoint_key');
    }
}
