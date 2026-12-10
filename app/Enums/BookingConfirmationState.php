<?php

namespace App\Enums;

enum BookingConfirmationState: string
{
    case AwaitingTechnician = 'awaiting_technician';
    case EscalatedToCompany = 'escalated_to_company';
    case Confirmed = 'confirmed';

    public function label(): string
    {
        return __('enums.booking_confirmation_state.'.$this->value);
    }
}
