<?php

declare(strict_types=1);

namespace App\Tests\Unit\Presentation\Twig;

use App\Domain\Flight\Direction;
use App\Domain\Flight\OperationStatus;
use App\Presentation\Twig\FlightBoardExtension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every row of the approved table
 * (specs/001-flight-operation-status/spec.md 「状態の対応表」).
 */
final class OperationLabelTest extends TestCase
{
    /**
     * @return iterable<string, array{?OperationStatus, string, string}> status, departure label, arrival label
     */
    public static function labels(): iterable
    {
        $rows = [
            [OperationStatus::Cancelled, '欠航', '欠航'],
            [OperationStatus::Delayed, '遅れ', '遅れ'],
            [OperationStatus::WeatherCheck, '天候調査中', '天候調査中'],
            [OperationStatus::NewTime, '時刻変更', '時刻変更'],
            [OperationStatus::Indefinite, '時刻未定', '時刻未定'],
            [OperationStatus::PostponedTomorrow, '翌日に運航', '翌日に運航'],
            [OperationStatus::Diverted, '到着地変更', '到着地変更'],
            [OperationStatus::DestinationChanged, '到着地変更', '到着地変更'],
            [OperationStatus::BadWeather, '天候不良', '天候不良'],
            [OperationStatus::Adjusting, '機材繰り', '機材繰り'],
            [OperationStatus::LateArrival, '使用機の遅れ', '使用機の遅れ'],
            [OperationStatus::Maintenance, '使用機の整備', '使用機の整備'],
            [OperationStatus::ExtraFlight, '臨時便', '臨時便'],
            [OperationStatus::OnTime, '定刻', '定刻'],
            [OperationStatus::EstimatedDeparture, '出発前', '出発前'],
            [OperationStatus::EstimatedArrival, '到着前', '到着前'],
            [OperationStatus::CheckIn, '搭乗手続中', '出発地で搭乗手続中'],
            [OperationStatus::StopCheckIn, '搭乗手続中止中', '出発地で搭乗手続中止中'],
            [OperationStatus::CheckInClose, '搭乗手続終了', '出発地で搭乗手続終了'],
            [OperationStatus::NowBoarding, '搭乗中', '出発地で搭乗中'],
            [OperationStatus::FinalCall, '最終搭乗案内', '出発地で最終搭乗案内'],
            [OperationStatus::BoardingComplete, '搭乗終了', '出発地で搭乗終了'],
            [OperationStatus::LeftGate, 'ゲートを出発', '出発地のゲートを出発'],
            [OperationStatus::Takeoff, '離陸済み', '出発地を離陸'],
            [OperationStatus::InAir, '飛行中', '飛行中'],
            [OperationStatus::Departed, '出発済み', '出発地を出発'],
            [OperationStatus::Landed, '着陸済み', '着陸済み'],
            [OperationStatus::Arrived, '到着済み', '到着済み'],
            [OperationStatus::BaggageAvailable, '手荷物引渡中', '手荷物引渡中'],
            [OperationStatus::Other, 'その他', 'その他'],
            [OperationStatus::Unrecognised, '状況不明', '状況不明'],
        ];
        foreach ($rows as $row) {
            yield $row[0]->value => $row;
        }
        yield 'no status' => [null, '運航状況未確認', '運航状況未確認'];
    }

    #[DataProvider('labels')]
    public function testLabelsFollowTheApprovedTable(?OperationStatus $status, string $departure, string $arrival): void
    {
        $extension = new FlightBoardExtension();

        self::assertSame($departure, $extension->operationLabel($status, Direction::Departure));
        self::assertSame($arrival, $extension->operationLabel($status, Direction::Arrival));
    }

    public function testEveryStatusIsCovered(): void
    {
        $covered = array_map(static fn (array $row): ?OperationStatus => $row[0], array_values(iterator_to_array(self::labels())));

        foreach (OperationStatus::cases() as $status) {
            self::assertContains($status, $covered, $status->name);
        }
    }
}
