<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\Library;
use App\Entity\User;
use App\Library\Libraries;
use App\Metadata\Tags\TagCatalog;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class UserType extends AbstractType
{
    public function __construct(private readonly TagCatalog $tagCatalog, private readonly Libraries $libraries, private readonly UrlGeneratorInterface $router)
    {
    }

    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('username')
            ->add('roles', ChoiceType::class, [
                'choices' => [
                    'user.form.roles.user' => 'ROLE_USER',
                    'user.form.roles.admin' => 'ROLE_ADMIN',
                ],
                'multiple' => true,
                'expanded' => true,
                'label' => 'user.form.roles',
            ])
            // Readers limited to some tags (BookAccess)
            ->add('allowedTagsString', TextType::class, [
                'required' => false,
                'help' => 'user.form.allowedtags-help',
                'autocomplete' => true,
                'autocomplete_url' => $this->router->generate('app_autocomplete_group', ['type' => 'tags', 'create' => 0, 'parents' => 1]),
            ])
            ->add('allowedWithoutKind', ChoiceType::class, [
                'required' => false,
                'help' => 'user.form.allowedwithoutkind-help',
                'placeholder' => '—',
                'choices' => array_column($this->tagCatalog->kinds(), 'id', 'name'),
                'choice_translation_domain' => false,
            ])
            // Readers limited to some libraries (BookAccess)
            ->add('allowedLibraries', ChoiceType::class, [
                'required' => false,
                'multiple' => true,
                'expanded' => true,
                'help' => 'user.form.allowedlibraries-help',
                'choices' => array_reduce($this->libraries->all(), static fn (array $choices, Library $library): array => $choices + [$library->getName() => $library->getId()], []),
                'choice_translation_domain' => false,
            ])
            ->add('language', ChoiceType::class, [
                'choices' => [
                    'user.form.language.english' => 'en',
                    'user.form.language.french' => 'fr',
                ],
            ])
            ->add('plainPassword', PasswordType::class, [
                'mapped' => false,
                'required' => false,
                'help' => 'user.form.leave-blank-to-keep-current-password',
            ])
        ;
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => User::class,
            'label_translation_prefix' => 'user.form.',
        ]);
    }
}
