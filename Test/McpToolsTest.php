<?php
namespace Kanboard\Plugin\Recall\Test;

require_once __DIR__.'/McpTestCase.php';

use DateTimeImmutable;
use Kanboard\Core\Security\Role;

final class McpToolsTest extends McpTestCase
{
    private const TABLES = ['recall_cards', 'recall_reviews', 'tasks'];
    private const LOCK = ['front' => 'Why did the deploy hang?', 'back' => "The migration held a lock.\nRun it first.", 'deck' => 'Ops'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->signIn('ann');
    }

    private function add(array $values = []): array
    {
        return $this->call('addCard', $values + self::LOCK)['item'];
    }

    private function card(int $id): array
    {
        return $this->call('getCard', ['card_id' => $id])['item'];
    }

    private function row(int $id): array
    {
        return $this->container['db']->table('recall_cards')->eq('id', $id)->findOne();
    }

    private function grade(array $card, string $grade): array
    {
        return $this->call('gradeCard', ['card_id' => $card['id'], 'revision' => $card['revision'], 'grade' => $grade])['item'];
    }

    /** A task in a project where ann is a member. */
    private function task(): int
    {
        $project = (int) $this->container['projectModel']->create(['name' => 'Platform']);
        $this->container['projectUserRoleModel']->addUser($project, $this->users['ann'], Role::PROJECT_MEMBER);
        $this->container['memoryCache']->flush();
        return (int) $this->container['taskCreationModel']->create(['project_id' => $project, 'title' => 'Fix deploy hang']);
    }

    /** Catches: a second card for a repeated request_key, a lost default, or a lost link to the task. */
    public function testAddReturnsTheCardOnce(): void
    {
        $task = $this->task();
        $today = $this->call('listDue')['today'];
        $card = $this->add(['task_id' => $task, 'request_key' => 'lock']);
        self::assertSame(['id' => $card['id']] + ['deck' => 'Ops', 'front' => self::LOCK['front'], 'back' => self::LOCK['back'],
            'due_day' => $today, 'interval_days' => 0, 'task' => ['id' => $task, 'title' => 'Fix deploy hang'], 'revision' => $card['revision'],
            'preview' => ['again' => 0, 'hard' => 1, 'good' => 3, 'easy' => 7]], $card);
        self::assertSame($card, $this->add(['request_key' => 'lock', 'front' => 'Again']));
        self::assertNotSame($card['id'], $this->add(['request_key' => 'other'])['id']);
        self::assertSame('General', $this->call('addCard', ['front' => 'Q', 'back' => 'A'])['item']['deck']);
        $this->signIn('ben');
        self::assertNotSame($card['id'], $this->add(['request_key' => 'lock'])['id'], 'the key is the caller\'s own');
    }

    /** Catches: an update that clears what was left out, or that takes any revision. */
    public function testUpdateMergesAndNeedsTheRevision(): void
    {
        $card = $this->add();
        $update = fn (int $revision, array $args) => $this->call('updateCard', $args + ['card_id' => $card['id'], 'revision' => $revision])['item'];
        $first = $card['revision'];
        $new = array_replace($card, ['front' => 'What hung?', 'revision' => $first + 1]);
        self::assertSame($new, $update($first, ['front' => 'What hung?']));
        self::assertSame($new, $update($first, ['front' => 'What hung?']), 'a repeated call');
        $before = $this->rows(...self::TABLES);
        foreach ([$first, $first + 2] as $revision) {
            self::assertInvalid(fn () => $update($revision, ['front' => 'Late']), 'changed since that revision');
        }
        self::assertSame($before, $this->rows(...self::TABLES));
        self::assertSame('General', $update($first + 1, ['deck' => ''])['deck']);
    }

    /** Catches: a validation message lost on the way, and cards stored past the limits. */
    public function testBadValuesAreRefusedWithTheReason(): void
    {
        $card = $this->add();
        $before = $this->rows(...self::TABLES);
        foreach (['front' => ' ', 'back' => str_repeat('x', 4001), 'deck' => "a\nb"] as $field => $bad) {
            self::assertInvalid(fn () => $this->add([$field => $bad]), $field.': ');
            self::assertInvalid(fn () => $this->call('updateCard', [$field => $bad, 'card_id' => $card['id'], 'revision' => $card['revision']]), $field.': ');
        }
        self::assertInvalid(fn () => $this->grade($card, 'perfect'), 'grade: Use again, hard, good or easy');
        self::assertInvalid(fn () => $this->call('listDue', ['deck' => str_repeat('x', 61)]), 'deck: ');
        self::assertSame($before, $this->rows(...self::TABLES));
    }

    /** Catches: a grade that schedules another day than the review page, counts twice, or takes any revision. */
    public function testGradesMoveTheCardOnce(): void
    {
        $today = new DateTimeImmutable($this->call('listDue')['today']);
        foreach (['again' => 0, 'hard' => 1, 'good' => 3, 'easy' => 7] as $grade => $days) {
            $card = $this->add();
            $graded = $this->grade($card, $grade);
            self::assertSame([$today->modify("+$days days")->format('Y-m-d'), $days, $card['revision'] + 1],
                [$graded['due_day'], $graded['interval_days'], $graded['revision']], $grade);
            self::assertSame($graded, $this->grade($card, $grade), 'a repeated call');
        }
        $counts = $this->call('listDue')['counts'];
        self::assertSame([1, 4, 4], [$counts['due'], $counts['reviewed'], $counts['total']]);
        $before = $this->rows(...self::TABLES);
        self::assertInvalid(fn () => $this->grade($card, 'hard'), 'changed since that revision');
        self::assertSame($before, $this->rows(...self::TABLES));
    }

