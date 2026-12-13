<?php

declare(strict_types=1);

namespace App\Controller\Kobo;

use App\Entity\KoboDevice;
use App\Entity\User;
use App\Form\KoboType;
use App\Repository\KoboDeviceRepository;
use Devdot\Monolog\Parser;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;

#[Route('/user/kobo')]
class KoboDeviceController extends AbstractController
{
    public function __construct(
        #[Autowire(param: 'kernel.logs_dir')]
        protected string $kernelLogsDir,
        #[Autowire(param: 'kernel.environment')]
        protected string $kernelEnvironment,
        private readonly KoboDeviceRepository $koboDeviceRepository,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('/', name: 'app_kobodevice_user_index', methods: ['GET'])]
    public function index(): Response
    {
        $user = $this->getUser();
        if (!$user instanceof UserInterface) {
            throw $this->createAccessDeniedException();
        }

        // Access keys are credentials: only admins see the devices of others
        return $this->render('kobodevice_user/index.html.twig', [
            'kobos' => $this->isGranted('ROLE_ADMIN') ? $this->koboDeviceRepository->findAll() : $this->koboDeviceRepository->findBy(['user' => $user]),
        ]);
    }

    #[Route('/new', name: 'app_kobodevice_user_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }
        $koboDevice = new KoboDevice();
        $koboDevice->setUser($user);

        if (!$this->isGranted('CREATE', $koboDevice)) {
            throw $this->createAccessDeniedException();
        }

        $form = $this->createForm(KoboType::class, $koboDevice);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->entityManager->persist($koboDevice);
            $this->entityManager->flush();

            return $this->redirect($request->headers->get('referer') ?? '/');
        }

        return $this->render('kobodevice_user/new.html.twig', [
            'kobo' => $koboDevice,
            'form' => $form,
        ]);
    }

    #[Route('/{id}/edit', name: 'app_kobodevice_user_edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, KoboDevice $koboDevice): Response
    {
        if (!$this->isGranted('EDIT', $koboDevice)) {
            throw $this->createAccessDeniedException('You don\'t have permission to edit this koboDevice');
        }

        $form = $this->createForm(KoboType::class, $koboDevice, ['show_last_sync_token' => true]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->entityManager->flush();

            return $this->redirect($request->headers->get('referer') ?? '/');
        }

        return $this->render('kobodevice_user/edit.html.twig', [
            'kobo' => $koboDevice,
            'form' => $form,
        ]);
    }

    #[Route('/{id}/reset-sync-token', name: 'app_kobodevice_reset_sync_token')]
    public function resetSyncToken(Request $request, KoboDevice $koboDevice): Response
    {
        if (!$this->isGranted('EDIT', $koboDevice)) {
            throw $this->createAccessDeniedException('You don\'t have permission to edit this koboDevice');
        }

        $koboDevice->setLastSyncToken(null);
        $this->entityManager->flush();

        return $this->redirect($request->headers->get('referer') ?? '/');
    }

    #[Route('/{id}', name: 'app_kobodevice_user_delete', methods: ['POST'])]
    public function delete(Request $request, KoboDevice $koboDevice): Response
    {
        if (!$this->isGranted('DELETE', $koboDevice)) {
            throw $this->createAccessDeniedException();
        }

        if ($this->isCsrfTokenValid('delete'.$koboDevice->getId(), (string) $request->request->get('_token'))) {
            $this->entityManager->remove($koboDevice);
            $this->entityManager->flush();
        }

        return $this->redirectToRoute('app_dashboard', [], Response::HTTP_SEE_OTHER);
    }

    #[Route('/logs', name: 'app_kobodevice_user_logs', methods: ['GET'])]
    public function logs(): Response
    {
        if (!$this->getUser() instanceof UserInterface) {
            throw $this->createAccessDeniedException();
        }

        $records = [];

        try {
            $parser = new Parser($this->kernelLogsDir.'/kobo.'.$this->kernelEnvironment.'-'.date('Y-m-d').'.log');

            $records = $parser->get();
        } catch (\Exception $e) {
            $this->addFlash('warning', $e->getMessage());
        }

        return $this->render('kobodevice_user/logs.html.twig', [
            'records' => $records,
        ]);
    }
}
