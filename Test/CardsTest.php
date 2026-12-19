<?php
namespace Kanboard\Plugin\Recall\Test;

use DateTimeImmutable;
use JsonRPC\Exception\AccessDeniedException;
use JsonRPC\Server;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Recall\Api\Procedure;
use Kanboard\Plugin\Recall\Model\Cards;
use Kanboard\Plugin\Recall\Plugin;
use KanboardTests\units\Base;

final class CardsTest extends Base
{
    private Cards $cards;
    private int $owner;
    private int $other;
    private int $project;
    private int $task;
    private string $today;
    private const CARD = ['front'=>' Why did the deploy hang? ', 'back'=>"The migration held a lock.\nRun it first.", 'deck'=>' Ops '];

    protected function setUp(): void
    {
        parent::setUp();
        $this->container['api'] = new class extends Server {
            public bool $global = false;
            public function getUsername(): string { return $this->global ? 'jsonrpc' : 'someone'; }
        };
        (new Plugin($this->container))->initialize();
        (new SchemaHandler($this->container))->loadSchema('Recall');
        $users = $this->container['userModel'];
        $this->owner = $users->create(['username'=>'owner', 'timezone'=>'America/New_York', 'role'=>Role::APP_USER]);
        $this->other = $users->create(['username'=>'other', 'role'=>Role::APP_USER]);
        $this->project = $this->container['projectModel']->create(['name'=>'Platform']);
        $this->container['projectUserRoleModel']->addUser($this->project, $this->owner, Role::PROJECT_MEMBER);
        $this->container['projectUserRoleModel']->addUser($this->project, $this->other, Role::PROJECT_MANAGER);
        $this->task = $this->container['taskCreationModel']->create(['project_id'=>$this->project, 'title'=>'Fix deploy hang']);
        $this->as($this->owner);
        $this->cards = $this->container['recallCards'];
        $this->today = $this->cards->today();
    }

    private function as(int $user): void
    {
        $this->container['userSession']->initialize($this->container['userModel']->getById($user));
    }

    private function key(): string
    {
        return bin2hex(random_bytes(16));
    }

    private function add(array $input = [], int $task = 0): int
    {
        return $this->cards->add($input + self::CARD, $this->key(), $task);
    }

    private function queueIds(?string $deck = null): array
    {
        return array_column($this->cards->queue($deck), 'id');
    }

    private function setDue(int $id, string $day): void
    {
        $this->container['db']->table('recall_cards')->eq('id', $id)->update(['due_day'=>$day]);
    }

    private function api(): Procedure
    {
        return new Procedure($this->container);
    }

    public function testCreateOnceTrimAndValidate(): void
    {
        $c = $this->cards;
        $key = $this->key();
        $id = $c->add(self::CARD, $key);
        self::assertGreaterThan(0, $id);
        self::assertSame($id, $c->add(self::CARD, $key), 'a repeated submit returns the first card');
        self::assertSame($id, $c->add(['front'=>'Other'] + self::CARD, $key));
        $card = $c->card($id);
        self::assertSame('Why did the deploy hang?', $card['front']);
        self::assertSame("The migration held a lock.\nRun it first.", $card['back']);
        self::assertSame('Ops', $card['deck']);
        self::assertSame($this->today, $card['due_day']);
        self::assertSame([0, 2500, 0, 0, 1], [$card['interval_days'], $card['ease'], $card['reps'], $card['lapses'], $card['revision']]);
        self::assertNull($card['task_id']);
        self::assertSame('General', $c->card($this->add(['deck'=>'  ']))['deck']);
        self::assertSame(0, $c->add(self::CARD, 'not-a-key'));
        self::assertSame(0, $c->add(self::CARD, strtoupper($this->key())));

        foreach ([
            ['front'=>"  \n "], ['back'=>''], ['front'=>str_repeat('é', 4001)], ['back'=>"bad\xC3"],
            ['deck'=>str_repeat('d', 61)], ['deck'=>"tab\tdeck"], ['front'=>"bell\x07"], ['back'=>['array']],
        ] as $bad) {
            $field = array_key_first($bad);
            self::assertArrayHasKey($field, $c->errors($bad + self::CARD), json_encode($bad, JSON_INVALID_UTF8_SUBSTITUTE));
            self::assertSame(0, $this->add($bad), $field);
        }
        self::assertSame([], $c->errors(['front'=>"Line\r\n\tindented", 'back'=>str_repeat('é', 4000), 'deck'=>'Ünïcode deck']));
        self::assertSame(2, (int) $this->container['db']->table('recall_cards')->count());
    }

