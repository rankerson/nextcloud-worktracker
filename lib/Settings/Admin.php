<?php
declare(strict_types=1);

namespace OCA\WorkTracker\Settings;

use OCP\AppFramework\Http\TemplateResponse;
use OCP\Settings\ISettings;

class Admin implements ISettings {
    public function getForm(): TemplateResponse {
        return new TemplateResponse('worktracker', 'settings', ['scope' => 'admin'], '');
    }

    public function getSection(): string {
        return 'additional';
    }

    public function getPriority(): int {
        return 50;
    }
}
