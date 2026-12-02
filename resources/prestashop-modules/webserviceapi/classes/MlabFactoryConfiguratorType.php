<?php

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
                'Pettorina su misura' => MlabFactoryConfigurator::TYPE_MADE_TO_MEASURE_HARNESS,
            ),
            'required' => true,
            'help' => 'La scelta pettorina aggiunge il tipo nel JSON; i dati del configuratore esistente restano invariati.',
        ));
        $builder->add('configurator_active', CheckboxType::class, array(
            'label' => 'Configuratore attivo',
            'required' => false,
            'help' => 'La pettorina può essere attivata solo quando colori, immagine guida, unità, limiti delle quattro misure e impostazioni tariffarie sono completi.',
        ));
        $builder->add('configurator_json', TextareaType::class, array(
            'label' => 'Configurazione JSON',
            'required' => false,
            'empty_data' => '',
            'help' => 'Pettorina: colors è un array di colori esadecimali; guideImageUrl, unit, measurements (neck, torso, chest, length con min, max e step) e pricing sono configurabili per prodotto. I valori commerciali sono definiti nella specifica tariffaria.',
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