    public function testBrowserLineBreaksCountOnceAndAreStoredAsNewlines(): void
    {
        // A textarea with maxlength 4000 counts a line break once but posts it as CRLF.
        $c = $this->cards;
        $back = str_repeat("abc\r\n", 999)."abcd";
        self::assertSame(4000, mb_strlen(str_replace("\r\n", "\n", $back)));
        self::assertSame([], $c->errors(['back'=>$back] + self::CARD));
        $id = $this->add(['back'=>$back, 'front'=>"Old\rMac line"]);
        $card = $c->card($id);
        self::assertSame(str_repeat("abc\n", 999).'abcd', $card['back']);
        self::assertSame("Old\nMac line", $card['front']);
        self::assertArrayHasKey('back', $c->errors(['back'=>$back.'e'] + self::CARD));

        $edit = ['front'=>"Two\r\nlines", 'back'=>"A\r\nB", 'deck'=>'Ops'];
        self::assertTrue($c->edit($id, 1, $edit));
        self::assertSame(["Two\nlines", "A\nB"], [$c->card($id)['front'], $c->card($id)['back']]);
        self::assertTrue($c->alreadySaved($id, 1, $edit), 'a replayed CRLF edit matches what was stored');
    }

    public function testEveryGradeIsAReviewAndEveryAgainAMiss(): void
    {
        $c = $this->cards;
        $id = $this->add();
        for ($revision = 1; $revision <= 3; $revision++) {
            self::assertTrue($c->grade($id, $revision, 'again'));
        }
        $card = $c->card($id);
        self::assertSame([3, 3, 0, 2500], [$card['reps'], $card['lapses'], $card['interval_days'], $card['ease']]);
        self::assertSame(3, $c->counts()['reviewed']);
        self::assertTrue($c->grade($id, 4, 'good'));
        self::assertTrue($c->grade($id, 5, 'again'));
        $card = $c->card($id);
        self::assertSame([5, 4, 0, 2300], [$card['reps'], $card['lapses'], $card['interval_days'], $card['ease']]);
        self::assertTrue($c->undo($id, 6));
        self::assertSame([4, 3], [$c->card($id)['reps'], $c->card($id)['lapses']]);
    }

    public function testNobodyElseCanSeeOrChangeACard(): void
    {
        $id = $this->add();
        $before = $this->cards->card($id);
        $admin = $this->container['userModel']->create(['username'=>'boss', 'role'=>Role::APP_ADMIN]);
        foreach ([$this->other, $admin] as $user) {
            $this->as($user);
            self::assertSame([], $this->cards->card($id));
            self::assertSame([], $this->cards->queue());
            self::assertSame([], $this->cards->cards()['cards']);
            self::assertSame([], $this->cards->decks());
            self::assertSame(0, $this->cards->counts()['due']);
            self::assertFalse($this->cards->grade($id, 1, 'easy'));
            self::assertFalse($this->cards->edit($id, 1, ['front'=>'Mine now'] + self::CARD));
            self::assertFalse($this->cards->undo($id, 1));
            self::assertFalse($this->cards->delete($id, 1));
            self::assertSame(0, $this->cards->forTask($this->task));
        }
        $this->as($this->owner);
        self::assertSame($before, $this->cards->card($id));
        session_set('user', []);
        self::assertSame(0, $this->cards->owner());
        self::assertSame([], $this->cards->card($id));
    }

    public function testMissedCardReturnsBeforeARememberedOne(): void
    {
        $c = $this->cards;
        [$a, $b, $d] = [$this->add(['front'=>'A']), $this->add(['front'=>'B']), $this->add(['front'=>'D'])];
        $late = $this->add(['front'=>'Overdue']);
        $this->setDue($late, '2001-01-01');
        self::assertSame([$late, $a, $b, $d], $this->queueIds());
        self::assertSame($late, $c->next()['id']);
        self::assertTrue($c->grade($a, 1, 'again'));
        self::assertTrue($c->grade($b, 1, 'good'));
        self::assertSame([$late, $d, $a], $this->queueIds(), 'the missed card waits behind today\'s other cards');
        self::assertSame(3, $c->counts()['due']);
        self::assertSame(2, $c->counts()['reviewed']);
        self::assertSame((new DateTimeImmutable($this->today))->modify('+3 days')->format('Y-m-d'), $c->counts()['next_day']);
        self::assertSame(['again'=>0, 'hard'=>1, 'good'=>3, 'easy'=>7], $c->card($a)['preview']);
        // Ties on day and queue number fall back to id.
        $this->container['db']->table('recall_cards')->in('id', [$d, $a])->update(['seq'=>1]);
        self::assertSame([$late, $a, $d], $this->queueIds());
    }

