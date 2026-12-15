<?php

declare(strict_types=1);

namespace App\Controller\Kobo;

use App\Entity\KoboDevice;
use App\Entity\User;
use App\Form\KoboType;
use App\Kobo\DeviceConfig\KoboConfigPatcher;
use App\Repository\KoboDeviceRepository;
use Devdot\Monolog\Parser;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/user/kobo')]
class KoboDeviceController extends AbstractController
{
    private const int LOG_RECORDS_SHOWN = 200;
    private const int LOG_BYTES_READ = 4 * 1024 * 1024;

    public function __construct(
        #[Autowire(param: 'kernel.logs_dir')]
        protected string $kernelLogsDir,
        #[Autowire(param: 'kernel.environment')]
        protected string $kernelEnvironment,
        private readonly KoboDeviceRepository $koboDeviceRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly KoboConfigPatcher $patcher,
        private readonly TranslatorInterface $translator,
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

    /**
     * Takes the device's "Kobo eReader.conf" and returns it set up for Biblioteca (or back to the Kobo store).
     */
    #[Route('/{id}/config', name: 'app_kobodevice_user_config', methods: ['POST'])]
    public function config(Request $request, KoboDevice $koboDevice): Response
    {
        if (!$this->isGranted('EDIT', $koboDevice)) {
            throw $this->createAccessDeniedException('You don\'t have permission to edit this koboDevice');
        }
        $back = $this->redirectToRoute('app_kobodevice_user_edit', ['id' => $koboDevice->getId()]);
        if (!$this->isCsrfTokenValid('kobo_config'.$koboDevice->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('danger', $this->translator->trans('kobo.config.invalid-token'));

            return $back;
        }

        $file = $request->files->get('config');
        $content = $file instanceof UploadedFile && $file->isValid() && $file->getSize() < 1024 * 1024 ? (string) file_get_contents($file->getPathname()) : '';
        if (!KoboConfigPatcher::looksLikeKoboConfig($content)) {
            $this->addFlash('danger', $this->translator->trans('kobo.config.not-a-kobo-config'));

            return $back;
        }

        $apiBase = $this->generateUrl('kobo_api_endpoint', ['accessKey' => $koboDevice->getAccessKey()], UrlGeneratorInterface::ABSOLUTE_URL);
        $content = $request->request->get('target') === 'kobo'
            ? $this->patcher->restoreKoboStore($content, $apiBase)
            : $this->patcher->connectToBiblioteca($content, $apiBase, $this->generateUrl('app_dashboard', [], UrlGeneratorInterface::ABSOLUTE_URL));

        return new Response($content, Response::HTTP_OK, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, 'Kobo eReader.conf'),
        ]);
    }

    #[Route('/{id}/reset-sync-token', name: 'app_kobodevice_reset_sync_token', methods: ['POST'])]
    public function resetSyncToken(Request $request, KoboDevice $koboDevice): Response
    {
        if (!$this->isGranted('EDIT', $koboDevice)
            || !$this->isCsrfTokenValid('kobo_reset_sync_token'.$koboDevice->getId(), $request->request->getString('_token'))) {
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

        // A day of synchronisation can log thousands of large records: read the end of the file, show the latest ones
        $records = [];
        $truncated = false;
        $file = $this->kernelLogsDir.'/kobo.'.$this->kernelEnvironment.'-'.date('Y-m-d').'.log';
        try {
            $tail = $this->readEnd($file, self::LOG_BYTES_READ, $truncated);
            if ($tail !== '') {
                $records = iterator_to_array((new Parser())->parse($tail)?->get() ?? [], false);
            }
        } catch (\Exception $e) {
            $this->addFlash('warning', $e->getMessage());
        }
        $truncated = $truncated || count($records) > self::LOG_RECORDS_SHOWN;
        $records = array_slice(array_reverse($records), 0, self::LOG_RECORDS_SHOWN);

        return $this->render('kobodevice_user/logs.html.twig', [
            'records' => $records,
            'truncated' => $truncated,
        ]);
    }

    /**
     * The last bytes of a file, from the start of a line ('' when there is no file).
     */
    private function readEnd(string $file, int $bytes, bool &$truncated): string
    {
        if (!is_file($file)) {
            return '';
        }
        $handle = fopen($file, 'r');
        if ($handle === false) {
            return '';
        }
        $size = (int) filesize($file);
        $truncated = $size > $bytes;
        if ($truncated) {
            fseek($handle, $size - $bytes);
        }
        $content = (string) stream_get_contents($handle);
        fclose($handle);
        if ($truncated) {
            $newline = strpos($content, "\n");
            $content = $newline === false ? '' : substr($content, $newline + 1);
        }

        return $content;
    }
}
