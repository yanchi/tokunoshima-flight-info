<?php

declare(strict_types=1);

namespace App\Domain\Flight;

/**
 * Status of one flight today, one case per status of the data source that has
 * its own wording (specs/001-flight-operation-status/spec.md 「状態の対応表」).
 * They are not merged into fewer groups, which would change what they mean.
 * A flight without a status has null, not a case of this enum.
 */
enum OperationStatus: string
{
    case Cancelled = 'cancelled';
    case Delayed = 'delayed';
    case WeatherCheck = 'weather_check';
    case NewTime = 'new_time';
    case Indefinite = 'indefinite';
    case PostponedTomorrow = 'postponed_tomorrow';
    case Diverted = 'diverted';
    case DestinationChanged = 'destination_changed';
    case BadWeather = 'bad_weather';
    case Adjusting = 'adjusting';
    case LateArrival = 'late_arrival';
    case Maintenance = 'maintenance';
    case ExtraFlight = 'extra_flight';
    case OnTime = 'on_time';
    case EstimatedDeparture = 'estimated_departure';
    case EstimatedArrival = 'estimated_arrival';
    case CheckIn = 'check_in';
    case StopCheckIn = 'stop_check_in';
    case CheckInClose = 'check_in_close';
    case NowBoarding = 'now_boarding';
    case FinalCall = 'final_call';
    case BoardingComplete = 'boarding_complete';
    case LeftGate = 'left_gate';
    case Takeoff = 'takeoff';
    case InAir = 'in_air';
    case Departed = 'departed';
    case Landed = 'landed';
    case Arrived = 'arrived';
    case BaggageAvailable = 'baggage_available';
    case Other = 'other';
    /** A value the source gave whose meaning this site cannot show. */
    case Unrecognised = 'unrecognised';
}