    /** Catches: an undo that leaves part of the new schedule, or one that reverts an older grade over an edit. */
    public function testUndoGradeRestoresTheSchedule(): void
    {
        $card = $this->grade($this->add(), 'good');
        $before = $this->row($card['id']);
        $undo = fn (array $card) => $this->call('undoGrade', ['card_id' => $card['id'], 'revision' => $card['revision']])['item'];
        $graded = $this->grade($card, 'again');
        self::assertInvalid(fn () => $undo($card), 'Only the last grade');
        $undone = $undo($graded);
        self::assertEquals(array_replace($before, ['revision' => $undone['revision']]), $this->row($card['id']));
        self::assertInvalid(fn () => $undo($undone), 'Only the last grade');

        $graded = $this->grade($undone, 'easy');
        $this->call('updateCard', ['card_id' => $card['id'], 'revision' => $graded['revision'], 'front' => 'New']);
        self::assertInvalid(fn () => $undo($this->card($card['id'])), 'Only the last grade');
    }

    /** Catches: filters that match too much, and cards that are not due yet. */
    public function testDueAndListFilters(): void
    {
        $task = $this->task();
        $ops = $this->add(['task_id' => $task])['id'];
        $dns = $this->add(['deck' => 'DNS'])['id'];
        $later = $this->grade($this->add(), 'easy')['id'];
        $ids = fn (string $handler, array $args = []) => array_column($this->call($handler, $args)['items'], 'id');
        self::assertSame([$ops, $dns], $ids('listDue'));
        self::assertSame([[$dns], [$ops], [$ops, $dns], []], [$ids('listDue', ['deck' => 'DNS']), $ids('listDue', ['deck' => ' Ops ']),
            $ids('listDue', ['deck' => '']), $ids('listDue', ['deck' => 'ops'])]);
        self::assertSame([[$later, $dns, $ops], [$ops]], [$ids('listCards'), $ids('listCards', ['task_id' => $task])]);
        $due = $this->call('listDue', ['deck' => 'DNS']);
        self::assertSame(['account', 'today', 'counts', 'decks', 'items', 'next_offset'], array_keys($due));
        self::assertSame(['ann', 1, 1], [$due['account'], $due['counts']['due'], $due['counts']['total']]);
        self::assertSame([['deck' => 'DNS', 'due' => 1, 'total' => 1], ['deck' => 'Ops', 'due' => 1, 'total' => 2]], $due['decks']);
    }

    /** Catches: today taken from the server. Kiritimati is a day ahead of Niue at every moment. */
    public function testTodayFollowsTheCallersTimezone(): void
    {
        $this->signIn('ann', 'Pacific/Kiritimati');
        $ahead = $this->call('listDue')['today'];
        $card = $this->add();
        $this->signIn('ann', 'Pacific/Niue');
        self::assertGreaterThan($this->call('listDue')['today'], $ahead);
        self::assertSame([$ahead, []], [$this->card($card['id'])['due_day'], $this->call('listDue')['items']]);
    }

    /** Catches: a query without the owner, or an exception for administrators. */
    public function testCardsAreTheOwnersOnly(): void
    {
        $task = $this->task();
        $card = $this->grade($this->add(['task_id' => $task]), 'again');
        $before = $this->rows(...self::TABLES);
        $args = ['card_id' => $card['id'], 'revision' => $card['revision'], 'grade' => 'good', 'front' => 'Mine'];
        foreach (['ben', 'admin'] as $name) {
            $this->signIn($name);
            foreach ([$card['id'], 99999] as $id) {
                foreach (['getCard', 'updateCard', 'gradeCard', 'undoGrade'] as $handler) {
                    self::assertDenied(fn () => $this->call($handler, ['card_id' => $id] + $args), "$name $handler $id");
                }
            }
            $due = $this->call('listDue');
            self::assertSame([$name, 0, [], []], [$due['account'], $due['counts']['total'], $due['decks'], $due['items']]);
            self::assertSame(['account' => $name, 'items' => [], 'next_offset' => null], $this->call('listCards'));
        }
        self::assertSame($before, $this->rows(...self::TABLES));
    }

    /** Catches: the title of a task the caller cannot see, or a different answer for a hidden and a missing one. */
    public function testTasksOutOfSight(): void
    {
        $task = $this->task();
        $card = $this->add(['task_id' => $task]);
        $hidden = (int) $this->container['projectModel']->create(['name' => 'Payroll']);
        $this->container['db']->table('tasks')->eq('id', $task)->update(['project_id' => $hidden]);
        $this->container['memoryCache']->flush();
        self::assertNull($this->card($card['id'])['task']);
        self::assertNull($this->call('listCards')['items'][0]['task']);
        $before = $this->rows(...self::TABLES);
        foreach ([$task, 99999] as $id) {
            self::assertDenied(fn () => $this->call('listCards', ['task_id' => $id]));
            self::assertDenied(fn () => $this->add(['task_id' => $id]));
        }
        self::assertSame($before, $this->rows(...self::TABLES));
    }

    public function testListsArePagedBoundedAndWriteNothing(): void
    {
        foreach (range(1, 50) as $n) {
            $this->add(['front' => "Question $n", 'deck' => "Deck $n"]);
        }
        $long = $this->add(['back' => str_repeat('é', 301)])['id'];
        $before = $this->rows(...self::TABLES);
        self::assertPagesOf51(fn (array $args) => $this->call('listDue', $args));
        self::assertPagesOf51(fn (array $args) => $this->call('listCards', $args));
        $row = $this->call('listCards')['items'][0];
        self::assertSame([$long, 300, true], [$row['id'], mb_strlen($row['back']), $row['truncated']]);
        self::assertSame(301, mb_strlen($this->card($long)['back']));
        self::assertSame($before, $this->rows(...self::TABLES));
    }
}