    public function testRepeatedOrStaleGradesChangeNothing(): void
    {
        $c = $this->cards;
        $id = $this->add();
        self::assertFalse($c->grade($id, 1, 'perfect'));
        self::assertTrue($c->grade($id, 1, 'good'));
        $after = $c->card($id);
        self::assertSame([2, 3, 1], [$after['revision'], $after['interval_days'], $after['reps']]);
        self::assertFalse($c->grade($id, 1, 'good'), 'a replayed form must not grade twice');
        self::assertFalse($c->grade($id, 1, 'easy'));
        self::assertSame($after, $c->card($id));
        self::assertTrue($c->alreadyGraded($id, 1, 'good'));
        self::assertFalse($c->alreadyGraded($id, 1, 'easy'));
        self::assertFalse($c->alreadyGraded($id, 2, 'good'));
        self::assertSame(1, (int) $this->container['db']->table('recall_reviews')->eq('card_id', $id)->count());
    }

    public function testUndoRestoresTheScheduleWhileTheGradeIsTheLastWrite(): void
    {
        $c = $this->cards;
        $id = $this->add();
        $this->add(['front'=>'Second']);
        $before = $c->card($id);
        self::assertSame([], $c->undoable($id));
        self::assertTrue($c->grade($id, 1, 'easy'));
        self::assertSame('easy', $c->undoable($id)['grade']);
        self::assertFalse($c->undo($id, 1), 'stale revision');
        self::assertTrue($c->undo($id, 2));
        $restored = $c->card($id);
        foreach (['due_day', 'interval_days', 'ease', 'reps', 'lapses', 'seq', 'front', 'back', 'deck'] as $field) {
            self::assertSame($before[$field], $restored[$field], $field);
        }
        self::assertSame(3, $restored['revision']);
        self::assertSame(0, (int) $this->container['db']->table('recall_reviews')->eq('card_id', $id)->count());
        self::assertSame($id, $c->next()['id'], 'the undone card is back in front');
        self::assertFalse($c->undo($id, 3));
        self::assertFalse($c->undo($id, 2));
        self::assertSame(0, $c->counts()['reviewed']);
        // An edit after a grade ends the undo window.
        self::assertTrue($c->grade($id, 3, 'hard'));
        self::assertTrue($c->edit($id, 4, ['front'=>'Edited'] + self::CARD));
        self::assertSame([], $c->undoable($id));
        self::assertFalse($c->undo($id, 5));
        self::assertSame(1, $c->card($id)['interval_days']);
    }

    public function testEditKeepsScheduleAndRejectsStaleForms(): void
    {
        $c = $this->cards;
        $id = $this->add();
        self::assertTrue($c->grade($id, 1, 'good'));
        $edit = ['front'=>'New question', 'back'=>'New answer', 'deck'=>'Platform'];
        self::assertFalse($c->edit($id, 1, $edit));
        self::assertFalse($c->edit($id, 2, ['front'=>''] + $edit));
        self::assertFalse($c->alreadySaved($id, 1, $edit));
        self::assertTrue($c->edit($id, 2, $edit));
        $card = $c->card($id);
        self::assertSame(['New question', 'New answer', 'Platform', 3, 3], [$card['front'], $card['back'], $card['deck'], $card['interval_days'], $card['revision']]);
        self::assertTrue($c->alreadySaved($id, 2, $edit));
        self::assertTrue($c->alreadySaved($id, 2, ['front'=>' New question '] + $edit));
        self::assertFalse($c->alreadySaved($id, 2, ['back'=>'Different'] + $edit));
        self::assertFalse($c->edit($id, 2, $edit), 'a replayed edit is not applied twice');
        self::assertSame(3, $c->card($id)['revision']);
    }

    public function testDeleteRemovesHistoryOnly(): void
    {
        $c = $this->cards;
        $id = $this->add([], $this->task);
        self::assertTrue($c->grade($id, 1, 'again'));
        self::assertFalse($c->delete($id, 1));
        self::assertTrue($c->delete($id, 2));
        self::assertSame([], $c->card($id));
        self::assertFalse($c->delete($id, 2));
        self::assertSame(0, (int) $this->container['db']->table('recall_reviews')->count());
        self::assertNotEmpty($this->container['taskFinderModel']->getById($this->task));
    }

