<?php

declare(strict_types=1);

namespace App\ErrorHandling;

use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Service\ResetInterface;

/**
 * A short reference for an error, shown on the error page and written with the error in the logs, so that a user
 * reporting an error points to its log lines.
 */
#[AsMonologProcessor]
class ErrorReference implements ResetInterface
{
    private ?string $reference = null;

    /**
     * Before the error is logged (Symfony logs it at priority 0).
     */
    #[AsEventListener(event: KernelEvents::EXCEPTION, priority: 64)]
    public function onException(ExceptionEvent $event): void
    {
        $this->reference ??= strtoupper(bin2hex(random_bytes(4)));
    }

    /**
     * The app's own requests waiting for JSON (search palette): the message and reference instead of a generic error.
     * After the error is logged; the Kobo, OPDS and MCP clients keep their own error formats.
     */
    #[AsEventListener(event: KernelEvents::EXCEPTION, priority: -64)]
    public function onJsonException(ExceptionEvent $event): void
    {
        $request = $event->getRequest();
        if (!$request->isXmlHttpRequest() || !in_array('application/json', $request->getAcceptableContentTypes(), true)) {
            return;
        }
        $exception = $event->getThrowable();
        $status = $exception instanceof HttpExceptionInterface ? $exception->getStatusCode() : Response::HTTP_INTERNAL_SERVER_ERROR;
        $message = $exception->getMessage() !== '' ? $exception->getMessage() : (Response::$statusTexts[$status] ?? 'Error');
        $event->setResponse(new JsonResponse(['error' => $message, 'reference' => $this->reference], $status));
    }

    public function get(): ?string
    {
        return $this->reference;
    }

    public function __invoke(LogRecord $record): LogRecord
    {
        if ($this->reference === null) {
            return $record;
        }

        return $record->with(extra: $record->extra + ['error_reference' => $this->reference]);
    }

    public function reset(): void
    {
        $this->reference = null;
    }
}
