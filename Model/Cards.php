<?php
namespace Kanboard\Plugin\Recall\Model;

use DateTimeImmutable;
use DateTimeZone;
use Kanboard\Core\Base;
use PDO;

/**
 * Private cards of the signed-in, active user. Every query carries the owner, so a card id from
 * anyone else reads as missing and every write matches nothing.
 */
final class Cards extends Base
{
    public const PAGE = 50;
    public const DECK = 'General';
    private const LIMITS = ['front'=>4000, 'back'=>4000, 'deck'=>60];
    private const INTS = ['id', 'user_id', 'revision', 'interval_days', 'ease', 'reps', 'lapses', 'seq'];

    public function owner(): int
    {
        $id = (int) $this->userSession->getId();
        return $id > 0 && $this->userModel->isActive($id) ? $id : 0;
    }

    public function today(?DateTimeImmutable $now = null): string
    {
        $zone = new DateTimeZone($this->timezoneModel->getCurrentTimezone());
        return ($now ?? new DateTimeImmutable())->setTimezone($zone)->format('Y-m-d');
    }

    /** Field => message for a card form; empty when it can be saved. */
    public function errors(array $input): array
    {
        return $this->parse($input)[1];
    }

    public function validDeck(mixed $deck): bool
    {
        return !isset($this->parse(['front'=>'x', 'back'=>'x', 'deck'=>$deck])[1]['deck']);
    }

