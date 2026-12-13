<?php
if (!$this->user->hasAccess('RecallController', 'index')) {
    return;
}
$cards = $this->app->recallCards;
$taskId = (int) $task['id'];
if (!$cards->owner() || !$cards->task($taskId)) {
    return;
}
$count = $cards->forTask($taskId);
$done = (int) $task['is_active'] === 0;
?>
<section class="recall recall-task">
    <details class="recall-panel"<?= $done ? ' open' : '' ?>>
        <summary><i class="fa fa-graduation-cap" aria-hidden="true"></i> <?= t('Recall · What did this task teach you?') ?></summary>
        <?= $this->render('Recall:recall/form', [
            'update'=>$this->url->href('RecallController', 'update', ['plugin'=>'Recall']), 'intent'=>'add',
            'values'=>[], 'errors'=>[], 'decks'=>$cards->decks(), 'submit'=>t('Save card'), 'prefix'=>'recall-task',
            'hidden'=>['key'=>bin2hex(random_bytes(16)), 'task'=>$taskId, 'from'=>'task'],
        ]) ?>
    </details>
    <?php if ($count): ?>
        <a class="recall-task-cards" href="<?= $this->url->href('RecallController', 'index', ['plugin'=>'Recall', 'view'=>'cards', 'task'=>$taskId]) ?>"><?= $count === 1 ? t('1 card from this task') : t('%d cards from this task', $count) ?></a>
    <?php endif ?>
</section>
