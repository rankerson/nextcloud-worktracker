<?php
script('worktracker', 'main');
style('worktracker', 'main');
?>
<div id="worktracker-app" class="section">
    <h1 class="worktracker-title"><span class="worktracker-title-icon" aria-hidden="true"></span><?php p($l->t('Work Tracker')); ?></h1>
    <div id="worktracker-main-content" class="worktracker-loading"><?php p($l->t('Loading…')); ?></div>
</div>