    private function parse(array $input): array
    {
        $values = $errors = [];
        foreach (self::LIMITS as $field=>$max) {
            $value = $input[$field] ?? '';
            // Browsers count a line break as one character against maxlength but post it as CRLF.
            if (is_string($value)) {
                $value = str_replace(["\r\n", "\r"], "\n", $value);
            }
            // Line breaks and tabs are kept in the question and answer; a deck name is one plain line.
            $control = $field === 'deck' ? '/\p{Cc}/u' : '/[^\P{Cc}\n\t]/u';
            if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || preg_match($control, $value)
                || mb_strlen(trim($value)) > $max) {
                $errors[$field] = t('Shorten this entry to %d characters or remove unsupported characters.', $max);
                $value = '';
            }
            $values[$field] = trim($value);
        }
        if ($values['front'] === '') {
            $errors['front'] ??= t('Write a question.');
        }
        if ($values['back'] === '') {
            $errors['back'] ??= t('Write the answer.');
        }
        if ($values['deck'] === '') {
            $values['deck'] = self::DECK;
        }
        return [$errors ? [] : $values, $errors];
    }

    /** The task's id, title and project while the owner may view its project; otherwise empty. */
    public function task(int $taskId): array
    {
        $owner = $this->owner();
        if ($taskId < 1 || !$owner) {
            return [];
        }
        $row = $this->db->table('tasks')->columns('id', 'title', 'project_id')->eq('id', $taskId)->findOne();
        if (!$row || !$this->projectPermissionModel->isUserAllowed((int) $row['project_id'], $owner)) {
            return [];
        }
        return ['id'=>(int) $row['id'], 'title'=>$row['title'], 'project_id'=>(int) $row['project_id']];
    }

    public function taskError(int $taskId): ?string
    {
        return $this->task($taskId) ? null : t('That task is not available to you.');
    }

    public function add(array $input, string $key, int $taskId = 0): int
    {
        $owner = $this->owner();
        $values = $this->parse($input)[0];
        if (!$owner || !$values || !preg_match('/^[a-f0-9]{32}$/D', $key) || ($taskId && !$this->task($taskId))) {
            return 0;
        }
        $today = $this->today();
        $sql = 'INSERT INTO recall_cards (user_id,request_key,deck,front,back,task_id,due_day,seq,created_day)
                VALUES (?,?,?,?,?,?,?,?,?)';
        $sql .= DB_DRIVER === 'mysql' ? ' ON DUPLICATE KEY UPDATE id=id' : ' ON CONFLICT DO NOTHING';
        $this->db->getConnection()->prepare($sql)->execute([
            $owner, $key, $values['deck'], $values['front'], $values['back'], $taskId ?: null,
            $today, $this->nextSeq($owner), $today,
        ]);
        return (int) $this->db->table('recall_cards')->eq('user_id', $owner)->eq('request_key', $key)->findOneColumn('id');
    }

    public function card(int $id): array
    {
        $row = $this->row($id);
        if (!$row) {
            return [];
        }
        $row = $this->withTasks([$row])[0];
        $row['preview'] = Scheduler::preview($row, $this->today());
        return $row;
    }

    /** Due cards in review order: overdue first, then by queue number and id. */
    public function queue(?string $deck = null, int $offset = 0, int $size = self::PAGE): array
    {
        if ($offset < 0) {
            return [];
        }
        $args = [$this->owner(), $this->today()];
        $sql = 'SELECT * FROM recall_cards WHERE user_id=? AND due_day<=?';
        if ($deck !== null) {
            $sql .= ' AND deck=?';
            $args[] = $deck;
        }
        $sql .= ' ORDER BY due_day, seq, id LIMIT '.$size.' OFFSET '.$offset;
        return $this->withTasks($this->rows($sql, $args));
    }

    public function next(?string $deck = null): array
    {
        $first = $this->queue($deck)[0] ?? [];
        return $first ? $this->card($first['id']) : [];
    }

    /** Due now, reviewed today, the next later due day and the total, for one deck or all. */
    public function counts(?string $deck = null): array
    {
        $owner = $this->owner();
        $today = $this->today();
        $filter = $deck === null ? '' : ' AND c.deck=?';
        $extra = $deck === null ? [] : [$deck];
        $row = $this->rows('SELECT
                SUM(CASE WHEN c.due_day<=? THEN 1 ELSE 0 END) AS due,
                MIN(CASE WHEN c.due_day>? THEN c.due_day END) AS next_day,
                COUNT(*) AS total
            FROM recall_cards c WHERE c.user_id=?'.$filter, [$today, $today, $owner, ...$extra])[0] ?? [];
        $reviewed = $this->rows('SELECT COUNT(*) AS n FROM recall_reviews r JOIN recall_cards c ON c.id=r.card_id
            WHERE c.user_id=? AND r.day=?'.$filter, [$owner, $today, ...$extra])[0]['n'] ?? 0;
        return [
            'due'=>(int) ($row['due'] ?? 0), 'reviewed'=>(int) $reviewed,
            'next_day'=>$row['next_day'] ?? null, 'total'=>(int) ($row['total'] ?? 0),
        ];
    }

    /** The owner's decks in byte order, with due and total counts. */
    public function decks(): array
    {
        $order = DB_DRIVER === 'postgres' ? 'deck COLLATE "C"' : 'deck';
        $rows = $this->rows('SELECT deck, SUM(CASE WHEN due_day<=? THEN 1 ELSE 0 END) AS due, COUNT(*) AS total
            FROM recall_cards WHERE user_id=? GROUP BY deck ORDER BY '.$order.' LIMIT 100', [$this->today(), $this->owner()]);
        return array_map(fn ($r) => ['deck'=>$r['deck'], 'due'=>(int) $r['due'], 'total'=>(int) $r['total']], $rows);
    }

    /** Newest first, one page, optionally only cards from one visible task. */
    public function cards(int $offset = 0, int $taskId = 0, int $size = self::PAGE): array
    {
        $none = ['cards'=>[], 'next_offset'=>null];
        if ($offset < 0 || ($taskId && !$this->task($taskId))) {
            return $none;
        }
        $args = [$this->owner()];
        $sql = 'SELECT * FROM recall_cards WHERE user_id=?';
        if ($taskId) {
            $sql .= ' AND task_id=?';
            $args[] = $taskId;
        }
        $sql .= ' ORDER BY id DESC LIMIT '.($size + 1).' OFFSET '.$offset;
        $rows = $this->rows($sql, $args);
        $more = count($rows) > $size;
        return [
            'cards'=>$this->withTasks(array_slice($rows, 0, $size)),
            'next_offset'=>$more ? $offset + $size : null,
        ];
    }

    /** How many of the owner's cards point at a task they can still view. */
    public function forTask(int $taskId): int
    {
        if (!$this->task($taskId)) {
            return 0;
        }
        return (int) $this->db->table('recall_cards')->eq('user_id', $this->owner())->eq('task_id', $taskId)->count();
    }

    public function grade(int $id, int $revision, string $grade): bool
    {
        if (!in_array($grade, Scheduler::GRADES, true)) {
            return false;
        }
        $today = $this->today();
        return $this->record($id, $revision, function (array $card) use ($grade, $today, $revision) {
            $next = Scheduler::next($card, $grade, $today);
            return $this->db->table('recall_cards')->eq('id', $card['id'])
                    ->update($next + ['seq'=>$this->nextSeq($card['user_id'])])
                && $this->db->table('recall_reviews')->insert([
                    'card_id'=>$card['id'], 'revision'=>$revision + 1, 'day'=>$today, 'grade'=>$grade,
                    'prev_due'=>$card['due_day'], 'prev_interval'=>$card['interval_days'], 'prev_ease'=>$card['ease'],
                    'prev_reps'=>$card['reps'], 'prev_lapses'=>$card['lapses'], 'prev_seq'=>$card['seq'],
                ]);
        });
    }

    /** True when the write right after $revision was this very grade (a replayed submit). */
    public function alreadyGraded(int $id, int $revision, string $grade): bool
    {
        $review = $this->undoable($id);
        return $review && (int) $review['revision'] === $revision + 1 && $review['grade'] === $grade;
    }

    /** The card's last grade while it is still the card's last write. */
    public function undoable(int $id): array
    {
        $card = $this->row($id);
        if (!$card) {
            return [];
        }
        return $this->db->table('recall_reviews')->eq('card_id', $id)->eq('revision', $card['revision'])->findOne() ?: [];
    }

    public function undo(int $id, int $revision): bool
    {
        return $this->record($id, $revision, function (array $card) use ($revision) {
            $review = $this->db->table('recall_reviews')->eq('card_id', $card['id'])->eq('revision', $revision)->findOne();
            return $review
                && $this->db->table('recall_cards')->eq('id', $card['id'])->update([
                    'due_day'=>$review['prev_due'], 'interval_days'=>(int) $review['prev_interval'],
                    'ease'=>(int) $review['prev_ease'], 'reps'=>(int) $review['prev_reps'],
                    'lapses'=>(int) $review['prev_lapses'], 'seq'=>(int) $review['prev_seq'],
                ])
                && $this->db->table('recall_reviews')->eq('card_id', $card['id'])->eq('revision', $revision)->remove();
        });
    }

    public function edit(int $id, int $revision, array $input): bool
    {
        $values = $this->parse($input)[0];
        if (!$values) {
            return false;
        }
        $query = $this->db->getConnection()->prepare('UPDATE recall_cards SET revision=revision+1, front=?, back=?, deck=?
            WHERE id=? AND user_id=? AND revision=?');
        $query->execute([$values['front'], $values['back'], $values['deck'], $id, $this->owner(), $revision]);
        return $query->rowCount() === 1;
    }

    /** True when the write right after $revision left the card exactly as posted. */
    public function alreadySaved(int $id, int $revision, array $input): bool
    {
        $card = $this->row($id);
        $values = $this->parse($input)[0];
        if (!$card || !$values || $card['revision'] !== $revision + 1 || $this->undoable($id)) {
            return false;
        }
        foreach ($values as $field=>$value) {
            if ($card[$field] !== $value) {
                return false;
            }
        }
        return true;
    }

    public function delete(int $id, int $revision): bool
    {
        $query = $this->db->getConnection()->prepare('DELETE FROM recall_cards WHERE id=? AND user_id=? AND revision=?');
        $query->execute([$id, $this->owner(), $revision]);
        return $query->rowCount() === 1;
    }

    private function row(int $id): array
    {
        $row = $this->db->table('recall_cards')->eq('user_id', $this->owner())->eq('id', $id)->findOne();
        return $row ? $this->normalize($row) : [];
    }

    private function rows(string $sql, array $args): array
    {
        $query = $this->db->getConnection()->prepare($sql);
        $query->execute($args);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    private function normalize(array $row): array
    {
        foreach (self::INTS as $field) {
            if (array_key_exists($field, $row)) {
                $row[$field] = (int) $row[$field];
            }
        }
        if (array_key_exists('task_id', $row)) {
            $row['task_id'] = $row['task_id'] === null ? null : (int) $row['task_id'];
        }
        return $row;
    }

    /** Adds 'task' => {id, title} while the owner may view the task's project, else null. Checked on every read. */
    private function withTasks(array $rows): array
    {
        $rows = array_map(fn ($r) => $this->normalize($r), $rows);
        $ids = array_values(array_unique(array_filter(array_column($rows, 'task_id'))));
        $tasks = [];
        $allowed = [];
        $owner = $this->owner();
        if ($ids && $owner) {
            foreach ($this->db->table('tasks')->columns('id', 'title', 'project_id')->in('id', $ids)->findAll() as $task) {
                $project = (int) $task['project_id'];
                $allowed[$project] ??= $this->projectPermissionModel->isUserAllowed($project, $owner);
                if ($allowed[$project]) {
                    $tasks[(int) $task['id']] = ['id'=>(int) $task['id'], 'title'=>$task['title']];
                }
            }
        }
        foreach ($rows as &$row) {
            $row['task'] = $row['task_id'] !== null ? ($tasks[$row['task_id']] ?? null) : null;
        }
        return $rows;
    }

    private function nextSeq(int $owner): int
    {
        return (int) ($this->rows('SELECT MAX(seq) AS n FROM recall_cards WHERE user_id=?', [$owner])[0]['n'] ?? 0) + 1;
    }

    private function record(int $id, int $revision, callable $write): bool
    {
        $pdo = $this->db->getConnection();
        $pdo->beginTransaction();
        try {
            $claim = $pdo->prepare('UPDATE recall_cards SET revision=revision+1 WHERE id=? AND user_id=? AND revision=?');
            $claim->execute([$id, $this->owner(), $revision]);
            if ($claim->rowCount() !== 1 || !$write($this->row($id))) {
                return false;
            }
            return $pdo->commit();
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }
}
