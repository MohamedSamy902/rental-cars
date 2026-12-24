<?php

namespace App\Services\Fleet;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Owner-vehicle rent by Africa/Cairo civil calendar month.
 *
 * Each completed month is (inclusive civil days covered ÷ days in that month)
 * × the monthly amount. A month the agreement covers from its first civil date
 * through its last equals the monthly amount exactly. Counting uses date-only
 * UTC instants so a Cairo DST transition cannot drop or duplicate a civil day.
 * shares() omits the unfinished current month. currentMonthShare() returns that
 * open month on its own, using the same day ratio across the whole civil month.
 * Days after owner_agreement_ends_on
 * are omitted. Optional $countsFrom raises the money-count start (go-live floor)
 * without changing the legal agreement start used elsewhere. Existing dues are
 * not rewritten by this schedule.
 */
final class OwnerRentSchedule
{
    /**
     * @return array<string, int> year-month => amount in whole currency units
     */
    public function shares(
        ?string $startsOn,
        ?string $endsOn,
        int $monthlyAmount,
        string $today,
        ?string $countsFrom = null,
    ): array {
        if ($monthlyAmount < 1 || $startsOn === null || $startsOn === '') {
            return [];
        }

        $agreementStart = $this->civil($startsOn);
        $todayDate = $this->civil($today);
        if (! $agreementStart || ! $todayDate) {
            return [];
        }

        $start = $agreementStart;
        if ($countsFrom !== null && $countsFrom !== '') {
            $floor = $this->civil($countsFrom);
            if ($floor && $floor > $start) {
                $start = $floor;
            }
        }

        $endCap = null;
        if ($endsOn !== null && $endsOn !== '') {
            $endCap = $this->civil($endsOn);
            if (! $endCap || $endCap < $start) {
                return [];
            }
        }

        $totals = [];
        $cursor = $start->modify('first day of this month');
        $guard = 0;

        while ($guard < 240) {
            $guard++;
            $monthStart = $cursor;
            $monthEnd = $monthStart->modify('last day of this month');
            if ($monthEnd >= $todayDate) {
                break;
            }

            $coveredStart = $start > $monthStart ? $start : $monthStart;
            $coveredEnd = $endCap !== null && $endCap < $monthEnd ? $endCap : $monthEnd;
            if ($coveredStart <= $coveredEnd) {
                $daysInMonth = (int) $monthStart->format('t');
                $covered = $this->inclusiveDays($coveredStart, $coveredEnd);
                $amount = $covered === $daysInMonth
                    ? $monthlyAmount
                    : intdiv($covered * $monthlyAmount, max(1, $daysInMonth));
                if ($amount >= 1) {
                    $totals[$monthStart->format('Y-m')] = $amount;
                }
            }

            if ($endCap !== null && $monthEnd >= $endCap) {
                break;
            }

            $cursor = $monthStart->add(new DateInterval('P1M'))->modify('first day of this month');
        }

        return $totals;
    }

    /**
     * نصيب الشهر المدني الجاري، حتى لو الشهر لم ينتهِ. نفس نسبة الأيام داخل الشهر كله.
     */
    public function currentMonthShare(
        ?string $startsOn,
        ?string $endsOn,
        int $monthlyAmount,
        string $today,
        ?string $countsFrom = null,
    ): int {
        if ($monthlyAmount < 1 || $startsOn === null || $startsOn === '') {
            return 0;
        }

        $agreementStart = $this->civil($startsOn);
        $todayDate = $this->civil($today);
        if (! $agreementStart || ! $todayDate) {
            return 0;
        }

        $start = $agreementStart;
        if ($countsFrom !== null && $countsFrom !== '') {
            $floor = $this->civil($countsFrom);
            if ($floor && $floor > $start) {
                $start = $floor;
            }
        }

        $monthStart = $todayDate->modify('first day of this month');
        $monthEnd = $monthStart->modify('last day of this month');
        if ($start > $monthEnd) {
            return 0;
        }

        $endCap = null;
        if ($endsOn !== null && $endsOn !== '') {
            $endCap = $this->civil($endsOn);
            if (! $endCap || $endCap < $start) {
                return 0;
            }
        }

        $coveredStart = $start > $monthStart ? $start : $monthStart;
        $coveredEnd = $endCap !== null && $endCap < $monthEnd ? $endCap : $monthEnd;
        if ($coveredStart > $coveredEnd) {
            return 0;
        }

        $daysInMonth = (int) $monthStart->format('t');
        $covered = $this->inclusiveDays($coveredStart, $coveredEnd);

        return $covered === $daysInMonth
            ? $monthlyAmount
            : intdiv($covered * $monthlyAmount, max(1, $daysInMonth));
    }

    private function civil(string $value): ?DateTimeImmutable
    {
        $raw = substr($value, 0, 10);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $raw, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        if (! $date || ($errors && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0))) {
            return null;
        }

        return $date;
    }

    private function inclusiveDays(DateTimeImmutable $from, DateTimeImmutable $to): int
    {
        return (int) $from->diff($to)->days + 1;
    }
}
