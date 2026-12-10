<?php

namespace App\Enums;

enum BookingConfirmedByRole: string
{
    case Technician = 'technician';
    case Company = 'company';
    case Platform = 'platform';

    public function label(): string
    {
        return __('enums.booking_confirmed_by_role.'.$this->value);
    }
}
