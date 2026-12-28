<?php
declare(strict_types=1);

namespace OCA\WorkTracker\Listener;

use OCA\WorkTracker\Service\AccountRetention;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;

/** @implements IEventListener<UserDeletedEvent> */
class UserDeletedListener implements IEventListener {
    public function __construct(private AccountRetention $retention) {
    }

    public function handle(Event $event): void {
        if ($event instanceof UserDeletedEvent) {
            $this->retention->markDeleted($event->getUser()->getUID());
        }
    }
}
