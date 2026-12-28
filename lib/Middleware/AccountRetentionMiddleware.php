<?php
declare(strict_types=1);

namespace OCA\WorkTracker\Middleware;

use OCA\WorkTracker\Service\AccountRetention;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Middleware;
use OCP\IUserSession;

class RetiredAccountException extends \RuntimeException {
}

class AccountRetentionMiddleware extends Middleware {
    public function __construct(private IUserSession $session, private AccountRetention $retention) {
    }

    public function beforeController(Controller $controller, string $methodName): void {
        $user = $this->session->getUser();
        if ($user !== null && $this->retention->isBlocked($user->getUID())) {
            throw new RetiredAccountException();
        }
    }

    public function afterException(Controller $controller, string $methodName, \Exception $exception): JSONResponse {
        if ($exception instanceof RetiredAccountException) {
            return new JSONResponse(['error' => 'Dieses Benutzerkonto ist für Work Tracker gesperrt. Bitte wende Dich an die Administration.'], 403);
        }
        throw $exception;
    }
}
