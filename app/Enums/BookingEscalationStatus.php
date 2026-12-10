<?php

namespace App\Enums;

enum BookingEscalationStatus: string
{
    case None = 'none';
    case PendingCompany = 'pending_company';
    case Resolved = 'resolved';
    case EscalatedToPlatform = 'escalated_to_platform';

    public function label(): string
    {
        return __('enums.booking_escalation_status.'.$this->value);
    }
}
