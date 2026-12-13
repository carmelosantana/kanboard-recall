<?php
$href = fn (array $query = []) => $this->url->href('RecallController', 'index', ['plugin'=>'Recall'] + $query);
$day = (new DateTimeImmutable($card['due_day']))->format('M j, Y');
?>
<main class="recall recall-detail">
    <a class="recall-back-link" href="<?= $href(['view'=>'cards']) ?>">← <?= t('All cards') ?></a>
    <div class="recall-line">
        <h1><?= t('Edit card') ?></h1>
        <span class="recall-hint"><i class="fa fa-lock" aria-hidden="true"></i> <?= t('Only you') ?></span>
    </div>
    <p class="recall-stats">
        <span><?= $card['due_day'] <= $today ? t('Due now') : t('Due %s', $day) ?></span>
        <span><?= t('Interval: %s', $label) ?></span>
        <span><?= t('%d reviews, %d missed', $card['reps'], $card['lapses']) ?></span>
    </p>
    <?php if ($card['task']): ?>
        <p class="recall-scope"><?= t('From task') ?> <a href="<?= $this->url->href('TaskViewController', 'show', ['task_id'=>$card['task']['id']]) ?>"><?= $this->text->e($card['task']['title']) ?></a></p>
    <?php elseif ($card['task_id'] !== null): ?>
        <p class="recall-scope recall-hint"><?= t('Linked task unavailable') ?></p>
    <?php endif ?>
    <section class="recall-box">
        <?= $this->render('Recall:recall/form', [
            'update'=>$update, 'intent'=>'edit', 'values'=>$editDraft ?: $card, 'errors'=>$editErrors,
            'hidden'=>['id'=>$card['id'], 'revision'=>$card['revision']], 'decks'=>$decks,
            'submit'=>t('Save changes'), 'prefix'=>'recall-edit',
        ]) ?>
    </section>
    <details class="recall-delete">
        <summary><?= t('Delete card') ?></summary>
        <p><?= t('This removes the card and its review history for good. Any linked task stays as it is.') ?></p>
        <form method="post" action="<?= $update ?>">
            <?= $this->form->csrf() ?>
            <input type="hidden" name="intent" value="delete">
            <input type="hidden" name="id" value="<?= $card['id'] ?>">
            <input type="hidden" name="revision" value="<?= $card['revision'] ?>">
            <button type="submit" class="recall-danger"><?= t('Delete permanently') ?></button>
        </form>
    </details>
</main>
