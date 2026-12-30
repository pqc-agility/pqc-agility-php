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
     * Places a legal hold on a data subject: records it, with its own identifier, and holds every
     * key of the subject; erasure waits until every hold on the subject is released. The reason
     * must not contain personal data. Returns `legal_hold_id` and `keys` (keys held).
     *
     * Example:
     *
     * ```php
     * $hold = $erasure->setLegalHold($customerId, 'Litigation hold LH-12', $operator, orgId: $orgId);
     * $erasure->releaseLegalHold($customerId, $operator, orgId: $orgId, legalHoldId: $hold['legal_hold_id']);
     * ```
     *
     * Guide: https://pqcagility.dev/docs/guides/erasure/
     *
     * @return array{legal_hold_id: string, keys: int}
     */
    public function setLegalHold(string $dataSubjectId, string $reason, Actor $actor, ?string $orgId = null): array
    {
        $r = $this->call('set_legal_hold', [
            'org_id' => $orgId, 'data_subject_id' => $dataSubjectId, 'reason' => $reason, 'actor' => $actor,
        ]);
        return ['legal_hold_id' => (string) $r['legal_hold_id'], 'keys' => (int) $r['keys']];
    }

    /**
     * Releases the hold `$legalHoldId`, or every open hold of the subject when null. The keys stay
     * held while another hold is open; otherwise a waiting erasure runs at the next `processDue`.
     * Returns `holds_released` and `keys` (keys released: 0 while another hold stays open).
     *
     * @return array{holds_released: int, keys: int}
     */
    public function releaseLegalHold(
        string $dataSubjectId,
        Actor $actor,
        ?string $orgId = null,
        ?string $legalHoldId = null,
    ): array {
        $r = $this->call('release_legal_hold', [
            'org_id' => $orgId, 'data_subject_id' => $dataSubjectId, 'legal_hold_id' => $legalHoldId,
            'actor' => $actor,
        ]);
        return ['holds_released' => (int) $r['holds_released'], 'keys' => (int) $r['keys']];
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

    /**
     * Verifies the erasure event hash chain; throws if an event was changed outside the library
     * or inserted between two others, if an event or the chain head is missing, if the events
     * written before the chain began changed, or if a legal hold record has no event for its
     * placement or release. Returns `events` (chained events, all checked),
     * `unchained_before_upgrade` (events written before the database upgrade that added the
     * chain: counted, not checked), `last_row_hash` and `last_erasure_event_id`.
     *
     * Keep the result outside the database and pass it as `$previous` next time: its
     * `last_row_hash` must still be the hash of event number `events`, so events removed with
     * the chain head set back to match throw too (only those two keys are read).
     *
     * @param array{events: int, last_row_hash: string}|null $previous
     * @return array{events: int, unchained_before_upgrade: int, last_row_hash: string, last_erasure_event_id: ?string}
     */
    public function verifyEventChain(?array $previous = null): array
    {
        $request = [];
        if ($previous !== null) {
            $request = [
                'previous_events' => (int) $previous['events'],
                'previous_last_row_hash' => (string) $previous['last_row_hash'],
            ];
        }
        $r = $this->call('verify_event_chain', $request);
        return [
            'events' => (int) $r['events'],
            'unchained_before_upgrade' => (int) $r['unchained_before_upgrade'],
            'last_row_hash' => (string) $r['last_row_hash'],
            'last_erasure_event_id' => $r['last_erasure_event_id'] ?? null,
        ];
    }

    /**
     * After a restore of the subject keys from a backup taken at `$sinceEpochMs` (milliseconds
     * since the Unix epoch, not later than now): verifies the event chain first (throws if it
     * fails), then deletes again every key erased since (a key created after its erasure is kept)
     * and every key with a tombstone, and sets legal holds again from the hold records. Each data
     * subject whose keys changed gets a `replayed` event recorded under `$actor`. Safe to repeat.
     * Returns `keys_deleted` and `hold_changes`.
     *
     * @return array{keys_deleted: int, hold_changes: int}
     */
    public function replayErasureEvents(int $sinceEpochMs, Actor $actor): array
    {
        $r = $this->call('replay_erasure_events', ['since_epoch_ms' => $sinceEpochMs, 'actor' => $actor]);
        return ['keys_deleted' => (int) $r['keys_deleted'], 'hold_changes' => (int) $r['hold_changes']];
    }
}
