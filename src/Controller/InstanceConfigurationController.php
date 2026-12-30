<?php

declare(strict_types=1);

namespace App\Controller;

use App\Metadata\Series\IndexerLinks;
use App\Service\Search\EmbeddingPause;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/configuration')]
final class InstanceConfigurationController extends AbstractController
{
    public function __construct(
        private readonly ParameterBagInterface $parameterBagInterface,
        private readonly EmbeddingPause $embeddingPause,
        private readonly TranslatorInterface $translator,
        private readonly IndexerLinks $indexerLinks,
    ) {
    }

    /**
     * Pauses or resumes the search index updates (a lot of work on books, then one populate).
     */
    #[Route('/search-index', name: 'app_instance_configuration_search_index', methods: ['POST'])]
    public function searchIndex(Request $request): Response
    {
        if (!$this->isGranted('ROLE_ADMIN')) {
            throw $this->createAccessDeniedException();
        }
        if (!$this->isCsrfTokenValid('search_index', $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token');
        }
        if ($request->getPayload()->getString('action') === 'pause') {
            $this->embeddingPause->pause();
            $this->addFlash('warning', 'search-index.paused-flash');
        } else {
            $this->embeddingPause->resume();
            $this->addFlash('warning', $this->translator->trans('search-index.resumed-flash', ['command' => 'bin/console '.EmbeddingPause::POPULATE_COMMAND]));
        }

        $back = $request->headers->get('referer');

        return $back !== null && str_starts_with($back, $request->getSchemeAndHttpHost()) ? $this->redirect($back) : $this->redirectToRoute('app_instance_configuration_index');
    }

    /**
     * Where the links of the missing books search: the addresses of Prowlarr and Jackett.
     */
    #[Route('/indexers', name: 'app_instance_configuration_indexers', methods: ['POST'])]
    public function indexers(Request $request): Response
    {
        if (!$this->isGranted('ROLE_ADMIN')) {
            throw $this->createAccessDeniedException();
        }
        if (!$this->isCsrfTokenValid('indexers', $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token');
        }
        foreach (IndexerLinks::SERVICES as $setting => $service) {
            try {
                $this->indexerLinks->configure($setting, $request->getPayload()->getString($setting));
            } catch (\InvalidArgumentException) {
                $this->addFlash('danger', $this->translator->trans('indexers.invalid', ['name' => $service['name']]));

                return $this->redirectToRoute('app_instance_configuration_index', ['_fragment' => 'indexers']);
            }
        }
        $this->addFlash('success', 'indexers.saved');

        return $this->redirectToRoute('app_instance_configuration_index', ['_fragment' => 'indexers']);
    }

    #[Route('', name: 'app_instance_configuration_index', methods: ['GET'])]
    public function index(): Response
    {
        if (!$this->isGranted('ROLE_ADMIN')) {
            throw $this->createAccessDeniedException();
        }
        $documentedParams = [
            'ALLOW_BOOK_RELOCATION' => 'Allow book relocation',
            'BOOK_FOLDER_NAMING_FORMAT' => '{authorFirst}/{author}/{serie}/{title}',
            'BOOK_FILE_NAMING_FORMAT' => '{serie}-{serieIndex}-{title}',
            'KOBO_PROXY_ENABLED' => 'Is the Kobo proxy enabled?',
            'KOBO_PROXY_USE_EVERYWHERE' => 'Use the Kobo proxy everywhere.',
            'KOBO_API_URL' => 'Url of the Kobo API. See the kobo instructions for more information',
            'KOBO_IMAGE_API_URL' => 'Url of the Kobo Image API. See the kobo instructions for more information',
            'KEPUBIFY_BIN' => 'Path to kepubify binary',
            'KOBO_READINGSERVICES_URL' => 'Url of the Kobo Reading Services. See the kobo instructions for more information',
            'TYPESENSE_KEY' => 'Typesense API key',
            'TYPESENSE_URL' => 'Typesense URL',
            'MAILER_DSN' => 'Mailer DSN for sending ebooks to e-readers (e.g., smtp://user:pass@smtp.example.com:587)',
            'SMTP_FROM_EMAIL' => 'Default "from" email address for sent emails',
            'SMTP_FROM_NAME' => 'Default "from" name for sent emails',
            'SMTP_MAX_FILE_SIZE' => 'Maximum file size in MB for email attachments (default: 25)',
        ];
        foreach ($documentedParams as $key => $value) {
            $paramValue = $this->parameterBagInterface->has($key) ? $this->parameterBagInterface->get($key) : null;
            // Hide sensitive parts of MAILER_DSN for security
            if ($key === 'MAILER_DSN' && $paramValue !== null && is_string($paramValue)) {
                // Hide password in DSN format: smtp://user:pass@host
                $paramValue = preg_replace('/:\/\/[^:]+:([^@]+)@/', '://***:***@', $paramValue);
            }
            $documentedParams[$key] = [
                'value' => $paramValue,
                'description' => $value,
            ];
        }

        return $this->render('instance_configuration/index.html.twig', [
            'documentedParams' => $documentedParams,
            'hasEmbedding' => $this->parameterBagInterface->has('TYPESENSE_EMBED_MODEL') && is_string($model = $this->parameterBagInterface->get('TYPESENSE_EMBED_MODEL')) && trim($model) !== '',
            'indexers' => IndexerLinks::SERVICES,
            'indexerAddresses' => $this->indexerLinks->addresses(),
            'indexPaused' => $this->embeddingPause->isPaused(),
            'indexStale' => $this->embeddingPause->isStale(),
            'populateCommand' => 'bin/console '.EmbeddingPause::POPULATE_COMMAND,
        ]);
    }
}
