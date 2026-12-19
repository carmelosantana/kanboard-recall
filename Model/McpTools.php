<?php
namespace Kanboard\Plugin\Recall\Model;

/** The handlers behind mcp-tools.json. A card belongs to one account, and nobody else reaches it. */
final class McpTools extends McpBase
{
    private const ROW = ['id', 'deck', 'front', 'back', 'due_day', 'interval_days', 'task', 'revision'];

    public function handlers(): array
    {
        return [
            'listDue' => $this->listDue(...),
            'listCards' => $this->listCards(...),
            'getCard' => $this->getCard(...),
            'addCard' => $this->addCard(...),
            'updateCard' => $this->updateCard(...),
            'gradeCard' => $this->gradeCard(...),
            'undoGrade' => $this->undoGrade(...),
        ];
    }

    private function listDue(array $args): array
    {
        $this->caller();
        $deck = trim($args['deck'] ?? '');
        if (!$this->recallCards->validDeck($deck)) {
            $this->check(['deck' => 'Use one line of up to 60 characters.']);
        }
        $deck = $deck === '' ? null : $deck;
        return ['account' => $this->userSession->getUsername(), 'today' => $this->recallCards->today(),
            'counts' => $this->recallCards->counts($deck), 'decks' => $this->recallCards->decks()]
            + $this->rows($args, fn (int $offset, int $size) => $this->recallCards->queue($deck, $offset, $size));
    }

    private function listCards(array $args): array
    {
        $this->caller();
        $task = $this->task($args);
        return ['account' => $this->userSession->getUsername()]
            + $this->rows($args, fn (int $offset, int $size) => $this->recallCards->cards($offset, $task, $size)['cards']);
    }

    private function getCard(array $args): array
    {
        $this->caller();
        return $this->result($args['card_id']);
    }

    private function addCard(array $args): array
    {
        $this->caller();
        $task = $this->task($args);
        $this->check($this->recallCards->errors($args));
        return $this->result($this->recallCards->add($args, $this->requestKey($args), $task)
            ?: $this->refuse('The card was not added. Try again.'));
    }

    private function updateCard(array $args): array
    {
        $this->caller();
        $card = $this->card($args['card_id']);
        $data = $args + $card;
        $this->check($this->recallCards->errors($data));
        if (!$this->recallCards->edit($card['id'], $args['revision'], $data)
            && !$this->recallCards->alreadySaved($card['id'], $args['revision'], $data)) {
            $this->changed();
        }
        return $this->result($card['id']);
    }

    private function gradeCard(array $args): array
    {
        $this->caller();
        $card = $this->card($args['card_id']);
        if (!in_array($args['grade'], Scheduler::GRADES, true)) {
            $this->check(['grade' => 'Use again, hard, good or easy.']);
        }
        if (!$this->recallCards->grade($card['id'], $args['revision'], $args['grade'])
            && !$this->recallCards->alreadyGraded($card['id'], $args['revision'], $args['grade'])) {
            $this->changed();
        }
        return $this->result($card['id']);
    }

    private function undoGrade(array $args): array
    {
        $this->caller();
        $card = $this->card($args['card_id']);
        if (!$this->recallCards->undo($card['id'], $args['revision'])) {
            $this->refuse('Only the last grade can be undone, with the revision it returned and before any other change to the card.');
        }
        return $this->result($card['id']);
    }

    /** One page that the model reads itself, with one row more to see whether another page follows. */
    private function rows(array $args, callable $read): array
    {
        $this->page([], $args); // Refuses a bad limit or offset.
        [$limit, $offset] = [$args['limit'] ?? 25, $args['offset'] ?? 0];
        $rows = $read($offset, $limit + 1);
        return ['items' => array_map(static fn ($card) => self::clip(self::row($card)), array_slice($rows, 0, $limit)),
            'next_offset' => count($rows) > $limit ? $offset + $limit : null];
    }

    /** The task_id argument, once the caller may see that task, or 0 without one. */
    private function task(array $args): int
    {
        return isset($args['task_id']) ? ($this->recallCards->task($args['task_id'])['id'] ?? $this->deny()) : 0;
    }

    private function card(int $id): array
    {
        return $this->recallCards->card($id) ?: $this->deny();
    }

    private function result(int $id): array
    {
        $card = $this->card($id);
        return ['item' => self::row($card) + ['preview' => $card['preview']]];
    }

    private static function row(array $card): array
    {
        return array_replace(array_flip(self::ROW), array_intersect_key($card, array_flip(self::ROW)));
    }

    private function changed(): never
    {
        $this->refuse('The card has changed since that revision, so nothing was saved. Read it again first.');
    }
}
