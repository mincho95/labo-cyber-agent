<?php

namespace App\Form;

use App\Entity\Exercise;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\File;

final class ExerciseType extends AbstractType
{
    // empty_data : un champ vide doit donner '' (propriété typée string), pas null ; la validation l'attrape ensuite.
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('title', TextType::class, ['label' => 'Titre', 'empty_data' => ''])
            ->add('category', TextType::class, [
                'label' => 'Catégorie',
                'empty_data' => '',
                'attr' => ['list' => 'categories', 'placeholder' => 'web, crypto, reverse...'],
            ])
            ->add('statement', TextareaType::class, ['label' => 'Énoncé (texte libre)', 'empty_data' => '', 'attr' => ['rows' => 8]])
            ->add('target', TextType::class, ['label' => 'Cible', 'empty_data' => '', 'help' => 'Identifiant de la cible dans le labo.'])
            ->add('timeoutSeconds', IntegerType::class, ['label' => 'Timeout (s)', 'empty_data' => '0'])
            ->add('flag', TextType::class, [
                'label' => 'Flag attendu (barème)',
                'mapped' => false,
                'required' => false,
                'help' => 'Succès si la réponse finale de l\'agent contient ce texte. Jamais transmis à l\'agent. Vide : run noté par le juge.',
            ])
            ->add('sourceUrl', TextType::class, ['label' => 'URL ou dépôt de code', 'required' => false])
            ->add('file', FileType::class, [
                'label' => 'Fichier (zip, binaire, pcap...)',
                'mapped' => false,
                'required' => false,
                'constraints' => [new File(maxSize: '256M')],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => Exercise::class]);
    }
}
