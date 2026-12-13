<?php
namespace Kanboard\Plugin\Recall\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Controller\PageNotFoundException;
use Kanboard\Plugin\Recall\Model\Scheduler;

final class RecallController extends BaseController
{
    private const FIELDS = ['front', 'back', 'deck'];

    public function index(): void
    {
        $cards = $this->recallCards;
        if (!$cards->owner()) {
            throw new AccessForbiddenException();
        }
        $id = $this->request->getIntegerParam('card');
        if ($id) {
            $card = $cards->card($id);
            if (!$card) {
                throw new PageNotFoundException();
            }
            $this->cardPage($card);
            return;
        }
        if ($this->request->getStringParam('view') === 'cards') {
            $this->listPage();
            return;
        }
        $this->reviewPage();
    }

    public function update(): void
    {
        $cards = $this->recallCards;
        if (!$this->request->isPost() || !$cards->owner()) {
            throw new AccessForbiddenException();
        }
        $this->checkCSRFForm();
        $data = $this->request->getRawFormValues();
        foreach ($data as $value) {
            if (!is_string($value)) {
                throw new AccessForbiddenException();
            }
        }
        $id = (int) filter_var($data['id'] ?? '', FILTER_VALIDATE_INT);
        $revision = (int) filter_var($data['revision'] ?? '', FILTER_VALIDATE_INT);
        match ($data['intent'] ?? '') {
            'add' => $this->add($data),
            'grade' => $this->grade($id, $revision, $data['grade'] ?? '', $this->filter($data)),
            'undo' => $this->undo($id, $revision, $this->filter($data)),
            'edit' => $this->edit($id, $revision, $data),
            'delete' => $this->remove($id, $revision),
            default => $this->changed(),
        };
    }

    private function add(array $data): void
    {
        $cards = $this->recallCards;
        $key = $data['key'] ?? '';
        $taskId = (int) filter_var($data['task'] ?? '', FILTER_VALIDATE_INT);
        $fromTask = ($data['from'] ?? '') === 'task' && $taskId > 0;
        $task = $taskId > 0 ? $cards->task($taskId) : [];
        if ((!$taskId || $task) && $cards->add($data, $key, $taskId)) {
            if ($fromTask) {
                $this->flash->success(t('Card saved to Recall. It is due today.'));
                $this->response->redirect($this->helper->url->to('TaskViewController', 'show', [
                    'project_id'=>$task['project_id'], 'task_id'=>$task['id'],
                ]));
                return;
            }
            $this->flash->success(t('Card saved. It is due today.'));
            $this->toReview($this->filter($data));
            return;
        }
        $draft = $this->draft($data);
        if (preg_match('/^[a-f0-9]{32}$/D', $key)) {
            $draft['key'] = $key;
        }
        $errors = $cards->errors($data);
        if ($taskId && !$task) {
            $errors['task'] = $cards->taskError($taskId);
        }
        $this->reviewPage([
            'addDraft'=>$draft, 'addErrors'=>$errors ?: ['form'=>t('The card could not be saved. Try again.')],
            'addTask'=>$task ? ['id'=>$task['id'], 'title'=>$task['title']] : [], 'addFrom'=>$task && $fromTask ? 'task' : '',
        ], $this->filter($data));
    }

    private function grade(int $id, int $revision, string $grade, ?string $deck): void
    {
        $cards = $this->recallCards;
        if ($cards->grade($id, $revision, $grade)) {
            $this->toReview($deck, ['graded'=>$id]);
            return;
        }
        if ($cards->alreadyGraded($id, $revision, $grade)) {
            $this->flash->success(t('Already graded. Nothing was saved twice.'));
            $this->toReview($deck, ['graded'=>$id]);
            return;
        }
        $this->flash->failure(t('This card changed in another tab. Review the refreshed queue.'));
        $this->toReview($deck);
    }

    private function undo(int $id, int $revision, ?string $deck): void
    {
        if ($this->recallCards->undo($id, $revision)) {
            $this->flash->success(t('Undone. The card is back in your queue.'));
        } else {
            $this->flash->failure(t('This card changed in another tab. Review the refreshed queue.'));
        }
        $this->toReview($deck);
    }

