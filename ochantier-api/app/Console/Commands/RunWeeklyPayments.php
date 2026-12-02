<?php

namespace App\Console\Commands;

use App\Support\Promoter\WeeklyPayments;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Semaines payées d’avance (planifié chaque nuit) : pause des chantiers dont la semaine commencée n’est pas réglée,
 * arrêt de ceux dont le délai de grâce est écoulé.
 */
class RunWeeklyPayments extends Command
{
    protected $signature = 'ochantier:weekly-payments';

    protected $description = 'Met en pause les chantiers dont la semaine n’est pas réglée et arrête ceux dont le délai de grâce est écoulé';

    public function handle(WeeklyPayments $payments): int
    {
        $today = CarbonImmutable::today();
        $paused = $payments->pause($today);
        $stopped = $payments->stop($today);

        $this->info("{$paused} chantier(s) mis en pause, {$stopped} chantier(s) arrêté(s).");

        return self::SUCCESS;
    }
}
