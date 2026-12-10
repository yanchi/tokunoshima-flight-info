<?php

declare(strict_types=1);

namespace App\Presentation\Twig;

use App\Domain\Flight\AirportCode;
use App\Domain\Flight\Direction;
use App\Domain\Flight\FlightStatus;
use App\Domain\Flight\OperationStatus;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Labels of the board's route and status columns.
 */
final class FlightBoardExtension extends AbstractExtension
{
    /**
     * Airports of the routes to and from Tokunoshima, and where such a flight
     * may be diverted to nearby. Any other code is shown as it is.
     */
    private const AIRPORT_NAMES = [
        'TKN' => '徳之島',
        'KOJ' => '鹿児島',
        'ASJ' => '奄美大島',
        'OKE' => '沖永良部',
        'ITM' => '大阪伊丹',
        'KKX' => '喜界',
        'RNJ' => '与論',
        'OKA' => '那覇',
        'FUK' => '福岡',
    ];

    public function getFunctions(): array
    {
        return [
            new TwigFunction('airport_label', $this->airportLabel(...)),
            new TwigFunction('flight_status_label', $this->statusLabel(...)),
            new TwigFunction('flight_status_modifier', $this->statusModifier(...)),
            new TwigFunction('operation_status_label', $this->operationLabel(...)),
            new TwigFunction('operation_status_modifier', $this->operationModifier(...)),
        ];
    }

    public function airportLabel(?AirportCode $airport): string
    {
        if (null === $airport) {
            return '';
        }
        $name = self::AIRPORT_NAMES[$airport->value] ?? null;

        return null === $name ? $airport->value : \sprintf('%s(%s)', $name, $airport->value);
    }

    public function statusLabel(FlightStatus $status): string
    {
        return match ($status) {
            FlightStatus::Scheduled => '運航状況未確認',
            FlightStatus::OnTime => '定刻',
            FlightStatus::Delayed => '遅延',
            FlightStatus::Cancelled => '欠航',
            FlightStatus::Departed => '出発済み',
            FlightStatus::Arrived => '到着済み',
            FlightStatus::Unknown => '状況不明',
        };
    }

    /**
     * CSS modifier for the status badge.
     */
    public function statusModifier(FlightStatus $status): string
    {
        return 'status--'.$status->value;
    }

    /**
     * The approved wording, one per status of the source
     * (specs/001-flight-operation-status/spec.md 「状態の対応表」). On the
     * arrival board, a status of the origin airport says so.
     */
    public function operationLabel(?OperationStatus $status, Direction $direction): string
    {
        $atOrigin = Direction::Arrival === $direction;

        return match ($status) {
            null => $this->statusLabel(FlightStatus::Scheduled),
            OperationStatus::Cancelled => '欠航',
            OperationStatus::Delayed => '遅れ',
            OperationStatus::WeatherCheck => '天候調査中',
            OperationStatus::NewTime => '時刻変更',
            OperationStatus::Indefinite => '時刻未定',
            OperationStatus::PostponedTomorrow => '翌日に運航',
            // The source's Japanese labels of the two are the same.
            OperationStatus::Diverted, OperationStatus::DestinationChanged => '到着地変更',
            OperationStatus::BadWeather => '天候不良',
            OperationStatus::Adjusting => '機材繰り',
            OperationStatus::LateArrival => '使用機の遅れ',
            OperationStatus::Maintenance => '使用機の整備',
            OperationStatus::ExtraFlight => '臨時便',
            OperationStatus::OnTime => '定刻',
            OperationStatus::EstimatedDeparture => '出発前',
            OperationStatus::EstimatedArrival => '到着前',
            OperationStatus::CheckIn => $atOrigin ? '出発地で搭乗手続中' : '搭乗手続中',
            OperationStatus::StopCheckIn => $atOrigin ? '出発地で搭乗手続中止中' : '搭乗手続中止中',
            OperationStatus::CheckInClose => $atOrigin ? '出発地で搭乗手続終了' : '搭乗手続終了',
            OperationStatus::NowBoarding => $atOrigin ? '出発地で搭乗中' : '搭乗中',
            OperationStatus::FinalCall => $atOrigin ? '出発地で最終搭乗案内' : '最終搭乗案内',
            OperationStatus::BoardingComplete => $atOrigin ? '出発地で搭乗終了' : '搭乗終了',
            OperationStatus::LeftGate => $atOrigin ? '出発地のゲートを出発' : 'ゲートを出発',
            OperationStatus::Takeoff => $atOrigin ? '出発地を離陸' : '離陸済み',
            OperationStatus::InAir => '飛行中',
            OperationStatus::Departed => $atOrigin ? '出発地を出発' : '出発済み',
            OperationStatus::Landed => '着陸済み',
            OperationStatus::Arrived => '到着済み',
            OperationStatus::BaggageAvailable => '手荷物引渡中',
            OperationStatus::Other => 'その他',
            OperationStatus::Unrecognised => '状況不明',
        };
    }

    public function operationModifier(?OperationStatus $status): string
    {
        return null === $status ? $this->statusModifier(FlightStatus::Scheduled) : 'status--'.$status->value;
    }
}
