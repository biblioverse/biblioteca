<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/configuration')]
final class InstanceConfigurationController extends AbstractController
{
    public function __construct(private readonly ParameterBagInterface $parameterBagInterface)
    {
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
        ]);
    }
}