    public function testDecksFilterTheQueue(): void
    {
        $c = $this->cards;
        $ops = $this->add(['deck'=>'Ops']);
        $sql = $this->add(['deck'=>'sql']);
        $sql2 = $this->add(['deck'=>'sql']);
        $this->add(['deck'=>'Ops']);
        self::assertTrue($c->grade($ops, 1, 'easy'));
        self::assertSame([
            ['deck'=>'Ops', 'due'=>1, 'total'=>2],
            ['deck'=>'sql', 'due'=>2, 'total'=>2],
        ], $c->decks());
        self::assertSame([$sql, $sql2], $this->queueIds('sql'));
        self::assertSame([], $this->queueIds('SQL'), 'deck names match exactly on every engine');
        self::assertSame(2, $c->counts('sql')['due']);
        self::assertSame(0, $c->counts('sql')['reviewed']);
        self::assertSame(1, $c->counts('Ops')['reviewed']);
        self::assertSame($sql, $c->next('sql')['id']);
        self::assertSame([], $c->next('Nope'));
    }

    public function testCardsListPagesNewestFirst(): void
    {
        $ids = [];
        for ($i = 0; $i < 52; $i++) {
            $ids[] = $this->add(['front'=>'Card '.$i], $i === 0 ? $this->task : 0);
        }
        $page = $this->cards->cards();
        self::assertCount(50, $page['cards']);
        self::assertSame(50, $page['next_offset']);
        self::assertSame(array_slice(array_reverse($ids), 0, 50), array_column($page['cards'], 'id'));
        $last = $this->cards->cards(50);
        self::assertSame([$ids[1], $ids[0]], array_column($last['cards'], 'id'));
        self::assertNull($last['next_offset']);
        self::assertSame(['id'=>$this->task, 'title'=>'Fix deploy hang'], $last['cards'][1]['task']);
        self::assertSame([$ids[0]], array_column($this->cards->cards(0, $this->task)['cards'], 'id'));
        self::assertSame(1, $this->cards->forTask($this->task));
        self::assertSame([], $this->cards->cards(-5)['cards']);
    }

    public function testTaskReferenceIsCheckedOnWriteAndRead(): void
    {
        $c = $this->cards;
        $hidden = $this->container['projectModel']->create(['name'=>'Payroll']);
        $secret = $this->container['taskCreationModel']->create(['project_id'=>$hidden, 'title'=>'Salary bands']);
        self::assertSame(['id'=>$this->task, 'title'=>'Fix deploy hang', 'project_id'=>$this->project], $c->task($this->task));
        self::assertSame([], $c->task($secret));
        self::assertSame([], $c->task(999999));
        self::assertNotNull($c->taskError($secret));
        self::assertNull($c->taskError($this->task));
        self::assertSame(0, $this->add([], $secret), 'cannot reference a task outside your projects');
        self::assertSame(0, $this->add([], 999999));
        $id = $this->add([], $this->task);
        self::assertSame($this->task, $c->card($id)['task_id']);
        self::assertSame(['id'=>$this->task, 'title'=>'Fix deploy hang'], $c->card($id)['task']);

        // Moving the task into a project the owner cannot see hides it from every reader.
        $this->container['taskProjectMoveModel']->moveToProject($this->task, $hidden);
        self::assertNull($c->card($id)['task']);
        self::assertNull($c->queue()[0]['task']);
        self::assertNull($c->cards()['cards'][0]['task']);
        self::assertSame(0, $c->forTask($this->task), 'the task panel cannot be reached either');
        self::assertNull($this->api()->getMyDueCards()[0]['task']);
        $this->container['taskProjectMoveModel']->moveToProject($this->task, $this->project);
        self::assertSame('Fix deploy hang', $c->card($id)['task']['title']);

        // Losing membership hides it too; the card text stays with its owner.
        $this->container['projectUserRoleModel']->removeUser($this->project, $this->owner);
        self::assertNull($c->card($id)['task']);
        self::assertSame('Why did the deploy hang?', $c->card($id)['front']);
        // Group membership counts like a direct role.
        $group = $this->container['groupModel']->create('Platform team');
        $this->container['groupMemberModel']->addUser($group, $this->owner);
        $this->container['projectGroupRoleModel']->addGroup($this->project, $group, Role::PROJECT_VIEWER);
        self::assertSame('Fix deploy hang', $c->card($id)['task']['title']);
    }

    public function testDeletingTaskOrProjectClearsTheReference(): void
    {
        $c = $this->cards;
        $id = $this->add([], $this->task);
        self::assertTrue($this->container['taskModel']->remove($this->task));
        self::assertNull($c->card($id)['task_id']);
        $task = $this->container['taskCreationModel']->create(['project_id'=>$this->project, 'title'=>'Second']);
        $other = $this->add([], $task);
        self::assertTrue($this->container['projectModel']->remove($this->project));
        self::assertNull($c->card($other)['task_id']);
        self::assertSame(2, count($c->queue()));
    }

