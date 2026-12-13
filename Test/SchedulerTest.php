<?php
namespace Kanboard\Plugin\Recall\Test;

use Kanboard\Plugin\Recall\Model\Scheduler;
use PHPUnit\Framework\TestCase;

final class SchedulerTest extends TestCase
{
    private const NEW = ['interval_days'=>0, 'ease'=>2500, 'reps'=>0, 'lapses'=>0];

    private static function card(int $interval, int $ease = 2500, int $reps = 3, int $lapses = 0): array
    {
        return ['interval_days'=>$interval, 'ease'=>$ease, 'reps'=>$reps, 'lapses'=>$lapses];
    }

    public static function grades(): array
    {
        // card, grade, today => due_day, interval_days, ease, reps, lapses
        return [
            'new again counts a review and a miss' => [self::NEW, 'again', '2026-12-13', ['2026-12-13', 0, 2500, 1, 1]],
            'missed card again keeps its ease' => [self::card(0, 2300, 4, 1), 'again', '2026-12-13', ['2026-12-13', 0, 2300, 5, 2]],
            'new hard' => [self::NEW, 'hard', '2026-12-13', ['2026-12-14', 1, 2350, 1, 0]],
            'new good' => [self::NEW, 'good', '2026-12-13', ['2026-12-16', 3, 2500, 1, 0]],
            'new easy' => [self::NEW, 'easy', '2026-12-13', ['2026-12-20', 7, 2650, 1, 0]],
            'missed card good uses the first interval' => [self::card(0, 2300, 4, 1), 'good', '2026-12-13', ['2026-12-16', 3, 2300, 5, 1]],
            'review again lapses' => [self::card(10), 'again', '2026-12-13', ['2026-12-13', 0, 2300, 4, 1]],
            'review hard' => [self::card(10), 'hard', '2026-12-13', ['2026-12-25', 12, 2350, 4, 0]],
            'review good' => [self::card(10), 'good', '2026-12-13', ['2027-01-07', 25, 2500, 4, 0]],
            'review easy' => [self::card(10), 'easy', '2026-12-13', ['2027-01-15', 33, 2650, 4, 0]],
            'hard never shrinks' => [self::card(1), 'hard', '2026-12-13', ['2026-12-15', 2, 2350, 4, 0]],
            'good at the floor still grows' => [self::card(1, 1300), 'good', '2026-12-13', ['2026-12-15', 2, 1300, 4, 0]],
            'ease floor' => [self::card(5, 1400), 'again', '2026-12-13', ['2026-12-13', 0, 1300, 4, 1]],
            'ease ceiling' => [self::card(5, 3450), 'easy', '2026-12-13', ['2027-01-04', 22, 3500, 4, 0]],
            'cap at 365 days' => [self::card(300), 'easy', '2026-12-13', ['2027-12-13', 365, 2650, 4, 0]],
            'leap day' => [self::NEW, 'easy', '2028-02-25', ['2028-03-03', 7, 2650, 1, 0]],
            'year end' => [self::NEW, 'good', '2026-12-30', ['2027-01-02', 3, 2500, 1, 0]],
        ];
    }

    /** @dataProvider grades */
    #[\PHPUnit\Framework\Attributes\DataProvider('grades')]
    public function testNext(array $card, string $grade, string $today, array $expected): void
    {
        $next = Scheduler::next($card, $grade, $today);
        self::assertSame(
            ['due_day'=>$expected[0], 'interval_days'=>$expected[1], 'ease'=>$expected[2], 'reps'=>$expected[3], 'lapses'=>$expected[4]],
            $next
        );
    }

    public function testUnknownGradeIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Scheduler::next(self::NEW, 'perfect', '2026-12-13');
    }

    public function testPreviewLabelsEveryGrade(): void
    {
        self::assertSame(['again'=>0, 'hard'=>1, 'good'=>3, 'easy'=>7], Scheduler::preview(self::NEW, '2026-12-13'));
        self::assertSame(['again'=>0, 'hard'=>12, 'good'=>25, 'easy'=>33], Scheduler::preview(self::card(10), '2026-12-13'));
        self::assertSame(Scheduler::GRADES, array_keys(Scheduler::preview(self::NEW, '2026-12-13')));
    }

    public function testLabels(): void
    {
        self::assertSame('Today', Scheduler::label(0));
        self::assertSame('1 day', Scheduler::label(1));
        self::assertSame('3 days', Scheduler::label(3));
        self::assertSame('1 week', Scheduler::label(7));
        self::assertSame('2 weeks', Scheduler::label(14));
        self::assertSame('25 days', Scheduler::label(25));
        self::assertSame('2 months', Scheduler::label(60));
        self::assertSame('1 year', Scheduler::label(365));
    }

    public function testNoTwelveMonthLabelBesideOneYear(): void
    {
        self::assertSame('11 months', Scheduler::label(334));
        foreach ([335, 345, 350, 364, 365] as $days) {
            self::assertSame('1 year', Scheduler::label($days), (string) $days);
        }
        for ($days = 0; $days <= 365; $days++) {
            self::assertStringNotContainsString('12 months', Scheduler::label($days), (string) $days);
        }
        // A Hard grade can land in the last month before the cap.
        self::assertSame(348, Scheduler::preview(self::card(290), '2026-12-13')['hard']);
        self::assertSame('1 year', Scheduler::label(348));
    }

    public function testMissedCardComesBackBeforeARememberedOne(): void
    {
        $today = '2026-12-13';
        $missed = Scheduler::next(self::card(4), 'again', $today);
        foreach (['hard', 'good', 'easy'] as $grade) {
            foreach ([self::NEW, self::card(1), self::card(4)] as $card) {
                self::assertLessThan(Scheduler::next($card, $grade, $today)['due_day'], $missed['due_day'], $grade);
            }
        }
    }
}
