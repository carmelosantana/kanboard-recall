<?php
// Card form: $update, $intent, $values, $errors, $hidden, $decks, $submit, $prefix.
$field = function (string $name) use ($values, $errors, $prefix) {
    $invalid = isset($errors[$name]);
    return 'id="'.$prefix.'-'.$name.'" name="'.$name.'"'
        .($invalid ? ' aria-invalid="true" aria-describedby="'.$prefix.'-'.$name.'-error"' : '');
};
$error = function (string $name) use ($errors, $prefix) {
    return isset($errors[$name])
        ? '<span class="recall-error" id="'.$prefix.'-'.$name.'-error">'.$this->text->e($errors[$name]).'</span>'
        : '';
};
?>
<form method="post" action="<?= $update ?>" class="recall-form" autocomplete="off">
    <?= $this->form->csrf() ?>
    <input type="hidden" name="intent" value="<?= $this->text->e($intent) ?>">
    <?php foreach ($hidden as $name=>$value): ?>
        <input type="hidden" name="<?= $this->text->e($name) ?>" value="<?= $this->text->e((string) $value) ?>">
    <?php endforeach ?>
    <?php if (isset($errors['form'])): ?>
        <p class="recall-alert" role="alert"><?= $this->text->e($errors['form']) ?></p>
    <?php endif ?>
    <?php if (isset($errors['task'])): ?>
        <p class="recall-alert" role="alert"><?= $this->text->e($errors['task']) ?></p>
    <?php endif ?>
    <label for="<?= $prefix ?>-front"><?= t('Question') ?></label>
    <textarea <?= $field('front') ?> rows="2" maxlength="4000" required placeholder="<?= t('What would you want to remember next time?') ?>"><?= $this->text->e($values['front'] ?? '') ?></textarea>
    <?= $error('front') ?>
    <label for="<?= $prefix ?>-back"><?= t('Answer') ?></label>
    <textarea <?= $field('back') ?> rows="3" maxlength="4000" required><?= $this->text->e($values['back'] ?? '') ?></textarea>
    <?= $error('back') ?>
    <label for="<?= $prefix ?>-deck"><?= t('Deck') ?></label>
    <input type="text" <?= $field('deck') ?> maxlength="60" list="<?= $prefix ?>-decks" placeholder="<?= t('General') ?>" value="<?= $this->text->e($values['deck'] ?? '') ?>">
    <?= $error('deck') ?>
    <datalist id="<?= $prefix ?>-decks">
        <?php foreach ($decks as $deck): ?>
            <option value="<?= $this->text->e($deck['deck']) ?>"></option>
        <?php endforeach ?>
    </datalist>
    <button class="recall-primary" type="submit"><?= $this->text->e($submit) ?></button>
</form>
