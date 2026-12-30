<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Library;
use App\Entity\User;
use App\Form\ProfileType;
use App\Form\UserType;
use App\Library\Libraries;
use App\Repository\McpTokenRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/user')]
class UserController extends AbstractController
{
    public function __construct(private readonly UserPasswordHasherInterface $passwordHasher, private readonly UserRepository $userRepository, private readonly Security $security, private readonly RequestStack $requestStack, private readonly EntityManagerInterface $entityManager, private readonly McpTokenRepository $mcpTokenRepository, private readonly Libraries $libraries)
    {
    }

    #[Route('/', name: 'app_user_index', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function index(): Response
    {
        return $this->render('user/index.html.twig', [
            'users' => $this->userRepository->findAll(),
            'libraries' => array_reduce($this->libraries->all(), static fn (array $names, Library $library): array => $names + [(int) $library->getId() => $library->getName()], []),
        ]);
    }

    #[Route('/profile', name: 'app_user_profile')]
    public function profile(Request $request): Response
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            throw new \RuntimeException('User must be an instance of User');
        }
        $form = $this->createForm(ProfileType::class, $user);

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $plainPassword = $form->get('plainPassword')->getData();
            if ($plainPassword !== null && !is_string($plainPassword)) {
                throw new \RuntimeException('Password must be a string');
            }

            if ($plainPassword !== null && trim($plainPassword) !== '') {
                $user->setPassword($this->passwordHasher->hashPassword(
                    $user,
                    $plainPassword
                ));
            }

            $this->entityManager->persist($user);
            $this->entityManager->flush();

            $this->requestStack->getSession()->set('_locale', $user->getLanguage());

            $this->addFlash('success', 'Profile updated successfully');

            return $this->redirectToRoute('app_user_profile', [], Response::HTTP_SEE_OTHER);
        }

        $opds = $user->getOpdsAccesses()->first();

        if ($opds === false) {
            $opds = null;
        }

        return $this->render('user/profile.html.twig', [
            'form' => $form->createView(),
            'opds_access' => $opds,
            'user' => $user,
            'tab' => $request->query->getString('tab', 'profile'),
            'mcp_tokens' => $this->mcpTokenRepository->findByUser($user),
        ]);
    }

    #[Route('/new', name: 'app_user_new', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function new(Request $request): Response
    {
        $user = new User();
        $form = $this->createForm(UserType::class, $user);
        $form->add('plainPassword', PasswordType::class, [
            'mapped' => false,
            'required' => true,
            'help' => 'Required for new users',
        ]);

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $plainPassword = $form->get('plainPassword')->getData();
            if (!is_string($plainPassword)) {
                throw new \RuntimeException('Password must be a string');
            }
            $user->setPassword($this->passwordHasher->hashPassword(
                $user,
                $plainPassword
            ));
            $this->entityManager->persist($user);
            $this->entityManager->flush();

            return $this->redirectToRoute('app_user_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('user/new.html.twig', [
            'user' => $user,
            'form' => $form,
        ]);
    }

    #[Route('/{id}/edit', name: 'app_user_edit', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function edit(Request $request, User $user): Response
    {
        $form = $this->createForm(UserType::class, $user);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $plainPassword = $form->get('plainPassword')->getData();

            if ($plainPassword !== null) {
                if (!is_string($plainPassword)) {
                    throw new \RuntimeException('Password must be a string');
                }
                $user->setPassword($this->passwordHasher->hashPassword(
                    $user,
                    $plainPassword
                ));
            }

            $this->entityManager->flush();

            return $this->redirectToRoute('app_user_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('user/edit.html.twig', [
            'user' => $user,
            'form' => $form,
        ]);
    }
}