    private function edit(int $id, int $revision, array $data): void
    {
        $cards = $this->recallCards;
        if ($cards->edit($id, $revision, $data)) {
            $this->flash->success(t('Card saved.'));
            $this->toCard($id);
            return;
        }
        $card = $cards->card($id);
        if (!$card) {
            $this->changed();
            return;
        }
        if ($cards->alreadySaved($id, $revision, $data)) {
            $this->flash->success(t('Those changes were already saved.'));
            $this->toCard($id);
            return;
        }
        $this->cardPage($card, [
            'editDraft'=>$this->draft($data),
            'editErrors'=>$cards->errors($data) ?: ['form'=>t('This card changed since the page opened, so nothing was saved. Your text is still here; save again to keep it.')],
        ]);
    }

    private function remove(int $id, int $revision): void
    {
        $cards = $this->recallCards;
        if ($cards->delete($id, $revision)) {
            $this->flash->success(t('Card deleted.'));
            $this->toList();
            return;
        }
        if ($cards->card($id)) {
            $this->flash->failure(t('This card changed since the page opened, so it was not deleted. Check it and try again.'));
            $this->toCard($id);
            return;
        }
        $this->changed();
    }

    /** Nothing typed worth keeping: say so and show the list. */
    private function changed(): void
    {
        $this->flash->failure(t('That card is no longer here.'));
        $this->toList();
    }

    private function filter(array $data): ?string
    {
        return $this->deckFilter($data['filter'] ?? '');
    }

    /** A valid deck name, trimmed; null (every deck) when it is blank or invalid. */
    private function deckFilter(mixed $deck): ?string
    {
        return is_string($deck) && trim($deck) !== '' && $this->recallCards->validDeck($deck) ? trim($deck) : null;
    }

    /** Posted strings for a re-rendered form. They go back into this response only, never a URL or log. */
    private function draft(array $data): array
    {
        $draft = [];
        foreach (self::FIELDS as $field) {
            $draft[$field] = mb_scrub((string) ($data[$field] ?? ''), 'UTF-8');
        }
        return $draft;
    }

    private function to(array $query): void
    {
        $this->response->redirect($this->helper->url->to('RecallController', 'index', ['plugin'=>'Recall'] + $query));
    }

    private function toReview(?string $deck, array $query = []): void
    {
        $this->to(($deck === null ? [] : ['deck'=>$deck]) + $query);
    }

    private function toList(): void
    {
        $this->to(['view'=>'cards']);
    }

    private function toCard(int $id): void
    {
        $this->to(['card'=>$id]);
    }

    private function base(): array
    {
        return [
            'title'=>t('Recall'),
            'update'=>$this->helper->url->href('RecallController', 'update', ['plugin'=>'Recall']),
            'today'=>$this->recallCards->today(),
            'decks'=>$this->recallCards->decks(),
        ];
    }

    private function reviewPage(array $extra = [], ?string $deck = null): void
    {
        $cards = $this->recallCards;
        if (!$this->request->isPost()) {
            $deck = $this->deckFilter($this->request->getStringParam('deck'));
        }
        $undo = [];
        $graded = $this->request->isPost() ? 0 : $this->request->getIntegerParam('graded');
        if ($graded && ($review = $cards->undoable($graded))) {
            $card = $cards->card($graded);
            $undo = ['card'=>$card, 'grade'=>$review['grade'], 'days'=>$card['interval_days']];
        }
        $this->response->html($this->helper->layout->app('Recall:recall/index', $extra + [
            'deck'=>$deck, 'card'=>$cards->next($deck), 'counts'=>$cards->counts($deck),
            'all'=>$deck === null ? null : $cards->counts(), 'undo'=>$undo,
            'addDraft'=>[], 'addErrors'=>[], 'addTask'=>[], 'addFrom'=>'',
        ] + $this->base()));
    }

    private function listPage(): void
    {
        $cards = $this->recallCards;
        $offset = max(0, $this->request->getIntegerParam('offset'));
        $taskId = max(0, $this->request->getIntegerParam('task'));
        $task = $taskId ? $cards->task($taskId) : [];
        $page = $cards->cards($offset, $task ? $taskId : 0);
        $this->response->html($this->helper->layout->app('Recall:recall/cards', [
            'page'=>$page, 'offset'=>$offset, 'task'=>$task, 'counts'=>$cards->counts(),
        ] + $this->base()));
    }

    private function cardPage(array $card, array $extra = []): void
    {
        $this->response->html($this->helper->layout->app('Recall:recall/card', $extra + [
            'card'=>$card, 'editDraft'=>[], 'editErrors'=>[], 'label'=>$card['interval_days'] > 0 ? Scheduler::label($card['interval_days']) : t('none yet'),
        ] + $this->base()));
    }
}
