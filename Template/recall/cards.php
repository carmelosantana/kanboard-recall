<?php
$href = fn (array $query = []) => $this->url->href('RecallController', 'index', ['plugin'=>'Recall'] + $query);
$date = fn (string $day) => $day <= $today ? t('Due now') : t('Due %s', (new DateTimeImmutable($day))->format(substr($day, 0, 4) === substr($today, 0, 4) ? 'M j' : 'M j, Y'));
$scope = ['view'=>'cards'] + ($task ? ['task'=>$task['id']] : []);
$rows = $page['cards'];
?>
<main class="recall recall-list">
    <div class="recall-line">
        <h1><?= t('Cards') ?></h1>
        <a class="recall-primary recall-button" href="<?= $href() ?>"><i class="fa fa-graduation-cap" aria-hidden="true"></i> <?= t('Review') ?> <span class="recall-count"><?= $counts['due'] ?></span></a>
    </div>
    <p class="recall-hint"><i class="fa fa-lock" aria-hidden="true"></i> <?= t('Only you can see your cards. %d in total.', $counts['total']) ?></p>
    <?php if ($task): ?>
        <p class="recall-scope"><?= t('From task') ?> <a href="<?= $this->url->href('TaskViewController', 'show', ['task_id'=>$task['id']]) ?>"><?= $this->text->e($task['title']) ?></a> · <a href="<?= $href(['view'=>'cards']) ?>"><?= t('All cards') ?></a></p>
    <?php endif ?>
    <?php if ($rows): ?>
        <input hidden type="search" class="recall-filter" placeholder="<?= t('Filter this page') ?>" aria-label="<?= t('Filter this page') ?>">
        <ul class="recall-rows">
            <?php foreach ($rows as $card): ?>
                <li class="recall-row">
                    <a class="recall-row-front" href="<?= $href(['card'=>$card['id']]) ?>"><?= $this->text->e(mb_strimwidth(strtok($card['front'], "\n") ?: $card['front'], 0, 140, '…')) ?></a>
                    <span class="recall-hint">
                        <span class="recall-chip"><?= $this->text->e($card['deck']) ?></span>
                        <time datetime="<?= $card['due_day'] ?>"><?= $date($card['due_day']) ?></time>
                        <?php if ($card['task']): ?>
                            · <i class="fa fa-tasks" aria-hidden="true"></i> <?= $this->text->e($card['task']['title']) ?>
                        <?php elseif ($card['task_id'] !== null): ?>
                            · <?= t('Linked task unavailable') ?>
                        <?php endif ?>
                    </span>
                </li>
            <?php endforeach ?>
        </ul>
        <p hidden class="recall-no-match" role="status"><?= t('No cards on this page match.') ?></p>
    <?php else: ?>
        <p><?= t('No cards here yet.') ?> <a href="<?= $href() ?>"><?= t('Add one on the review page.') ?></a></p>
    <?php endif ?>
    <?php if ($offset > 0 || $page['next_offset'] !== null): ?>
        <nav class="recall-pager" aria-label="<?= t('Pages') ?>">
            <?php if ($offset > 0): ?><a href="<?= $href($scope + ['offset'=>max(0, $offset - 50)]) ?>">← <?= t('Newer') ?></a><?php endif ?>
            <?php if ($page['next_offset'] !== null): ?><a href="<?= $href($scope + ['offset'=>$page['next_offset']]) ?>"><?= t('Older') ?> →</a><?php endif ?>
        </nav>
    <?php endif ?>
</main>
