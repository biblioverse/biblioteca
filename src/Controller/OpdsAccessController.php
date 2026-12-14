<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\OpdsAccess;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/opds-access')]
final class OpdsAccessController extends AbstractController
{
    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    #[Route('/new', name: 'app_opds_access_new', methods: ['GET', 'POST'])]
    public function new(): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }
        $opdsAccess = new OpdsAccess($user);
        $opdsAccess->setToken(bin2hex(random_bytes(16)));
        $this->entityManager->persist($opdsAccess);
        $this->entityManager->flush();
        $this->addFlash('success', 'New OPDS access created');

        return $this->redirectToRoute('app_user_profile', [], Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id}', name: 'app_opds_access_delete', methods: ['POST'])]
    public function delete(Request $request, OpdsAccess $opdsAccess): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User || $opdsAccess->getUser()?->getId() !== $user->getId()
            || !$this->isCsrfTokenValid('opds_access_delete_'.$opdsAccess->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $this->entityManager->remove($opdsAccess);
        $this->entityManager->flush();

        $this->addFlash('success', 'OPDS access deleted');

        return $this->redirectToRoute('app_user_profile', [], Response::HTTP_SEE_OTHER);
    }
}
