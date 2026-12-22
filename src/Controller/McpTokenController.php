<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\McpToken;
use App\Entity\User;
use App\Repository\McpTokenRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Tokens letting MCP clients (Claude, ChatGPT, IDEs…) act on the library as the current user.
 */
#[Route('/mcp-token')]
final class McpTokenController extends AbstractController
{
    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    #[Route('/new', name: 'app_mcp_token_new', methods: ['POST'])]
    public function new(Request $request): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User || !$this->isCsrfTokenValid('mcp_token_new', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $name = mb_substr(trim($request->request->getString('name')), 0, 100);
        $plain = bin2hex(random_bytes(32));
        $this->entityManager->persist(new McpToken($user, $name !== '' ? $name : 'MCP client', McpTokenRepository::hashToken($plain)));
        $this->entityManager->flush();

        // Shown once: only its hash is stored
        $this->addFlash('mcp_token_created', $plain);

        return $this->redirectToRoute('app_user_profile', ['tab' => 'mcp'], Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id}/delete', name: 'app_mcp_token_delete', methods: ['POST'])]
    public function delete(McpToken $token, Request $request): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User || $token->getUser()->getId() !== $user->getId() || !$this->isCsrfTokenValid('mcp_token_delete_'.$token->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $this->entityManager->remove($token);
        $this->entityManager->flush();

        return $this->redirectToRoute('app_user_profile', ['tab' => 'mcp'], Response::HTTP_SEE_OTHER);
    }
}
