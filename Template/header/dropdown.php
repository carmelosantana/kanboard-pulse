<?php if ($this->user->getId()): ?>
<li>
    <?= $this->url->icon('heartbeat', t('Activity'), 'PulseController', 'index', ['plugin' => 'Pulse']) ?>
</li>
<?php endif ?>
