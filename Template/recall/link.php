<?php if ($this->user->hasAccess('RecallController', 'index')): ?>
<li><?= $this->url->icon('graduation-cap', t('Recall'), 'RecallController', 'index', ['plugin'=>'Recall']) ?></li>
<?php endif ?>
