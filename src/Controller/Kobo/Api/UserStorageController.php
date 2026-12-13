<?php

declare(strict_types=1);

namespace App\Controller\Kobo\Api;

use App\Controller\Kobo\AbstractKoboController;
use App\Kobo\Proxy\KoboStoreProxy;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Reading services storage ("/api/UserStorage/Metadata"…), called by firmware 6 at the end of a sync, on the
 * "reading_services_host". The sync fails when it doesn't get an answer, so it goes to Kobo's reading services.
 */
#[Route('/api/UserStorage', name: 'kobo_user_storage')]
class UserStorageController extends AbstractKoboController
{
    public function __construct(
        private readonly KoboStoreProxy $koboStoreProxy,
        #[Autowire(service: 'monolog.logger.kobo_proxy')]
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/{path}', name: '', requirements: ['path' => '.+'])]
    public function proxy(Request $request): Response
    {
        if ($this->koboStoreProxy->isEnabled()) {
            try {
                return $this->koboStoreProxy->proxy($request);
            } catch (GuzzleException|\RuntimeException $e) {
                $this->logger->warning('Unable to reach the reading services for {path}', ['path' => $request->getPathInfo(), 'exception' => $e]);
            }
        }

        return new JsonResponse([]);
    }
}
