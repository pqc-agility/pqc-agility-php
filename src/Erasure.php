<?php

declare(strict_types=1);

namespace PqcAgility;

/**
 * Retention-aware erasure (the erasure operator's database user). A label of a data subject is
 * erased only when no retention rule and no legal hold keeps it; the rest waits for `processDue`,
 * run daily.
 */
final class Erasure extends Handle
{
    protected const KIND = 'erasure';

    /** Declared apart: older libraries do not have the erasure functions. */
    protected static function library(): \FFI
    {
        return Library::erasureFfi();
    }

    /**
     * Records a retention rule (`$keyLabel` null: every label): keep until a date
     * (`until: 'YYYY-MM-DD'`), or for `$days` after the application reports `$trigger`. Returns the
     * constraint identifier.
     *
     * Example:
     *
     * ```php
     * $erasure = new Erasure($config); // connects as the erasure operator's database user
     * $erasure->setRetention($customerId, 'AML record keeping', $operator, orgId: $orgId,
     *     keyLabel: 'kyc-pii', until: '2031-12-31');
     * $decision = $erasure->requestErasure($customerId, 'DSR-2026-001', '2026-12-22', $operator,
     *     orgId: $orgId);
     * print_r($decision['erased']);
     * $erased = $erasure->processDue('2032-01-01', $operator); // the daily job
     * ```
     *
     * Guide: https://pqcagility.dev/docs/guides/erasure/
     */
    public function setRetention(
        string $dataSubjectId,
        string $basisRef,
        Actor $actor,
        ?string $orgId = null,
        ?string $keyLabel = null,
        ?string $until = null,
        ?string $trigger = null,
        ?int $days = null,
    ): string {
        $rule = $trigger === null ? ['until' => $until] : ['trigger' => $trigger, 'days' => $days];
        return (string) $this->call('set_retention', [
            'org_id' => $orgId, 'data_subject_id' => $dataSubjectId, 'key_label' => $keyLabel,
            'basis_ref' => $basisRef, 'rule' => $rule, 'actor' => $actor,
        ])['constraint_id'];
    }

    /**
     * Records that the application's trigger occurred (e.g. `loan_settled`); returns the number of
     * retention rules whose period now runs.
     */
    public function recordTrigger(
        string $dataSubjectId,
        string $triggerName,
        string $occurredOn,
        Actor $actor,
        ?string $orgId = null,
    ): int {
        return (int) $this->call('record_trigger', [
            'org_id' => $orgId, 'data_subject_id' => $dataSubjectId, 'trigger_name' => $triggerName,
            'occurred_on' => $occurredOn, 'actor' => $actor,
        ])['constraints'];
    }

    /** Releases a retention rule (e.g. the obligation ended early); returns the number released. */
    public function releaseRetention(
        string $dataSubjectId,
        string $basisRef,
        Actor $actor,
        ?string $orgId = null,
        ?string $keyLabel = null,
    ): int {
        return (int) $this->call('release_retention', [
            'org_id' => $orgId, 'data_subject_id' => $dataSubjectId, 'key_label' => $keyLabel,
            'basis_ref' => $basisRef, 'actor' => $actor,
        ])['released'];
    }

    /**
     * Places a legal hold on every key of a data subject: erasure waits until it is released. The
     * reason must not contain personal data. Returns the number of keys held.
     *
     * Example:
     *
     * ```php
     * $erasure->setLegalHold($customerId, 'Litigation hold LH-12', $operator, orgId: $orgId);
     * $erasure->releaseLegalHold($customerId, $operator, orgId: $orgId);
     * ```
     *
     * Guide: https://pqcagility.dev/docs/guides/erasure/
     */
    public function setLegalHold(string $dataSubjectId, string $reason, Actor $actor, ?string $orgId = null): int
    {
        return (int) $this->call('set_legal_hold', [
            'org_id' => $orgId, 'data_subject_id' => $dataSubjectId, 'reason' => $reason, 'actor' => $actor,
        ])['keys'];
    }

    /** Releases a legal hold; a waiting erasure runs at the next `processDue`. Returns the number of keys. */
    public function releaseLegalHold(string $dataSubjectId, Actor $actor, ?string $orgId = null): int
    {
        return (int) $this->call('release_legal_hold', [
            'org_id' => $orgId, 'data_subject_id' => $dataSubjectId, 'actor' => $actor,
        ])['keys'];
    }

    /**
     * Requests erasure (`$keyLabel` null: every label): erases what nothing keeps and defers the
     * rest. Returns `request_id`, `erased` (labels), `deferred` (label, `until`, `bases`,
     * `legal_hold`), and `completed`.
     *
     * @return array<string, mixed>
     */
    public function requestErasure(
        string $dataSubjectId,
        string $requestRef,
        string $today,
        Actor $actor,
        ?string $orgId = null,
        ?string $keyLabel = null,
    ): array {
        return $this->call('request_erasure', [
            'org_id' => $orgId, 'data_subject_id' => $dataSubjectId, 'key_label' => $keyLabel,
            'request_ref' => $requestRef, 'today' => $today, 'actor' => $actor,
        ]);
    }

    /**
     * The daily job: erases deferred labels that nothing keeps any more (at most `$limit` requests).
     * Returns the labels erased, so the application can clear their blind indexes.
     *
     * @return list<array<string, mixed>>
     */
    public function processDue(string $today, Actor $actor, int $limit = 100): array
    {
        return $this->call('process_due', ['today' => $today, 'limit' => $limit, 'actor' => $actor])['erased'];
    }

    /** Cancels a pending request. */
    public function cancelRequest(string $requestId, string $reason, Actor $actor): void
    {
        $this->call('cancel_request', ['request_id' => $requestId, 'reason' => $reason, 'actor' => $actor]);
    }

    /**
     * Lifts the tombstone of an erased label, so new values may be written under it again; returns
     * the number of tombstones lifted.
     */
    public function reinstate(string $dataSubjectId, string $keyLabel, Actor $actor, ?string $orgId = null): int
    {
        return (int) $this->call('reinstate', [
            'org_id' => $orgId, 'data_subject_id' => $dataSubjectId, 'key_label' => $keyLabel, 'actor' => $actor,
        ])['reinstated'];
    }
}
