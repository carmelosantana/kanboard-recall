<?php
namespace Kanboard\Plugin\Recall\Test;

use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Controller\PageNotFoundException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Recall\Controller\RecallController;
use Kanboard\Plugin\Recall\Model\Cards;
use Kanboard\Plugin\Recall\Plugin;
use KanboardTests\units\Base;

final class ControllerTest extends Base
{
    private Cards $cards;
    private int $owner;
    private int $other;
    private int $project;
    private int $task;
    private int $id;
    private const CARD = ['front'=>'What locks the table?', 'back'=>'ALTER without ALGORITHM=INPLACE', 'deck'=>'Databases'];

    protected function setUp(): void
    {
        parent::setUp();
        (new Plugin($this->container))->initialize();
        (new SchemaHandler($this->container))->loadSchema('Recall');
        $users = $this->container['userModel'];
        $this->owner = $users->create(['username'=>'owner', 'timezone'=>'America/New_York', 'role'=>Role::APP_USER]);
        $this->other = $users->create(['username'=>'other', 'role'=>Role::APP_USER]);
        $this->project = $this->container['projectModel']->create(['name'=>'Platform']);
        $this->container['projectUserRoleModel']->addUser($this->project, $this->owner, Role::PROJECT_MEMBER);
        $this->task = $this->container['taskCreationModel']->create(['project_id'=>$this->project, 'title'=>'Speed up migrations']);
        $this->as($this->owner);
        $this->cards = $this->container['recallCards'];
        $this->id = $this->cards->add(self::CARD, bin2hex(random_bytes(16)));
    }

    private function as(int $user): void
    {
        $this->container['userSession']->initialize($this->container['userModel']->getById($user));
    }

