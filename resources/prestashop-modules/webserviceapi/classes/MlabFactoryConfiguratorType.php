<?php

require_once __DIR__ . '/MlabFactoryConfigurator.php';

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Validator\Constraints\Callback;

/** A compound form at product root level is rendered as a tab in PrestaShop 8.1+. */
class MlabFactoryConfiguratorType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options)
    {
        $builder->add('configurator_type', ChoiceType::class, array(
            'label' => 'Tipo di configuratore',
            'choices' => array(
                'Configuratore esistente' => MlabFactoryConfigurator::TYPE_LEGACY,
                'Collana con ciondoli' => MlabFactoryConfigurator::TYPE_NECKLACE,
                'Pettorina su misura' => MlabFactoryConfigurator::TYPE_MADE_TO_MEASURE_HARNESS,
            ),
            'required' => true,
            'help' => 'Scegli il tipo di configuratore per questo prodotto e negozio.',
        ));
        $builder->add('configurator_active', CheckboxType::class, array(
            'label' => 'Configuratore attivo',
            'required' => false,
            'help' => 'Per attivare il configuratore completa il JSON richiesto dal tipo selezionato.',
        ));
        $builder->add('configurator_json', TextareaType::class, array(
            'label' => 'Configurazione JSON',
            'required' => false,
            'empty_data' => '',
            'help' => 'Collana: charms (id, label, image e promotionalPriceEur facoltativo), tagShapes, letteringTypes, nameMaxLength (predefinito 20) e combinations per 0, 2, 4 e 6 ciondoli. Pettorina: colors è un array di colori esadecimali; guideImageUrl, unit, measurements (neck, torso, chest, length con min, max e step) e pricing sono configurabili per prodotto. I valori commerciali sono definiti nella specifica tariffaria.',
            'attr' => array('rows' => 16, 'spellcheck' => 'false'),
            'constraints' => array(new Callback(function ($value, $context) {
                if ($value === null || trim($value) === '') {
                    return;
                }
                json_decode($value);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    $context->buildViolation('JSON non valido: ' . json_last_error_msg())->addViolation();
                }
            })),
        ));

        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event) {
            $data = $event->getData();
            if (!is_array($data)) {
                return;
            }

            try {
                $type = $data['configurator_type'] ?? MlabFactoryConfigurator::TYPE_LEGACY;
                $jsonInput = (string) ($data['configurator_json'] ?? '');
                if ($jsonInput !== '') {
                    json_decode($jsonInput);
                    if (json_last_error() !== JSON_ERROR_NONE) {
                        return;
                    }
                }
                $json = MlabFactoryConfigurator::withType(
                    $jsonInput,
                    $type
                );
                MlabFactoryConfigurator::validateJson($json, !empty($data['configurator_active']));
            } catch (InvalidArgumentException $exception) {
                $event->getForm()->addError(new FormError($exception->getMessage()));
            }
        });
    }
}
