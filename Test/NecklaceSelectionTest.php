<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
require_once __DIR__ . '/../resources/prestashop-modules/webserviceapi/classes/MlabNecklaceQuote.php';

final class NecklaceSelectionTest extends TestCase
{
    private function config(): stdClass
    {
        return json_decode(file_get_contents(__DIR__ . '/../docs/examples/necklace-configurator.json'));
    }

    private function selection(): array
    {
        return ['combinationId' => 102, 'charms' => ['heart', 'paw'], 'tagShape' => 'bone', 'letteringType' => 'silver', 'name' => '  Chloé  '];
    }

    public function test_permutations_and_repetitions_are_canonical(): void
    {
        $first = $this->selection(); $second = $first;
        $second['charms'] = ['paw', 'heart'];
        $canonical = MlabNecklaceQuote::validateSelection($this->config(), $first);
        self::assertSame($canonical, MlabNecklaceQuote::validateSelection($this->config(), $second));
        self::assertSame('Chloé', $canonical['name']);
        self::assertSame(1, $canonical['quantity']);
        foreach ([0, 2, 4, 6] as $count) {
            $selection = $first;
            $selection['charms'] = array_fill(0, $count, 'paw');
            $selection['combinationId'] = 101 + intdiv($count, 2);
            self::assertCount($count, MlabNecklaceQuote::validateSelection($this->config(), $selection)['charms']);
        }
    }

    public function test_unicode_limit_is_configurable_and_counts_characters(): void
    {
        $config = $this->config(); $config->nameMaxLength = 3;
        $selection = $this->selection(); $selection['name'] = '愛é犬';
        self::assertSame('愛é犬', MlabNecklaceQuote::validateSelection($config, $selection)['name']);
        $selection['name'] .= 'a';
        $this->expectException(MlabFactoryApiException::class);
        MlabNecklaceQuote::validateSelection($config, $selection);
    }

    public static function invalidInputs(): array
    {
        return [
            ['charms', ['paw']], ['charms', array_fill(0, 3, 'paw')], ['charms', array_fill(0, 5, 'paw')],
            ['charms', array_fill(0, 8, 'paw')], ['charms', ['missing', 'paw']], ['charms', [1, 'paw']],
            ['charms', [['id' => 'paw', 'price' => 0], 'paw']], ['charms', ['a' => 'paw', 'b' => 'paw']],
            ['charms', null], ['charms', 'paw'], ['combinationId', 101], ['combinationId', 999], ['combinationId', '102'],
            ['tagShape', 'wrong'], ['tagShape', null], ['letteringType', null], ['letteringType', 'wrong'],
            ['name', ''], ['name', '  '], ['name', null], ['name', ['name']], ['name', "x\x00y"], ['name', '<b>Fido</b>'],
            ['name', str_repeat('é', 21)], ['name', "\xC3\x28"], ['quantity', 0], ['quantity', -1],
            ['quantity', null], ['quantity', 1.5], ['quantity', '2'], ['quantity', 1000001], ['price', 0], ['baseCents', 1],
            ['promotionalPriceEur', 0], ['catalog', []], ['customerId', 1], ['id_shop', 2], ['id_cart', 1], ['currency', 'EUR'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidInputs')]
    public function test_manipulated_or_invalid_fields_are_rejected(string $field, mixed $value): void
    {
        $selection = $this->selection(); $selection[$field] = $value;
        try {
            MlabNecklaceQuote::validateSelection($this->config(), $selection);
            self::fail('Invalid selection was accepted.');
        } catch (MlabFactoryApiException $error) {
            self::assertSame(422, $error->getStatusCode());
            self::assertSame('invalid_necklace_configuration', $error->getDetails()['code']);
        }
    }

    public function test_tag_and_name_remain_required_without_charms(): void
    {
        foreach (['tagShape', 'letteringType', 'name'] as $field) {
            $selection = $this->selection(); $selection['charms'] = []; $selection['combinationId'] = 101;
            unset($selection[$field]);
            try {
                MlabNecklaceQuote::validateSelection($this->config(), $selection);
                self::fail('Missing choice accepted.');
            } catch (MlabFactoryApiException $error) { self::assertSame(422, $error->getStatusCode()); }
        }
    }
}