    /** Runs one action and returns [body, redirect query or null]. PHP warnings fail the test. */
    private function call(string $action, array $query = [], ?array $post = null, bool $csrf = true): array
    {
        if ($post !== null && $csrf) {
            $post['csrf_token'] = $this->container['token']->getCSRFToken();
        }
        $this->container['request'] = new Request($this->container, [
            'REQUEST_METHOD' => $post === null ? 'GET' : 'POST',
            'SCRIPT_NAME' => '/index.php', 'PHP_SELF' => '/index.php',
        ], $query + ['plugin'=>'Recall'], $post ?? []);
        $this->container['response'] = $response = new class ($this->container) extends Response {
            public string $body = '';
            public ?string $location = null;
            public function withBody($body) { $this->body = $body; return parent::withBody($body); }
            public function withHeader($header, $value)
            {
                if ($header === 'Location') {
                    $this->location = $value;
                }
                return parent::withHeader($header, $value);
            }
            public function send() {}
        };
        set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
            if ($level & (E_DEPRECATED | E_USER_DEPRECATED)) {
                return true;
            }
            throw new \ErrorException($message, 0, $level, $file, $line);
        });
        try {
            (new RecallController($this->container))->$action();
        } finally {
            restore_error_handler();
        }
        $target = null;
        if ($response->location !== null) {
            parse_str((string) parse_url(html_entity_decode($response->location), PHP_URL_QUERY), $target);
        }
        return [$response->body, $target];
    }

    private function post(array $form): array
    {
        return $this->call('update', [], $form);
    }

    private function flash(string $type): string
    {
        return $this->container['flash']->getMessage($type);
    }

    private static function assertLabelsMatchControls(string $body): void
    {
        preg_match_all('~<label[^>]* for="([^"]+)"~', $body, $labels);
        self::assertNotEmpty($labels[1]);
        foreach ($labels[1] as $for) {
            self::assertMatchesRegularExpression('~<(input|textarea|select)[^>]* id="'.preg_quote($for, '~').'"~', $body, $for);
        }
    }

    public function testReviewShowsTheQuestionThenTheGradesWithIntervals(): void
    {
        $this->cards->add(['front'=>'<script>alert(1)</script>', 'back'=>'<img src=x onerror=alert(2)>', 'deck'=>'<b>Deck</b>'], bin2hex(random_bytes(16)));
        $this->cards->grade($this->id, 1, 'again');
        [$body] = $this->call('index');
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $body);
        self::assertStringContainsString('&lt;img src=x onerror=alert(2)&gt;', $body);
        self::assertStringContainsString('&lt;b&gt;Deck&lt;/b&gt;', $body);
        self::assertStringNotContainsString('<script>alert', $body);
        self::assertStringNotContainsString('<b>Deck', $body);
        self::assertMatchesRegularExpression('~<details class="recall-reveal">\s*<summary[^>]*>.*Show answer~s', $body);
        foreach (['again'=>'Today', 'hard'=>'1 day', 'good'=>'3 days', 'easy'=>'1 week'] as $grade=>$label) {
            self::assertMatchesRegularExpression('~<button[^>]*name="grade" value="'.$grade.'"[^>]*>.*?'.$label.'~s', $body);
        }
        self::assertStringContainsString('name="csrf_token"', $body);
        self::assertStringContainsString('2 due', $body);
        self::assertStringContainsString('1 reviewed today', $body);
        self::assertStringNotContainsString('<details class="recall-add" open', $body);
        self::assertLabelsMatchControls($body);
    }

    public function testEmptyStateOpensAddCard(): void
    {
        $this->as($this->other);
        [$body] = $this->call('index');
        self::assertStringContainsString('<details class="recall-add" open', $body);
        self::assertStringNotContainsString('recall-reveal', $body);
        $this->as($this->owner);
        $this->cards->grade($this->id, 1, 'good');
        [$body] = $this->call('index');
        self::assertStringContainsString('All caught up', $body);
        self::assertStringNotContainsString('<details class="recall-add" open', $body);
    }

    public function testAddOnceFromTheReviewPage(): void
    {
        $form = ['intent'=>'add', 'key'=>bin2hex(random_bytes(16)), 'front'=>'Q2', 'back'=>'A2', 'deck'=>'Ops', 'filter'=>'Ops'];
        [$body, $target] = $this->post($form);
        self::assertSame('', $body);
        self::assertSame(['controller'=>'RecallController', 'action'=>'index', 'plugin'=>'Recall', 'deck'=>'Ops'], $target);
        self::assertSame('Card saved. It is due today.', $this->flash('success'));
        [, $target] = $this->post($form);
        self::assertSame('Ops', $target['deck']);
        self::assertSame(2, $this->cards->counts()['total']);
    }

    public function testRejectedAddKeepsWhatWasTyped(): void
    {
        $key = bin2hex(random_bytes(16));
        [$body, $target] = $this->post(['intent'=>'add', 'key'=>$key, 'front'=>'  ', 'back'=>'Kept <answer>', 'deck'=>'Ops']);
        self::assertNull($target);
        self::assertStringContainsString('<details class="recall-add" open', $body);
        self::assertStringContainsString('Kept &lt;answer&gt;', $body);
        self::assertStringContainsString('value="'.$key.'"', $body);
        self::assertStringContainsString('Write a question.', $body);
        self::assertMatchesRegularExpression('~name="front"[^>]*aria-invalid="true"~', $body);
        self::assertSame(1, $this->cards->counts()['total']);
        self::assertLabelsMatchControls($body);
    }

    public function testGradeThenUndoFromTheBanner(): void
    {
        [$body, $target] = $this->post(['intent'=>'grade', 'id'=>(string) $this->id, 'revision'=>'1', 'grade'=>'good', 'filter'=>'Databases']);
        self::assertSame('', $body);
        self::assertSame(['controller'=>'RecallController', 'action'=>'index', 'plugin'=>'Recall', 'deck'=>'Databases', 'graded'=>(string) $this->id], $target);
        self::assertSame(3, $this->cards->card($this->id)['interval_days']);
        [$page] = $this->call('index', ['deck'=>'Databases', 'graded'=>(string) $this->id]);
        self::assertMatchesRegularExpression('~class="recall-undo[^"]*" role="status">.*Good.*3 days.*name="revision" value="2".*name="intent" value="undo"~s', $page);
        self::assertStringNotContainsString('recall-undo', $this->call('index')[0]);
        [, $target] = $this->post(['intent'=>'undo', 'id'=>(string) $this->id, 'revision'=>'2', 'filter'=>'Databases']);
        self::assertSame(['controller'=>'RecallController', 'action'=>'index', 'plugin'=>'Recall', 'deck'=>'Databases'], $target);
        self::assertSame('Undone. The card is back in your queue.', $this->flash('success'));
        self::assertSame(0, $this->cards->card($this->id)['interval_days']);
        self::assertStringNotContainsString('recall-undo', $this->call('index', ['graded'=>(string) $this->id])[0]);
    }

    public function testReplayedGradeIsANeutralSuccess(): void
    {
        $grade = ['intent'=>'grade', 'id'=>(string) $this->id, 'revision'=>'1', 'grade'=>'hard'];
        $this->post($grade);
        $this->flash('success');
        [, $target] = $this->post($grade);
        self::assertSame((string) $this->id, $target['graded']);
        self::assertSame('Already graded. Nothing was saved twice.', $this->flash('success'));
        self::assertSame('', $this->flash('failure'));
        [, $target] = $this->post(['grade'=>'easy'] + $grade);
        self::assertArrayNotHasKey('graded', $target);
        self::assertSame('This card changed in another tab. Review the refreshed queue.', $this->flash('failure'));
        self::assertSame(1, (int) $this->container['db']->table('recall_reviews')->count());
        self::assertSame(1, $this->cards->card($this->id)['interval_days']);
    }

    public function testEditSavesAndAStaleEditKeepsTheDraft(): void
    {
        $edit = ['intent'=>'edit', 'id'=>(string) $this->id, 'revision'=>'1', 'front'=>'New Q', 'back'=>'New A', 'deck'=>'Ops'];
        [, $target] = $this->post($edit);
        self::assertSame(['controller'=>'RecallController', 'action'=>'index', 'plugin'=>'Recall', 'card'=>(string) $this->id], $target);
        self::assertSame('Card saved.', $this->flash('success'));
        [$body] = $this->post($edit);
        self::assertSame('', $body);
        self::assertSame('Those changes were already saved.', $this->flash('success'));
        [$body, $target] = $this->post(['front'=>'Typed <again>'] + $edit);
        self::assertNull($target);
        self::assertStringContainsString('changed since the page opened', $body);
        self::assertStringContainsString('Typed &lt;again&gt;', $body);
        self::assertMatchesRegularExpression('~name="revision" value="2"~', $body);
        self::assertSame('New Q', $this->cards->card($this->id)['front']);
        [$body] = $this->post(['revision'=>'2', 'back'=>''] + $edit);
        self::assertStringContainsString('Write the answer.', $body);
        self::assertStringContainsString('New Q', $body);
        self::assertLabelsMatchControls($body);
    }

    public function testDeleteNeedsTheCurrentRevision(): void
    {
        [, $target] = $this->post(['intent'=>'delete', 'id'=>(string) $this->id, 'revision'=>'9']);
        self::assertSame((string) $this->id, $target['card']);
        self::assertNotSame('', $this->flash('failure'));
        [, $target] = $this->post(['intent'=>'delete', 'id'=>(string) $this->id, 'revision'=>'1']);
        self::assertSame(['controller'=>'RecallController', 'action'=>'index', 'plugin'=>'Recall', 'view'=>'cards'], $target);
        self::assertSame('Card deleted.', $this->flash('success'));
        self::assertSame([], $this->cards->card($this->id));
        [, $target] = $this->post(['intent'=>'delete', 'id'=>(string) $this->id, 'revision'=>'1']);
        self::assertSame('cards', $target['view']);
    }

    public function testCardPageAndList(): void
    {
        $linked = $this->cards->add(['front'=>'From the task'] + self::CARD, bin2hex(random_bytes(16)), $this->task);
        [$body] = $this->call('index', ['card'=>(string) $linked]);
        self::assertStringContainsString('Speed up migrations', $body);
        self::assertStringContainsString('Delete permanently', $body);
        self::assertLabelsMatchControls($body);
        [$list] = $this->call('index', ['view'=>'cards']);
        self::assertStringContainsString('From the task', $list);
        self::assertStringContainsString('What locks the table?', $list);
        [$list] = $this->call('index', ['view'=>'cards', 'task'=>(string) $this->task]);
        self::assertStringContainsString('From the task', $list);
        self::assertStringNotContainsString('What locks the table?', $list);
        $this->container['projectUserRoleModel']->removeUser($this->project, $this->owner);
        [$body] = $this->call('index', ['card'=>(string) $linked]);
        self::assertStringNotContainsString('Speed up migrations', $body);
        self::assertStringContainsString('Linked task unavailable', $body);
    }

    public function testCardPageCountsEveryGradeAndEveryMiss(): void
    {
        $this->post(['intent'=>'grade', 'id'=>(string) $this->id, 'revision'=>'1', 'grade'=>'again']);
        [$body] = $this->call('index', ['card'=>(string) $this->id]);
        self::assertStringContainsString('1 reviews, 1 missed', $body);
        self::assertStringContainsString('1 reviewed today', $this->call('index')[0]);
    }

    public function testBlankDeckIsNoFilter(): void
    {
        $this->cards->add(['deck'=>'Ops', 'front'=>'Other deck'] + self::CARD, bin2hex(random_bytes(16)));
        [$body] = $this->call('index', ['deck'=>'   ']);
        self::assertStringContainsString('2 due', $body);
        self::assertMatchesRegularExpression('~<a [^>]*aria-current="page">All~', $body);
        [, $target] = $this->post(['intent'=>'grade', 'id'=>(string) $this->id, 'revision'=>'1', 'grade'=>'good', 'filter'=>'  ']);
        self::assertSame(['controller'=>'RecallController', 'action'=>'index', 'plugin'=>'Recall', 'graded'=>(string) $this->id], $target);
    }

    public function testAllChipCountsEveryDueCardBeyondTheShownDecks(): void
    {
        for ($i = 0; $i < 100; $i++) {
            $this->cards->add(['deck'=>sprintf('D%03d', $i)] + self::CARD, bin2hex(random_bytes(16)));
        }
        self::assertCount(100, $this->cards->decks());
        self::assertSame(101, $this->cards->counts()['due']);
        [$body] = $this->call('index');
        self::assertMatchesRegularExpression('~aria-current="page">All <span class="recall-count">101</span>~', $body);
        [$body] = $this->call('index', ['deck'=>'D000']);
        self::assertMatchesRegularExpression('~>All <span class="recall-count">101</span>~', $body);
    }

    public function testTaskPanelAddsAndReturnsToTheTask(): void
    {
        $form = ['intent'=>'add', 'key'=>bin2hex(random_bytes(16)), 'task'=>(string) $this->task, 'from'=>'task'] + self::CARD;
        [, $target] = $this->post($form);
        self::assertSame(['controller'=>'TaskViewController', 'action'=>'show', 'project_id'=>(string) $this->project, 'task_id'=>(string) $this->task], $target);
        self::assertSame('Card saved to Recall. It is due today.', $this->flash('success'));
        self::assertSame(1, $this->cards->forTask($this->task));
        // A rejected card from the task comes back on Recall's page, still tied to the task.
        [$body, $target] = $this->post(['key'=>bin2hex(random_bytes(16)), 'back'=>''] + $form);
        self::assertNull($target);
        self::assertStringContainsString('Speed up migrations', $body);
        self::assertMatchesRegularExpression('~name="task" value="'.$this->task.'"~', $body);
        self::assertStringContainsString('Write the answer.', $body);
        // A task the author cannot view is refused without naming it.
        $hidden = $this->container['projectModel']->create(['name'=>'Payroll']);
        $secret = $this->container['taskCreationModel']->create(['project_id'=>$hidden, 'title'=>'Salary bands']);
        [$body, $target] = $this->post(['key'=>bin2hex(random_bytes(16)), 'task'=>(string) $secret] + $form);
        self::assertNull($target);
        self::assertStringNotContainsString('Salary bands', $body);
        self::assertStringContainsString('That task is not available to you.', $body);
        self::assertSame(2, $this->cards->counts()['total']);
    }

    public function testTaskPanelTemplate(): void
    {
        $task = $this->container['taskFinderModel']->getDetails($this->task);
        $project = $this->container['projectModel']->getById($this->project);
        $html = $this->container['template']->render('Recall:recall/task', ['task'=>$task, 'project'=>$project]);
        self::assertStringContainsString('What did this task teach you?', $html);
        self::assertStringContainsString('<details class="recall-panel">', $html);
        self::assertStringContainsString('name="task" value="'.$this->task.'"', $html);
        self::assertStringContainsString('name="csrf_token"', $html);
        self::assertLabelsMatchControls($html);
        $this->container['taskStatusModel']->close($this->task);
        $this->cards->add(self::CARD, bin2hex(random_bytes(16)), $this->task);
        $task = $this->container['taskFinderModel']->getDetails($this->task);
        $html = $this->container['template']->render('Recall:recall/task', ['task'=>$task, 'project'=>$project]);
        self::assertStringContainsString('<details class="recall-panel" open>', $html);
        self::assertStringContainsString('1 card from this task', $html);
        $this->as($this->other);
        self::assertStringNotContainsString('card from this task', $this->container['template']->render('Recall:recall/task', ['task'=>$task, 'project'=>$project]));
    }

    public function testStateChangesNeedPostCsrfAndOwnership(): void
    {
        foreach ([fn () => $this->call('update'), fn () => $this->call('update', [], ['intent'=>'grade', 'id'=>(string) $this->id, 'revision'=>'1', 'grade'=>'easy'], false),
                  fn () => $this->post(['intent'=>'grade', 'id'=>(string) $this->id, 'revision'=>'1', 'grade'=>['easy']])] as $request) {
            try {
                $request();
                self::fail('accepted');
            } catch (AccessForbiddenException) {
                self::assertSame(1, $this->cards->card($this->id)['revision']);
            }
        }
        $this->as($this->other);
        [, $target] = $this->post(['intent'=>'grade', 'id'=>(string) $this->id, 'revision'=>'1', 'grade'=>'easy']);
        self::assertArrayNotHasKey('graded', $target);
        [, $target] = $this->post(['intent'=>'delete', 'id'=>(string) $this->id, 'revision'=>'1']);
        self::assertArrayNotHasKey('card', $target, 'never point a stranger at the card');
        $this->expectException(PageNotFoundException::class);
        try {
            $this->call('index', ['card'=>(string) $this->id]);
        } finally {
            $this->as($this->owner);
            self::assertSame(1, $this->cards->card($this->id)['revision']);
        }
    }

    public function testGuestsAreRefused(): void
    {
        session_set('user', []);
        $this->expectException(AccessForbiddenException::class);
        $this->call('index');
    }
}
