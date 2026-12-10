<?php
declare(strict_types=1);

namespace OCA\WorkTracker\Http;

use OCP\AppFramework\Http\Response;

/**
 * Sends already-rendered content without the AppFramework JSON responder.
 *
 * DataResponse is transformed into JSONResponse by ordinary Controller routes.
 * That is unsuitable for file downloads, especially binary formats such as XLSX.
 */
class RawResponse extends Response {
    public function __construct(
        private string $content,
        int $status = 200,
        array $headers = [],
    ) {
        parent::__construct($status, $headers);
    }

    public function render(): string {
        return $this->content;
    }
}
