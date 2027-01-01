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
     * $decision = $erasure->requestErasureAllLabels($customerId, 'DSR-2026-001', '2026-12-22', $operator,
     *     orgId: $orgId);
     * print_r($decision['erased']);
     * $erased = $erasure->processDueToday($operator); // the daily job: today, in the library's time_zone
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

    /**
     * Releases the retention rule `$basisRef` of the subject's label `$keyLabel` (e.g. the
     * obligation ended early); for a rule set without a label, which covers every label of the
     * subject, call `releaseSubjectRetention`. Returns the number released.
     */
    public function releaseRetention(
        string $dataSubjectId,
        string $keyLabel,
        string $basisRef,
        Actor $actor,
        ?string $orgId = null,
    ): int {
        self::requireText('releaseRetention', 'keyLabel', $keyLabel);
        return $this->retentionRelease($dataSubjectId, $keyLabel, $basisRef, $actor, $orgId);
    }

    /**
     * Releases the retention rule `$basisRef` set without a label (it covers every label of the
     * subject); returns the number released.
     */
    public function releaseSubjectRetention(
        string $dataSubjectId,
        string $basisRef,
        Actor $actor,
        ?string $orgId = null,
    ): int {
        self::noExtraArguments('releaseSubjectRetention', func_num_args(), 4);
        return $this->retentionRelease($dataSubjectId, null, $basisRef, $actor, $orgId);
    }

    private function retentionRelease(
        string $dataSubjectId,
        ?string $keyLabel,
        string $basisRef,
        Actor $actor,
        ?string $orgId,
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
     * $erasure->releaseLegalHold($customerId, $hold['legal_hold_id'], $operator, orgId: $orgId);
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
     * Releases the hold `$legalHoldId` (from `setLegalHold`); to release every open hold of the
     * subject, call `releaseAllLegalHolds`. The keys stay held while another hold is open;
     * otherwise a waiting erasure runs at the next `processDue`. Returns `holds_released` and
     * `keys` (keys released: 0 while another hold stays open).
     *
     * @return array{holds_released: int, keys: int}
     */
    public function releaseLegalHold(
        string $dataSubjectId,
        string $legalHoldId,
        Actor $actor,
        ?string $orgId = null,
    ): array {
        self::requireText('releaseLegalHold', 'legalHoldId', $legalHoldId);
        return $this->releaseHolds($dataSubjectId, $legalHoldId, $actor, $orgId);
    }

    /**
     * Releases every open legal hold of the subject, including holds placed before the hold
     * records existed. Returns `holds_released` and `keys`.
     *
     * @return array{holds_released: int, keys: int}
     */
    public function releaseAllLegalHolds(string $dataSubjectId, Actor $actor, ?string $orgId = null): array
    {
        self::noExtraArguments('releaseAllLegalHolds', func_num_args(), 3);
        return $this->releaseHolds($dataSubjectId, null, $actor, $orgId);
    }

    /**
     * A call to an "all" method with more arguments than it takes was meant for the narrow method
     * (an extra label or hold id): refused, as PHP would otherwise drop the extra argument.
     */
    /**
     * `$simulateFutureDate` must be a real boolean: PHP would turn a string such as "false" into true in
     * a file without strict types, and a stray extra argument would become the flag.
     */
    private static function futureDay(string $method, mixed $allow): bool
    {
        if (!is_bool($allow)) {
            throw new PqcaException('invalid_request', "$method: simulateFutureDate must be true or false");
        }
        return $allow;
    }

    private static function noExtraArguments(string $method, int $given, int $max): void
    {
        if ($given > $max) {
            throw new PqcaException(
                'invalid_request',
                "$method takes at most $max arguments; to narrow the call to one label or hold, use the method that takes it",
            );
        }
    }

    /** @return array{holds_released: int, keys: int} */
    private function releaseHolds(string $dataSubjectId, ?string $legalHoldId, Actor $actor, ?string $orgId): array
    {
        $r = $this->call('release_legal_hold', [
            'org_id' => $orgId, 'data_subject_id' => $dataSubjectId, 'legal_hold_id' => $legalHoldId,
            'actor' => $actor,
        ]);
        return ['holds_released' => (int) $r['holds_released'], 'keys' => (int) $r['keys']];
    }

    /**
     * Requests erasure of the subject's key `$keyLabel`; to erase every label, call
     * `requestErasureAllLabels`. Erases what nothing keeps and defers the rest. Returns
     * `request_id`, `erased` (labels), `deferred` (label, `until`, `bases`, `legal_hold`), and
     * `completed`.
     *
     * `$today` is today's date ({@see today()}): a later day is refused (`invalid_request`), as it
     * would erase data before its retention ends; exactly with `time_zone`, and with one day
     * of tolerance without it (today is then the UTC date). `$simulateFutureDate` is only for tests that
     * move time forward.
     *
     * @return array<string, mixed>
     */
    public function requestErasure(
        string $dataSubjectId,
        string $keyLabel,
        string $requestRef,
        string $today,
        Actor $actor,
        ?string $orgId = null,
        mixed $simulateFutureDate = false,
    ): array {
        self::requireText('requestErasure', 'keyLabel', $keyLabel);
        return $this->erasureRequest($dataSubjectId, $keyLabel, $requestRef, $today, $actor, $orgId,
            self::futureDay('requestErasure', $simulateFutureDate));
    }

    /**
     * Requests erasure of every key of the subject (every label), as `requestErasure` does for one.
     *
     * @return array<string, mixed>
     */
    public function requestErasureAllLabels(
        string $dataSubjectId,
        string $requestRef,
        string $today,
        Actor $actor,
        ?string $orgId = null,
        mixed $simulateFutureDate = false,
    ): array {
        self::noExtraArguments('requestErasureAllLabels', func_num_args(), 6);
        return $this->erasureRequest($dataSubjectId, null, $requestRef, $today, $actor, $orgId,
            self::futureDay('requestErasureAllLabels', $simulateFutureDate));
    }

    /** @return array<string, mixed> */
    private function erasureRequest(
        string $dataSubjectId,
        ?string $keyLabel,
        string $requestRef,
        string $today,
        Actor $actor,
        ?string $orgId,
        bool $simulateFutureDate,
    ): array {
        return $this->call('request_erasure', [
            'org_id' => $orgId, 'data_subject_id' => $dataSubjectId, 'key_label' => $keyLabel,
            'request_ref' => $requestRef, 'today' => $today, 'actor' => $actor,
            ...($simulateFutureDate ? ['simulate_future_date' => true] : []),
        ]);
    }

    /** A value that narrows a call to one hold or one label must not be empty. */
    private static function requireText(string $method, string $name, string $value): void
    {
        if ($value === '') {
            throw new PqcaException(
                'invalid_request',
                "{$method} needs {$name} as a non-empty string; the method for all of them has its own name",
            );
        }
    }

    /**
     * The daily job: erases deferred labels that nothing keeps any more (at most `$limit` requests).
     * Returns the labels erased, so the application can clear their blind indexes. `$today` is
     * today's date ({@see today()}): a later day is refused (`invalid_request`). A daily job calls
     * {@see processDueToday()}; a date is for catching up a missed day. `$simulateFutureDate` is only
     * for tests that move time forward.
     *
     * @return list<array<string, mixed>>
     */
    public function processDue(string $today, Actor $actor, int $limit = 100, mixed $simulateFutureDate = false): array
    {
        $simulateFutureDate = self::futureDay('processDue', $simulateFutureDate);
        $request = ['today' => $today, 'limit' => $limit, 'actor' => $actor];
        if ($simulateFutureDate) {
            $request['simulate_future_date'] = true;
        }
        return $this->call('process_due', $request)['erased'];
    }

    /**
     * {@see processDue()} for today's date in the library's time zone (`time_zone`,
     * UTC without one): what a daily job calls, so it never passes a date.
     *
     * @return list<array<string, mixed>>
     */
    public function processDueToday(Actor $actor, int $limit = 100): array
    {
        return $this->call('process_due', ['limit' => $limit, 'actor' => $actor])['erased'];
    }

    /**
     * Today's date (`YYYY-MM-DD`) in the library's time zone (`time_zone`, an IANA
     * name such as `Asia/Kolkata`; UTC without one): the date for {@see requestErasure()} and
     * retention rules.
     */
    public function today(): string
    {
        return (string) $this->call('today')['today'];
    }

    /** The library's time zone (configuration `time_zone`), or null. */
    public function timeZone(): ?string
    {
        $zone = $this->call('today')['time_zone'];
        return $zone === null ? null : (string) $zone;
    }

    /** Cancels a pending request. */
    public function cancelRequest(string $requestId, string $reason, Actor $actor): void
    {
        $this->call('cancel_request', ['request_id' => $requestId, 'reason' => $reason, 'actor' => $actor]);
    }

    /**
     * Lifts the tombstone of an erased label, so new values may be written under it again; returns
     * the number of tombstones lifted.
     *
     * Erasure is one-way: give a person who comes back a new data subject id, so their old history
     * stays apart. Keep this for undoing a mistaken erasure, after clearing the person's values from
     * before it: those never open again (key_not_found before reinstatement, signature_invalid after
     * it, as they are checked against the new key).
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
     * written before the chain began changed, or if a legal hold record has no matching event for
     * its placement or release. Returns `events` (chained events, all checked),
     * `unchained_before_upgrade` (events written before the database upgrade that added the
     * chain: counted, not checked), `last_row_hash` and `last_erasure_event_id`. Keep the result
     * outside the database and pass it to `verifyEventChainWith` next time.
     *
     * @return array{events: int, unchained_before_upgrade: int, last_row_hash: string, last_erasure_event_id: ?string}
     */
    public function verifyEventChain(): array
    {
        if (func_num_args() > 0) {
            throw new PqcaException(
                'invalid_request',
                'verifyEventChain takes no arguments; to check against an earlier report, call verifyEventChainWith',
            );
        }
        return $this->eventChain([]);
    }

    /**
     * `verifyEventChain`, and also checks the chain against `$previous`, the result of an earlier
     * verification kept outside the database: its `last_row_hash` must still be the hash of event
     * number `events`, so events removed up to that position with the chain head set back to
     * match throw too (only those two keys are read).
     *
     * @param array{events: int, last_row_hash: string} $previous
     * @return array{events: int, unchained_before_upgrade: int, last_row_hash: string, last_erasure_event_id: ?string}
     */
    public function verifyEventChainWith(array $previous): array
    {
        if (!isset($previous['events'], $previous['last_row_hash'])) {
            throw new PqcaException(
                'invalid_request',
                'verifyEventChainWith needs the result of an earlier verification (events, last_row_hash);'
                . ' without one, call verifyEventChain',
            );
        }
        return $this->eventChain([
            'previous_events' => $previous['events'],
            'previous_last_row_hash' => $previous['last_row_hash'],
        ]);
    }

    /**
     * `verifyEventChain` (with `$previous`: `verifyEventChainWith`), and also checks the chain
     * against signed checkpoints under `erasure_checkpoints.trusted_keys` (`audit_checkpoints.trusted_keys` without that section):
     * pass the copies kept outside the database; `$includeStored` also checks the rows in
     * `data_subject_erasure_checkpoints`. A rebuilt chain, removed events, an unknown key, a
     * checkpoint of the audit chain, or one past the end of the chain throw; so does a check
     * short of `$minCheckpoints` (distinct checkpoints) or `$minCoveredEvents` (events covered by
     * the newest one). Returns the `verifyEventChain` result plus `checkpoints_checked`,
     * `checkpoint_covered_events`, `checkpoints_skipped` (ids signed by a disabled key) and, when
     * copies were given without `$includeStored`, `stored_not_in_copies` (stored checkpoint ids
     * missing from the copies).
     *
     * @param list<array<string, mixed>> $checkpoints
     * @param array{events: int, last_row_hash: string}|null $previous
     * @return array{events: int, unchained_before_upgrade: int, last_row_hash: string, last_erasure_event_id: ?string, checkpoints_checked: int, checkpoint_covered_events: int, checkpoints_skipped: list<string>, stored_not_in_copies?: list<string>}
     */
    public function verifyEventChainWithCheckpoints(
        array $checkpoints,
        bool $includeStored = false,
        ?array $previous = null,
        ?int $minCheckpoints = null,
        ?int $minCoveredEvents = null,
    ): array {
        if (!array_is_list($checkpoints)) {
            throw new PqcaException(
                'invalid_request',
                'verifyEventChainWithCheckpoints needs a list of checkpoints (empty only with includeStored; the chain alone is verifyEventChain)',
            );
        }
        $request = ['checkpoints' => $checkpoints, 'include_stored' => $includeStored]
            + self::coverageRule($minCheckpoints, $minCoveredEvents);
        if ($previous !== null) {
            if (!isset($previous['events'], $previous['last_row_hash'])) {
                throw new PqcaException(
                    'invalid_request',
                    '$previous is the result of an earlier verification (events, last_row_hash)',
                );
            }
            $request['previous_events'] = $previous['events'];
            $request['previous_last_row_hash'] = $previous['last_row_hash'];
        }
        return $this->eventChain($request);
    }

    /**
     * Writes a signed checkpoint of the erasure event chain with `erasure_checkpoints.signer`
     * (`audit_checkpoints.signer` without that section; erasure operator credential). Keep the returned record outside
     * the database too: a write-once bucket, a ticket, or a log service.
     *
     * @return array<string, mixed>
     */
    public function writeErasureCheckpoint(): array
    {
        return $this->call('write_erasure_checkpoint');
    }

    /**
     * The checkpoints stored in `data_subject_erasure_checkpoints`, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function erasureCheckpoints(): array
    {
        return array_values($this->call('erasure_checkpoints')['checkpoints']);
    }

    /**
     * @param array<string, mixed> $request
     * @return array{events: int, unchained_before_upgrade: int, last_row_hash: string, last_erasure_event_id: ?string, checkpoints_checked?: int, checkpoint_covered_events?: int, checkpoints_skipped?: list<string>, stored_not_in_copies?: list<string>}
     */
    private function eventChain(array $request): array
    {
        $r = $this->call('verify_event_chain', $request);
        $report = [
            'events' => (int) $r['events'],
            'unchained_before_upgrade' => (int) $r['unchained_before_upgrade'],
            'last_row_hash' => (string) $r['last_row_hash'],
            'last_erasure_event_id' => $r['last_erasure_event_id'] ?? null,
        ];
        if (array_key_exists('checkpoints', $request)) {
            $report['checkpoints_checked'] = (int) $r['checkpoints_checked'];
            $report['checkpoint_covered_events'] = (int) $r['checkpoint_covered_events'];
            $report['checkpoints_skipped'] = array_values($r['checkpoints_skipped'] ?? []);
            if (array_key_exists('stored_not_in_copies', $r)) {
                $report['stored_not_in_copies'] = array_values($r['stored_not_in_copies']);
            }
        }
        return $report;
    }

    /**
     * After a restore of the subject keys from a backup taken at `$sinceDatetimeEpoch`
     * (microseconds since the Unix epoch, not later than now): verifies the event chain first (throws if it
     * fails), then deletes again every key erased since (a key created after its erasure is kept)
     * and every key with a tombstone, and sets legal holds again from the hold records. Each data
     * subject whose keys changed gets a `replayed` event recorded under `$actor`. Safe to repeat.
     * Returns `keys_deleted` and `hold_changes`.
     *
     * With trusted keys under `erasure_checkpoints.trusted_keys` (`audit_checkpoints.trusted_keys` without that section), the chain is also
     * checked against the stored checkpoints first (without trusted keys, the hash chain alone,
     * and a `$minCheckpoints` of 1 or more then throws); `$checkpoints` adds copies kept outside the database,
     * `$includeStored` (default: true when keys are trusted) says whether the stored ones count,
     * and `$minCheckpoints` / `$minCoveredEvents` throw unless that much was checked.
     *
     * @param list<array<string, mixed>>|null $checkpoints
     * @return array{keys_deleted: int, hold_changes: int}
     */
    public function replayErasureEvents(
        int $sinceDatetimeEpoch,
        Actor $actor,
        ?array $checkpoints = null,
        ?bool $includeStored = null,
        ?int $minCheckpoints = null,
        ?int $minCoveredEvents = null,
    ): array {
        $request = ['since_datetime_epoch' => $sinceDatetimeEpoch, 'actor' => $actor]
            + self::coverageRule($minCheckpoints, $minCoveredEvents);
        if ($checkpoints !== null) {
            if (!array_is_list($checkpoints)) {
                throw new PqcaException('invalid_request', '$checkpoints is a list of checkpoints');
            }
            $request['checkpoints'] = $checkpoints;
        }
        if ($includeStored !== null) {
            $request['include_stored'] = $includeStored;
        }
        $r = $this->call('replay_erasure_events', $request);
        return ['keys_deleted' => (int) $r['keys_deleted'], 'hold_changes' => (int) $r['hold_changes']];
    }
}
