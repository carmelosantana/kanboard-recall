<?php
use Kanboard\Plugin\Recall\Model\Scheduler;

$review = fn (array $query = []) => $this->url->href('RecallController', 'index', ['plugin'=>'Recall'] + $query);
$keep = $deck === null ? [] : ['deck'=>$deck];
$names = ['again'=>t('Again'), 'hard'=>t('Hard'), 'good'=>t('Good'), 'easy'=>t('Easy')];
$date = fn (string $day) => (new DateTimeImmutable($day))->format(substr($day, 0, 4) === substr($today, 0, 4) ? 'D, M j' : 'M j, Y');
$addHidden = ['key'=>$addDraft['key'] ?? bin2hex(random_bytes(16))];
if ($addTask) {
    $addHidden['task'] = $addTask['id'];
    if ($addFrom === 'task') {
        $addHidden['from'] = 'task';
    }
}
if ($deck !== null) {
    $addHidden['filter'] = $deck;
}
$empty = $counts['total'] === 0 && ($all['total'] ?? 0) === 0;
?>
<main class="recall recall-review">
    <div class="recall-line">
        <h1><?= t('Recall') ?></h1>
        <span class="recall-hint"><i class="fa fa-lock" aria-hidden="true"></i> <?= t('Only you') ?></span>
    </div>
    <p class="recall-stats">
        <span><strong><?= t('%d due', $counts['due']) ?></strong></span>
        <span><?= t('%d reviewed today', $counts['reviewed']) ?></span>
        <a href="<?= $review(['view'=>'cards']) ?>"><?= t('All cards') ?></a>
    </p>
    <?php if (count($decks) > 1): ?>
        <nav class="recall-decks" aria-label="<?= t('Decks') ?>">
            <a href="<?= $review() ?>"<?= $deck === null ? ' aria-current="page"' : '' ?>><?= t('All') ?> <span class="recall-count"><?= $deck === null ? $counts['due'] : ($all['due'] ?? 0) ?></span></a>
            <?php foreach ($decks as $d): ?>
                <a href="<?= $review(['deck'=>$d['deck']]) ?>"<?= $deck === $d['deck'] ? ' aria-current="page"' : '' ?>><?= $this->text->e($d['deck']) ?> <span class="recall-count"><?= $d['due'] ?></span></a>
            <?php endforeach ?>
        </nav>
    <?php endif ?>
    <?php if ($undo): ?>
        <div class="recall-undo recall-box" role="status">
            <span><?= $undo['days'] === 0 ? t('%s · due again later today.', $names[$undo['grade']]) : t('%s · back in %s.', $names[$undo['grade']], Scheduler::label($undo['days'])) ?></span>
            <form method="post" action="<?= $update ?>">
                <?= $this->form->csrf() ?>
                <input type="hidden" name="id" value="<?= $undo['card']['id'] ?>">
                <input type="hidden" name="revision" value="<?= $undo['card']['revision'] ?>">
                <?php if ($deck !== null): ?><input type="hidden" name="filter" value="<?= $this->text->e($deck) ?>"><?php endif ?>
                <input type="hidden" name="intent" value="undo">
                <button type="submit" class="recall-quiet"><i class="fa fa-undo" aria-hidden="true"></i> <?= t('Undo') ?></button>
            </form>
        </div>
    <?php endif ?>
    <?php if ($card): ?>
        <article class="recall-card recall-box" id="recall-card">
            <div class="recall-meta">
                <span class="recall-chip"><?= $this->text->e($card['deck']) ?></span>
                <?php if ($card['task']): ?>
                    <a href="<?= $this->url->href('TaskViewController', 'show', ['task_id'=>$card['task']['id']]) ?>"><i class="fa fa-tasks" aria-hidden="true"></i> <?= $this->text->e($card['task']['title']) ?></a>
                <?php elseif ($card['task_id'] !== null): ?>
                    <span class="recall-hint"><?= t('Linked task unavailable') ?></span>
                <?php endif ?>
                <a class="recall-edit" href="<?= $review(['card'=>$card['id']]) ?>"><?= t('Edit') ?></a>
            </div>
            <h2 class="recall-front"><?= $this->text->e($card['front']) ?></h2>
            <details class="recall-reveal">
                <summary class="recall-show"><?= t('Show answer') ?> <kbd class="recall-key">Space</kbd></summary>
                <div class="recall-back"><?= $this->text->e($card['back']) ?></div>
                <form method="post" action="<?= $update ?>" class="recall-grades">
                    <?= $this->form->csrf() ?>
                    <input type="hidden" name="intent" value="grade">
                    <input type="hidden" name="id" value="<?= $card['id'] ?>">
                    <input type="hidden" name="revision" value="<?= $card['revision'] ?>">
                    <?php if ($deck !== null): ?><input type="hidden" name="filter" value="<?= $this->text->e($deck) ?>"><?php endif ?>
                    <?php $n = 0; foreach ($card['preview'] as $grade=>$days): $n++ ?>
                        <button type="submit" name="grade" value="<?= $grade ?>" class="recall-grade recall-<?= $grade ?>" data-key="<?= $n ?>">
                            <span><?= $names[$grade] ?></span>
                            <small><?= Scheduler::label($days) ?></small>
                        </button>
                    <?php endforeach ?>
                </form>
            </details>
        </article>
    <?php elseif (!$empty): ?>
        <section class="recall-done recall-box">
            <h2><i class="fa fa-check" aria-hidden="true"></i> <?= t('All caught up') ?></h2>
            <p><?= $counts['next_day'] ? t('Next card due %s.', $date($counts['next_day'])) : t('No cards in this deck yet.') ?></p>
            <?php if ($deck !== null && ($all['due'] ?? 0) > 0): ?>
                <a href="<?= $review() ?>"><?= t('%d due in other decks', $all['due']) ?></a>
            <?php endif ?>
        </section>
    <?php endif ?>
    <details class="recall-add"<?= $empty || $addDraft || $addErrors ? ' open' : '' ?>>
        <summary><i class="fa fa-plus" aria-hidden="true"></i> <?= t('Add card') ?></summary>
        <?php if ($empty): ?>
            <p class="recall-hint"><?= t('Write down something a finished task taught you as a question and its answer. Recall brings it back just before you would forget it.') ?></p>
        <?php endif ?>
        <?php if ($addTask): ?>
            <p class="recall-hint"><?= t('From task') ?> <a href="<?= $this->url->href('TaskViewController', 'show', ['task_id'=>$addTask['id']]) ?>"><?= $this->text->e($addTask['title']) ?></a></p>
        <?php endif ?>
        <?= $this->render('Recall:recall/form', [
            'update'=>$update, 'intent'=>'add', 'values'=>$addDraft + ['deck'=>$deck ?? ''], 'errors'=>$addErrors,
            'hidden'=>$addHidden, 'decks'=>$decks, 'submit'=>t('Save card'), 'prefix'=>'recall-add',
        ]) ?>
    </details>
</main>
