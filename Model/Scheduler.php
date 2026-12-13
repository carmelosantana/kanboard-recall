<?php
namespace Kanboard\Plugin\Recall\Model;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Day-based spacing for one card. Pure: the same card, grade and day always give the same result.
 * Ease is kept in thousandths (2500 = ×2.5) so every engine stores it as an integer.
 */
final class Scheduler
{
    public const GRADES = ['again', 'hard', 'good', 'easy'];
    public const START_EASE = 2500;
    private const FIRST = ['again'=>0, 'hard'=>1, 'good'=>3, 'easy'=>7];
    private const EASE_STEP = ['again'=>-200, 'hard'=>-150, 'good'=>0, 'easy'=>150];
    private const MIN_EASE = 1300;
    private const MAX_EASE = 3500;
    private const MAX_DAYS = 365;

    /** Next due day, interval, ease, review count and lapse count after $grade on $today. */
    public static function next(array $card, string $grade, string $today): array
    {
        $interval = (int) $card['interval_days'];
        $ease = (int) $card['ease'];
        $reps = (int) $card['reps'];
        $lapses = (int) $card['lapses'];
        $days = self::days($interval, $ease, $grade);
        if ($interval > 0 || $grade !== 'again') {
            // A brand-new or just-missed card keeps its ease on Again; any other grade moves it.
            $ease = max(self::MIN_EASE, min(self::MAX_EASE, $ease + self::EASE_STEP[$grade]));
        }
        // Every grade is a review and every Again a miss; neither count feeds the intervals.
        $reps++;
        $lapses += $grade === 'again' ? 1 : 0;
        return [
            'due_day'=>(new DateTimeImmutable($today))->modify('+'.$days.' days')->format('Y-m-d'),
            'interval_days'=>$days, 'ease'=>$ease, 'reps'=>$reps, 'lapses'=>$lapses,
        ];
    }

    /** Grade => interval in days, for the button labels. */
    public static function preview(array $card, string $today): array
    {
        $out = [];
        foreach (self::GRADES as $grade) {
            $out[$grade] = self::next($card, $grade, $today)['interval_days'];
        }
        return $out;
    }

    public static function label(int $days): string
    {
        return match (true) {
            $days <= 0 => t('Today'),
            $days === 1 => t('1 day'),
            $days < 28 && $days % 7 === 0 => $days === 7 ? t('1 week') : t('%d weeks', intdiv($days, 7)),
            $days < 30 => t('%d days', $days),
            // Past 11 months the label reads "1 year", so no button shows "12 months" beside "1 year".
            $days < 335 => ($m = (int) round($days / 30)) === 1 ? t('1 month') : t('%d months', $m),
            default => t('1 year'),
        };
    }

    private static function days(int $interval, int $ease, string $grade): int
    {
        if (!isset(self::FIRST[$grade])) {
            throw new InvalidArgumentException('Unknown grade');
        }
        if ($grade === 'again') {
            return 0;
        }
        if ($interval < 1) {
            return self::FIRST[$grade];
        }
        $factor = match ($grade) {
            'hard' => 1.2,
            'good' => $ease / 1000,
            'easy' => $ease / 1000 * 1.3,
        };
        return min(self::MAX_DAYS, max($interval + 1, (int) round($interval * $factor)));
    }
}