    public function testRemovingTheOwnerRemovesTheirCards(): void
    {
        $id = $this->add();
        self::assertTrue($this->cards->grade($id, 1, 'again'));
        $this->as($this->other);
        $kept = $this->add();
        self::assertTrue($this->container['userModel']->remove($this->owner));
        self::assertSame(0, (int) $this->container['db']->table('recall_cards')->eq('user_id', $this->owner)->count());
        self::assertSame(0, (int) $this->container['db']->table('recall_reviews')->count());
        self::assertSame($kept, $this->cards->card($kept)['id']);
    }

    public function testDisabledOwnerSeesNothingButDataStays(): void
    {
        $id = $this->add();
        $this->container['userModel']->disable($this->owner);
        self::assertSame(0, $this->cards->owner());
        self::assertSame([], $this->cards->card($id));
        self::assertSame(0, $this->add());
        self::assertSame(1, (int) $this->container['db']->table('recall_cards')->count());
    }

    public function testTodayFollowsTheOwnersZone(): void
    {
        self::assertSame('2026-03-08', $this->cards->today(new DateTimeImmutable('2026-03-09T03:59:59Z')));
        self::assertSame('2026-03-09', $this->cards->today(new DateTimeImmutable('2026-03-09T04:00:00Z')));
    }

    public function testApiReadsTheSameQueue(): void
    {
        $first = $this->add([], $this->task);
        $second = $this->add(['deck'=>'Other', 'front'=>'<b>Q</b>']);
        $later = $this->add();
        self::assertTrue($this->cards->grade($later, 1, 'good'));
        $rows = $this->api()->getMyDueCards();
        self::assertSame([$first, $second], array_column($rows, 'id'));
        self::assertSame(['id', 'deck', 'front', 'back', 'due_day', 'interval_days', 'task'], array_keys($rows[0]));
        self::assertSame(['id'=>$this->task, 'title'=>'Fix deploy hang'], $rows[0]['task']);
        self::assertSame('<b>Q</b>', $rows[1]['front']);
        self::assertNull($rows[1]['task']);
        self::assertSame([$second], array_column($this->api()->getMyDueCards(0, 'Other'), 'id'));
        self::assertSame([$first, $second], array_column($this->api()->getMyDueCards(0, " \t "), 'id'), 'a blank deck is no filter');
        self::assertSame([$second], array_column($this->api()->getMyDueCards(1), 'id'));
        foreach ([[-1], ['1'], [1.5], [0, 7], [0, ['x']], [0, str_repeat('d', 61)]] as $args) {
            try {
                $this->api()->getMyDueCards(...$args);
                self::fail('accepted '.json_encode($args));
            } catch (AccessDeniedException) {
                self::assertTrue(true);
            }
        }
        $this->as($this->other);
        self::assertSame([], $this->api()->getMyDueCards());
    }

    public function testApiPagesFiftyAtATime(): void
    {
        for ($i = 0; $i < 51; $i++) {
            $this->add(['front'=>'Q'.$i]);
        }
        self::assertCount(50, $this->api()->getMyDueCards());
        self::assertCount(1, $this->api()->getMyDueCards(50));
        self::assertSame('Q50', $this->api()->getMyDueCards(50)[0]['front']);
    }

    public function testApiRefusesTheApplicationToken(): void
    {
        $this->add();
        $this->container['api']->global = true;
        $this->expectException(AccessDeniedException::class);
        $this->api()->getMyDueCards();
    }

    public function testApiRefusesInactiveAccounts(): void
    {
        $this->add();
        $this->container['userModel']->disable($this->owner);
        $this->expectException(AccessDeniedException::class);
        $this->api()->getMyDueCards();
    }

    public function testProcedureIsRegistered(): void
    {
        $this->assertTrue(method_exists(Procedure::class, 'getMyDueCards'));
        $json = json_decode((string) file_get_contents(__DIR__.'/../plugin.json'), true);
        self::assertSame($json['version'], (new Plugin($this->container))->getPluginVersion());
        self::assertSame(['Harbor', 'Switchboard', 'McpServer'], array_column($json['recommends'], 'plugin'));
        self::assertSame(['2.8.0', '1.4.0', '0.7.0'], array_column($json['recommends'], 'min_version'));
        self::assertSame([], $json['requires']);
    }
}
