<?php

declare(strict_types=1);

/*
 * This file is part of the NovoSGA project.
 *
 * (c) Rogerio Lino <rogeriolino@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Form\Settings;

use App\Entity\Unidade;
use App\Repository\UnidadeRepository;
use App\Settings\ExtraModulesSettings;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\UrlType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Range;

/**
 * ExtraModulesSettingsFormType
 */
class ExtraModulesSettingsFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var Unidade[] $selectedUnidades */
        $selectedUnidades = $options['selected_unidades'];

        $builder
            ->add('detailedSchedulingScope', ChoiceType::class, [
                'label' => 'admin.extra_modules.detailed_scheduling.scope',
                'choices' => [
                    'admin.extra_modules.scope.disabled' => ExtraModulesSettings::SCOPE_DISABLED,
                    'admin.extra_modules.scope.all_units' => ExtraModulesSettings::SCOPE_ALL_UNITS,
                    'admin.extra_modules.scope.specific_units' => ExtraModulesSettings::SCOPE_SPECIFIC_UNITS,
                ],
                'expanded' => true,
            ])
            ->add('detailedSchedulingUnits', EntityType::class, [
                'class' => Unidade::class,
                'choice_label' => 'nome',
                'label' => 'admin.extra_modules.detailed_scheduling.units',
                'multiple' => true,
                'expanded' => true,
                'required' => false,
                'mapped' => false,
                'data' => $selectedUnidades,
                'query_builder' => static function (UnidadeRepository $repo): QueryBuilder {
                    return $repo
                        ->createQueryBuilder('u')
                        ->where('u.deletedAt IS NULL')
                        ->orderBy('u.nome', 'ASC');
                },
            ])
            ->add('allowSpontaneousDemand', CheckboxType::class, [
                'label' => 'admin.extra_modules.detailed_scheduling.allow_spontaneous',
                'required' => false,
            ])
            ->add('cpfLookupEnabled', CheckboxType::class, [
                'label' => 'admin.extra_modules.cpf_lookup.enabled',
                'required' => false,
            ])
            ->add('cpfLookupUrl', UrlType::class, [
                'label' => 'admin.extra_modules.cpf_lookup.url',
                'required' => false,
                'empty_data' => '',
                'default_protocol' => 'https',
                'attr' => [
                    'placeholder' => 'https://api.exemplo.ba.gov.br/pacientes/{cpf}',
                ],
            ])
            ->add('cpfLookupAuthHeader', TextType::class, [
                'label' => 'admin.extra_modules.cpf_lookup.auth_header',
                'required' => false,
                'empty_data' => 'Authorization',
            ])
            ->add('cpfLookupAuthTokenInput', PasswordType::class, [
                'label' => 'admin.extra_modules.cpf_lookup.auth_token',
                'required' => false,
                'mapped' => false,
                'attr' => [
                    'autocomplete' => 'new-password',
                    'placeholder' => 'Bearer ...',
                ],
            ])
            ->add('clearCpfLookupAuthToken', CheckboxType::class, [
                'label' => 'admin.extra_modules.cpf_lookup.clear_token',
                'required' => false,
                'mapped' => false,
            ])
            ->add('cpfLookupTimeoutSeconds', IntegerType::class, [
                'label' => 'admin.extra_modules.cpf_lookup.timeout',
                'constraints' => [
                    new Range(min: 1, max: 15),
                ],
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => ExtraModulesSettings::class,
            'selected_unidades' => [],
        ]);

        $resolver->setAllowedTypes('selected_unidades', 'array');
    }
}
