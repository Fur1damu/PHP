<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Worktime\Calendar;
use Worktime\Http;
use Worktime\Problem;

final class CalendarTest extends TestCase
{
    public static function dstDays(): array
    {
        return [
            ['2026-03-29T00:00', '2026-03-30T00:00', 23],
            ['2026-10-25T00:00', '2026-10-26T00:00', 25],
        ];
    }

    #[DataProvider('dstDays')]
    public function testLocalDayLength(string $start, string $finish, int $hours): void
    {
        $calendar = new Calendar('Europe/Berlin');
        self::assertSame($hours * 3600, $calendar->local($finish) - $calendar->local($start));
    }

    public function testAmbiguousTimeRequiresOffset(): void
    {
        $calendar = new Calendar('Europe/Berlin');
        self::assertSame(3600, $calendar->local('2026-10-25T02:30', '+01:00') - $calendar->local('2026-10-25T02:30', '+02:00'));
        $this->expectException(Problem::class);
        $calendar->local('2026-10-25T02:30');
    }

    public function testNonexistentTimeIsRejected(): void
    {
        $this->expectException(Problem::class);
        (new Calendar('Europe/Berlin'))->local('2026-03-29T02:30');
    }

    public function testMonthSplitAndDuration(): void
    {
        $calendar = new Calendar('Asia/Tokyo');
        $parts = iterator_to_array($calendar->split($calendar->local('2026-01-31T23:30'), $calendar->local('2026-02-01T00:30')));
        self::assertSame(['2026-01-01', '2026-02-01'], array_keys($parts));
        self::assertSame([1800, 1800], array_values(array_map(static fn ($part) => $part[1] - $part[0], $parts)));
        self::assertSame('25:01:01', Calendar::duration(90061));
    }

    public function testRouteSecurityDeclarations(): void
    {
        foreach (Http::ROUTES as $method => $routes) {
            foreach ($routes as $path => [$roles, $csrf, $format]) {
                self::assertSame($method === 'POST', $csrf, $path);
                self::assertSame($path === '/login', $roles === 'public', $path);
                self::assertContains($format, ['html', 'json', 'xlsx'], $path);
            }
        }
        self::assertSame([['employee'], true, 'json', 'timerWrite'], Http::ROUTES['POST']['/timer']);
        self::assertSame(['manager'], Http::ROUTES['GET']['/report.xlsx'][0]);
    }
}
