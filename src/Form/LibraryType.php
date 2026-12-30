<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\Library;
use App\Library\Storage\StorageType;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\UrlType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<Library>
 */
class LibraryType extends AbstractType
{
    public function __construct(
        #[Autowire(param: 'BOOK_FOLDER_NAMING_FORMAT')]
        private readonly string $folderFormat,
        #[Autowire(param: 'BOOK_FILE_NAMING_FORMAT')]
        private readonly string $fileFormat,
    ) {
    }

    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $library = $builder->getData();
        $hasSecret = $library instanceof Library && $library->getSecretKey() !== null;
        // Shown for one type of storage only (library_form_controller.js)
        $s3 = ['data-library-form-target' => 'field', 'data-type' => StorageType::S3->value];

        $builder
            ->add('name', TextType::class)
            ->add('type', EnumType::class, [
                'class' => StorageType::class,
                'choice_label' => static fn (StorageType $type): string => 'library.type.'.$type->value,
                'label_translation_prefix' => '',
                'attr' => ['data-library-form-target' => 'type', 'data-action' => 'library-form#update'],
            ])
            ->add('path', TextType::class, ['required' => false, 'empty_data' => '', 'help' => 'library.form.path-help'])
            ->add('endpoint', UrlType::class, ['required' => false, 'default_protocol' => 'https', 'help' => 'library.form.endpoint-help', 'row_attr' => $s3, 'attr' => ['placeholder' => 'https://s3.example.com']])
            ->add('region', TextType::class, ['required' => false, 'row_attr' => $s3, 'attr' => ['placeholder' => 'us-east-1']])
            ->add('bucket', TextType::class, ['required' => false, 'row_attr' => $s3])
            ->add('pathStyle', CheckboxType::class, ['required' => false, 'help' => 'library.form.pathstyle-help', 'row_attr' => $s3])
            ->add('accessKey', TextType::class, ['required' => false, 'row_attr' => $s3, 'attr' => ['autocomplete' => 'off']])
            // Never sent back to the browser: empty keeps the one saved
            ->add('plainSecretKey', PasswordType::class, [
                'mapped' => false,
                'required' => false,
                'help' => $hasSecret ? 'library.form.plainsecretkey-keep' : 'library.form.plainsecretkey-help',
                'row_attr' => $s3,
                'attr' => ['autocomplete' => 'new-password', 'placeholder' => $hasSecret ? '••••••••' : ''],
            ])
            ->add('folderFormat', TextType::class, ['required' => false, 'attr' => ['placeholder' => $this->folderFormat]])
            ->add('fileFormat', TextType::class, ['required' => false, 'attr' => ['placeholder' => $this->fileFormat]])
            ->add('serieFolderFormat', TextType::class, ['required' => false, 'help' => 'library.form.serieformat-help'])
            ->add('serieFileFormat', TextType::class, ['required' => false])
            ->add('relocation', CheckboxType::class, ['required' => false, 'help' => 'library.form.relocation-help'])
        ;
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Library::class,
            'label_translation_prefix' => 'library.form.',
        ]);
    }
}
