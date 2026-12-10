<?php

namespace App\Console\Commands;

use App\Services\Orders\BookingConfirmationService;
use App\Services\Orders\TechnicianSlaService;
use Illuminate\Console\Command;

class DetectTechnicianDelaysCommand extends Command
{
    protected $signature = 'orders:detect-technician-delays';

    protected $description = 'Detect technician accept/arrival SLA breaches, notify stakeholders, and escalate overdue booking confirmations to the platform';

    public function handle(TechnicianSlaService $sla, BookingConfirmationService $bookingConfirmation): int
    {
        $result = $sla->detectAndNotify();
        $platformEscalations = $bookingConfirmation->escalateOverdueToPlatform();

        $this->info(sprintf(
            'Technician delay detection finished. Accept breaches: %d, arrival breaches: %d, platform escalations: %d',
            $result['accept'],
            $result['arrival'],
            $platformEscalations,
        ));

        return self::SUCCESS;
    }
}
