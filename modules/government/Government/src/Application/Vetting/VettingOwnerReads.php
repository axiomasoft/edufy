<?php

declare(strict_types=1);

namespace Government\Application\Vetting;

use Closure;
use Government\Contracts\VettingOwnerFacts;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Ephemeral owner observations for one vetting command; never accepted from a command payload. */
final class VettingOwnerReads implements VettingOwnerFacts
{
    /** @var array<string, mixed>|null */
    private ?array $facts = null;

    private bool $observing = false;

    /** @var array<string, mixed>|null */
    private ?array $policy = null;

    private ?Closure $deadline = null;

    /**
     * @template T
     * @template R
     *
     * @param  Closure(): T  $observe
     * @param  Closure(T): R  $commit
     * @return R
     */
    public function run(Closure $observe, Closure $commit, ?Closure $deadline = null): mixed
    {
        self::outsideTransaction();
        if ($this->facts !== null) {
            throw new LogicException('Vetting commands cannot reuse another command observation.');
        }
        $this->facts = [];
        $this->observing = true;
        $date = today()->toDateString();
        try {
            $observation = $observe();
            self::outsideTransaction();
            if (today()->toDateString() !== $date) {
                throw new LogicException('Vetting observations crossed the appointment date boundary.');
            }
            $this->observing = false;
            $this->deadline = $deadline;
            $this->checkpoint();

            return $commit($observation);
        } finally {
            $this->facts = null;
            $this->observing = false;
            $this->policy = null;
            $this->deadline = null;
        }
    }

    /** Local checks only: safe after blocking SQL and immediately before commit. */
    public function checkpoint(): void
    {
        if ($this->facts === null || $this->observing) {
            return;
        }
        ($this->deadline)?->__invoke();
        if ($this->policy !== null && ($this->policy !== $this->policyBinding()
            || (($this->policy['snapshot']['fresh_until'] ?? null) !== null
                && strtotime($this->policy['snapshot']['fresh_until']) <= time()))) {
            throw new LogicException('Appointment policy changed or expired after owner observation.');
        }
    }

    /** @param Closure(): bool $read */
    public function exists(string $userId, Closure $read): bool
    {
        return $this->read('exists:'.$userId, $read);
    }

    /** @param Closure(): bool $read */
    public function administrator(string $userId, Closure $read): bool
    {
        return $this->read('administrator:'.$userId, $read);
    }

    /**
     * @param  Closure(): list<string>  $read
     * @return list<string>
     */
    public function administratorIds(Closure $read): array
    {
        return $this->read('administrator_ids', $read);
    }

    /** @param Closure(): mixed $read */
    public function appointmentMonths(Closure $read): mixed
    {
        $months = $this->read('appointment_months', $read);
        if ($this->observing) {
            $this->policy = $this->policyBinding();
            $snapshot = $this->policy['snapshot'];
            $override = $this->policy['override'];
            if ($snapshot !== null || $override !== null) {
                $values = $snapshot === null ? [] : json_decode($snapshot['values'], true, flags: JSON_THROW_ON_ERROR);
                $current = $override === null ? ($values['gov.appointment_max_months'] ?? null) : json_decode($override['value'], true, flags: JSON_THROW_ON_ERROR);
                if ($current !== $months) {
                    throw new LogicException('Appointment policy changed during observation.');
                }
            }
        } elseif ($this->facts !== null) {
            if ($this->policy !== $this->policyBinding()) {
                throw new LogicException('Appointment policy changed after owner observation.');
            }
            $snapshot = $this->policy['snapshot'] ?? null;
            if ($snapshot !== null && strtotime($snapshot['fresh_until']) < time()) {
                throw new LogicException('Appointment policy expired after owner observation.');
            }
        }

        return $months;
    }

    /** @return array<string, mixed> */
    private function policyBinding(): array
    {
        $snapshot = DB::table('carrier_policy_snapshot')->where('scope_type', 'platform')->whereNull('scope_id')
            ->first(['id', 'version', 'values', 'floors', 'fresh_until']);
        $override = DB::table('carrier_policy_override')->where('scope_type', 'platform')->whereNull('scope_id')
            ->where('setting_key', 'gov.appointment_max_months')->first(['id', 'value', 'updated_at']);

        return ['snapshot' => $snapshot === null ? null : (array) $snapshot, 'override' => $override === null ? null : (array) $override];
    }

    public static function outsideTransaction(): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Vetting owner IO requires a call outside a caller transaction.');
        }
    }

    /** @param Closure(): mixed $read */
    private function read(string $key, Closure $read): mixed
    {
        if ($this->facts !== null && ! $this->observing) {
            $this->checkpoint();
            if (! array_key_exists($key, $this->facts)) {
                throw new LogicException('Missing owner observation for this vetting command: '.$key);
            }

            return $this->facts[$key];
        }
        self::outsideTransaction();
        $value = $read();
        if ($this->observing) {
            $this->facts[$key] = $value;
        }

        return $value;
    }
}
