<?php

namespace App\Support\Pricing;

use Carbon\CarbonImmutable;

/**
 * Semaines calendaires (lundi → dimanche) d’une période travaillée : base du paiement hebdomadaire d’avance. La
 * première et la dernière semaine peuvent être partielles.
 */
class WeeklyPeriods
{
    /**
     * @return list<array{start: CarbonImmutable, end: CarbonImmutable, days: int}>
     */
    public function split(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $weeks = [];
        $start = $start->startOfDay();
        $end = $end->startOfDay()->max($start);

        for ($from = $start; $from->lessThanOrEqualTo($end); $from = $from->endOfWeek(CarbonImmutable::SUNDAY)->addDay()->startOfDay()) {
            $to = $from->endOfWeek(CarbonImmutable::SUNDAY)->startOfDay()->min($end);
            $weeks[] = ['start' => $from, 'end' => $to, 'days' => (int) $from->diffInDays($to) + 1];
        }

        return $weeks;
    }

    /**
     * Première semaine de la période.
     *
     * @return array{start: CarbonImmutable, end: CarbonImmutable, days: int}
     */
    public function first(CarbonImmutable $start, CarbonImmutable $end): array
    {
        return $this->split($start, $end)[0];
    }
}
