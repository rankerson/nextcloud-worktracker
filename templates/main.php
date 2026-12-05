<?php
script('worktracker', 'main');
style('worktracker', 'main');
?>
<div id="worktracker-app" class="section">
    <h1 class="worktracker-title"><img class="worktracker-title-icon" src="<?php print_unescaped(image_path('worktracker', 'app.svg')); ?>" alt="" aria-hidden="true"><?php p($l->t('Work Tracker')); ?></h1>
    <div id="worktracker-main-content" class="worktracker-loading"><?php p($l->t('Loading…')); ?></div>
</div>
