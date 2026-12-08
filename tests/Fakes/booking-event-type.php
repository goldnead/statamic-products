<?php

namespace Goldnead\StatamicBooking\Models;

use Illuminate\Database\Eloquent\Model;

// Older dev installs include Booking but predate native event types.
if (! class_exists(EventType::class)) {
    class EventType extends Model
    {
        public function getTable(): string
        {
            return config('statamic-booking.table', 'bookings').'_event_types';
        }
    }
}
