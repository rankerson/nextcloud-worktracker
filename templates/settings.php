<?php
script('worktracker', 'main');
style('worktracker', 'main');
?>
<div class="section worktracker-settings">
    <h2><?php p($l->t('Work Tracker')); ?></h2>
    <div id="worktracker-main-content" data-settings-scope="<?php p($_['scope']); ?>" aria-live="polite"></div>
    <?php if ($_['scope'] === 'personal'): ?>
        <h3><?php p($l->t('Über diese App')); ?></h3>
        <h4><?php p($l->t('Unterstützung')); ?></h4>
        <p><?php p($l->t('Gefällt Dir Worktracker? Wenn Dir die App Deine Arbeit erleichtert und Du meine Entwicklungsarbeit unterstützen möchtest, freue ich mich über einen Kaffee!')); ?></p>
        <p><a href="https://www.buymeacoffee.com/rankerson" target="_blank" rel="noopener noreferrer">Buy me a coffee</a></p>
        <h4><?php p($l->t('Fehler melden und Verbesserungen vorschlagen')); ?></h4>
        <p><a href="https://github.com/rankerson/nextcloud-worktracker" target="_blank" rel="noopener noreferrer">GitHub</a> · <a href="https://github.com/rankerson/nextcloud-worktracker/issues" target="_blank" rel="noopener noreferrer">Issues</a></p>
    <?php endif; ?>
</div>
