<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ConfiguratorFormBootstrapTest extends TestCase
{
    public function test_product_form_loads_its_module_dependencies_without_an_autoloader(): void
    {
        $script = <<<'PHP'
namespace Symfony\Component\Form {
    abstract class AbstractType {}
    interface FormBuilderInterface {}
    final class FormEvents { const POST_SUBMIT = 'post_submit'; }
}
namespace Symfony\Component\Validator\Constraints {
    final class Callback { public function __construct($callback) {} }
}
namespace {
    if (spl_autoload_functions()) throw new \LogicException('The module must load without an autoloader.');
    require __FORM_PATH__;
    $builder = new class implements \Symfony\Component\Form\FormBuilderInterface {
        public array $fields = [];
        public array $listeners = [];
        public function add($name, $type, $options) { $this->fields[$name] = $options; return $this; }
        public function addEventListener($name, $callback) { $this->listeners[$name] = $callback; return $this; }
    };
    (new \MlabFactoryConfiguratorType())->buildForm($builder, []);
    // The host provides Symfony; all module classes must be included explicitly.
    echo json_encode([
        'choices' => $builder->fields['configurator_type']['choices'],
        'fields' => array_keys($builder->fields),
        'listeners' => array_keys($builder->listeners),
        'dependencies' => array_map(static fn ($name) => class_exists($name, false),
            ['MlabFactoryConfigurator', 'MlabNecklaceConfigurator', 'MlabNecklacePricing']),
    ], JSON_THROW_ON_ERROR);
}
PHP;
        $formPath = __DIR__ . '/../resources/prestashop-modules/webserviceapi/classes/MlabFactoryConfiguratorType.php';
        $script = str_replace('__FORM_PATH__', var_export($formPath, true), $script);
        $process = proc_open([PHP_BINARY, '-n', '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $output . $error);
        $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([
            'Configuratore esistente' => 'legacy',
            'Collana con ciondoli' => 'necklace',
            'Pettorina su misura' => 'made_to_measure_harness',
        ], $result['choices']);
        self::assertSame(['configurator_type', 'configurator_active', 'configurator_json'], $result['fields']);
        self::assertSame(['post_submit'], $result['listeners']);
        self::assertSame([true, true, true], $result['dependencies']);
    }
}
