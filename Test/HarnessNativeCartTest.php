<?php
declare(strict_types=1);
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\TestCase;

final class HarnessNativeCartTest extends TestCase
{
    private function boot(): object
    {
        require __DIR__ . '/stubs/harness-cart-runtime.php';
        require __DIR__ . '/../resources/prestashop-modules/webserviceapi/classes/MlabFactoryHarnessCart.php';
        Db::getInstance();
        return new class {
            public $active = true;
            public function getProductConfigurator($productId, $shopId = null) {
                return ['configurator_active' => $this->active && $productId === 42,
                    'configurator_json' => json_encode(['type'=>'made_to_measure_harness','colors'=>['#fff'],'guideImageUrl'=>'/guide.png',
                        'unit'=>'cm','measurements'=>array_fill_keys(['neck','torso','chest','length'],['min'=>1,'max'=>100,'step'=>1]),'pricing'=>['biothaneWidthMm'=>16]])];
            }
        };
    }
    private function line($module, int $measure = 25): array
    {
        $selection = ['color'=>'#fff','measurements'=>array_fill_keys(['neck','torso','chest','length'],$measure)];
        $quote = (new MlabFactoryHarnessQuote($module,3))->quote(42,$selection);
        return ['id_product'=>42,'quantity'=>1,'harness'=>$selection+['quoteToken'=>$quote['token']], 'notes'=>'browser note must be ignored'];
    }
    #[RunInSeparateProcess] #[PreserveGlobalState(false)]
    public function testDistinctRowsHaveTheirOwnVerifiedNativeNetAndTaxedPricesAndNotes(): void
    {
        $module=$this->boot(); $cart=new Cart(33);
        MlabFactoryHarnessCart::mutate($module,$cart,$this->line($module));
        MlabFactoryHarnessCart::mutate($module,$cart,$this->line($module,50));
        $products=$cart->getProducts();
        self::assertCount(2,$products);
        self::assertNotSame($products[0]['id_customization'],$products[1]['id_customization']);
        self::assertEquals([65,81],array_column($products,'price'));
        self::assertSame([79.3,98.82],array_column($products,'price_wt'));
        foreach($products as $line) {
            $snapshot=MlabFactoryHarnessCart::stored($cart,42,$line['id_customization']);
            self::assertStringContainsString('Collo:', $snapshot['notes']);
            self::assertSame($snapshot['notes'],MlabFactoryCartNotes::get($cart,42,$line['id_customization']));
            self::assertArrayNotHasKey('token',$snapshot);
        }
        self::assertTrue(MlabFactoryHarnessCart::validateCart($module,$cart));
    }
    #[RunInSeparateProcess] #[PreserveGlobalState(false)]
    public function testAcceptedSnapshotPersistsAfterConfigurationIsDisabledAndQuantityOnlyChanges(): void
    {
        $module=$this->boot(); $cart=new Cart(33);
        MlabFactoryHarnessCart::mutate($module,$cart,$this->line($module));
        $id=(int)$cart->getProducts()[0]['id_customization']; $before=MlabFactoryHarnessCart::stored($cart,42,$id);
        $module->active=false;
        MlabFactoryHarnessCart::mutate($module,$cart,['id_product'=>42,'id_customization'=>$id,'quantity'=>2]);
        self::assertSame(3,(int)$cart->getProducts()[0]['cart_quantity']);
        self::assertEqualsWithDelta(65,$cart->getProducts()[0]['price'],0.000001);
        self::assertSame($before,MlabFactoryHarnessCart::stored($cart,42,$id));
        self::assertTrue(MlabFactoryHarnessCart::validateCart($module,$cart));
    }
    #[RunInSeparateProcess] #[PreserveGlobalState(false)]
    public function testStoredSnapshotCannotPriceAnotherCartAndOrdinaryCustomizationsAreUntouched(): void
    {
        $module=$this->boot(); $cart=new Cart(33);
        MlabFactoryHarnessCart::mutate($module,$cart,$this->line($module));
        $id=(int)$cart->getProducts()[0]['id_customization'];
        self::assertNull(MlabFactoryHarnessCart::stored(new Cart(34),42,$id));
        $price=37.0; $params=['id_cart'=>34,'id_shop'=>3,'id_product'=>42,'id_product_attribute'=>0,'id_customization'=>$id,'id_currency'=>1,'price'=>&$price];
        MlabFactoryHarnessCart::applyPrice($params); self::assertSame(37.0,$price);
    }
    #[RunInSeparateProcess] #[PreserveGlobalState(false)]
    public function testRealControllerRollsBackNotesAndSnapshotIfNativeQuantityMutationFails(): void
    {
        $module=$this->boot();
        require __DIR__ . '/../resources/prestashop-modules/webserviceapi/controllers/front/cart.php';
        $controller=new class extends webserviceapicartModuleFrontController {
            public function run($payload) { $this->jsonPayload=$payload; return $this->handleWriteRequest(); }
            protected function handleWritePreparedRequest() {
                $payload=$this->getJsonPayload();
                MlabFactoryHarnessCart::mutate($this->module,new Cart($payload['id_cart']),$payload['products'][0]);
                return [];
            }
        };
        $controller->module=$module; $controller->context=(object)['shop'=>(object)['id'=>3]];
        Cart::$failUpdate=true;
        try { $controller->run(['id_cart'=>33,'id_guest'=>7,'products'=>[$this->line($module)]]); self::fail('Mutation succeeded'); }
        catch(MlabFactoryApiException $error) { self::assertSame(409,$error->getStatusCode()); }
        self::assertSame(0,(int)Db::getInstance()->getValue('SELECT COUNT(*) FROM ps_customization'));
        self::assertSame(0,(int)Db::getInstance()->getValue('SELECT COUNT(*) FROM ps_webserviceapi_harness_cart'));
        self::assertSame(0,(int)Db::getInstance()->getValue('SELECT COUNT(*) FROM ps_cart_product'));
    }
    #[RunInSeparateProcess] #[PreserveGlobalState(false)]
    public function testRealControllerPreservesExistingHarnessCurrencyWhenShopDefaultDiffers(): void
    {
        $module=$this->boot();
        require __DIR__ . '/../resources/prestashop-modules/webserviceapi/controllers/front/cart.php';
        $controller=new class extends webserviceapicartModuleFrontController {
            public function run($payload) { $this->jsonPayload=$payload; return $this->handleWriteRequest(); }
        };
        $controller->module=$module; $controller->context=(object)['shop'=>(object)['id'=>3,'id_shop_group'=>1]];
        Configuration::$defaultCurrency=2; Cart::$stopAfterMetadataUpdate=true;
        try { $controller->run(['id_cart'=>33,'id_guest'=>7,'products'=>[$this->line($module)]]); self::fail('Checkpoint not reached'); }
        catch(RuntimeException $error) { self::assertSame('metadata checkpoint',$error->getMessage()); }
        self::assertSame(1,Cart::$metadataCurrency);
    }
    #[RunInSeparateProcess] #[PreserveGlobalState(false)]
    public function testReplaceFailureRollsBackBeforeDeletingExistingHarness(): void
    {
        $module=$this->boot(); $cart=new Cart(33);
        MlabFactoryHarnessCart::mutate($module,$cart,$this->line($module));
        require __DIR__ . '/../resources/prestashop-modules/webserviceapi/controllers/front/cart.php';
        $controller=new class extends webserviceapicartModuleFrontController {
            public function run($payload) { $this->jsonPayload=$payload; return $this->handleWriteRequest(); }
        };
        $controller->module=$module; $controller->context=(object)['shop'=>(object)['id'=>3,'id_shop_group'=>1]];
        Cart::$failDelete=true;
        try { $controller->run(['id_cart'=>33,'id_guest'=>7,'replace_products'=>true,'products'=>[$this->line($module,50)]]); self::fail('Replacement succeeded'); }
        catch(MlabFactoryApiException $error) { self::assertSame(409,$error->getStatusCode()); }
        self::assertCount(1,$cart->getProducts());
        self::assertEqualsWithDelta(65,$cart->getProducts()[0]['price'],0.000001);
    }
    #[RunInSeparateProcess] #[PreserveGlobalState(false)]
    public function testZeroAndDownRemovalWorkAfterConfigurationIsDisabled(): void
    {
        $module=$this->boot(); $cart=new Cart(33);
        MlabFactoryHarnessCart::mutate($module,$cart,$this->line($module));
        $id=(int)$cart->getProducts()[0]['id_customization']; $module->active=false;
        MlabFactoryHarnessCart::mutate($module,$cart,['id_product'=>42,'id_customization'=>$id,'quantity'=>1,'op'=>'down']);
        self::assertSame([],$cart->getProducts());
        $module->active=true; MlabFactoryHarnessCart::mutate($module,$cart,$this->line($module));
        $id=(int)$cart->getProducts()[0]['id_customization']; $module->active=false;
        MlabFactoryHarnessCart::mutate($module,$cart,['id_product'=>42,'id_customization'=>$id,'quantity'=>0]);
        self::assertSame([],$cart->getProducts());
    }
    #[RunInSeparateProcess] #[PreserveGlobalState(false)]
    public function test_stored_harness_survives_a_catalog_switch_to_necklace(): void
    {
        $module = $this->boot();
        $cart = new Cart(33);
        MlabFactoryHarnessCart::mutate($module, $cart, $this->line($module));
        $id = (int) $cart->getProducts()[0]['id_customization'];
        $module->active = false;
        Db::getInstance()->insert('webserviceapi_configurator', [
            'id_product' => 42, 'id_shop' => 3, 'active' => 1, 'json' => '{"type":"necklace"}',
        ]);
        require __DIR__ . '/../resources/prestashop-modules/webserviceapi/controllers/front/cart.php';
        $controller = new class extends webserviceapicartModuleFrontController {
            public function resolve(Cart $cart, array $line): array
            {
                return $this->resolveConfigurator($cart, $line);
            }
        };
        $controller->module = $module;
        $line = ['id_product' => 42, 'id_customization' => $id, 'quantity' => 1, 'op' => 'down'];

        self::assertFalse(MlabNecklaceCart::validateCart($cart, false));
        self::assertTrue(MlabFactoryHarnessCart::validateCart($module, $cart));
        self::assertSame([false, true], $controller->resolve($cart, $line));
        MlabFactoryHarnessCart::mutate($module, $cart, $line);
        self::assertSame([], $cart->getProducts());
    }

    #[RunInSeparateProcess] #[PreserveGlobalState(false)]
    public function testUnsupportedCurrencyAndCombinationsAddedAfterQuoteAreRejectedBeforeMutation(): void
    {
        $module=$this->boot(); $line=$this->line($module);
        foreach(['currency','attributes'] as $case) {
            Product::$attributes=$case==='attributes'?1:0;
            try {
                MlabFactoryHarnessCart::preflight($module,3,['id_currency'=>$case==='currency'?2:1,'products'=>[$line]]);
                self::fail('Unsupported purchase accepted');
            } catch(MlabFactoryApiException $error) { self::assertSame(409,$error->getStatusCode()); }
        }
        self::assertSame(0,(int)Db::getInstance()->getValue('SELECT COUNT(*) FROM ps_customization'));
    }
    #[RunInSeparateProcess] #[PreserveGlobalState(false)]
    public function testScalarSelectionAndChangingExistingSelectionAreRejected(): void
    {
        $module=$this->boot(); $cart=new Cart(33);
        MlabFactoryHarnessCart::mutate($module,$cart,$this->line($module));
        $id=(int)$cart->getProducts()[0]['id_customization'];
        foreach(['bad', $this->line($module,50)['harness']] as $selection) {
            try {
                MlabFactoryHarnessCart::preflight($module,3,['id_cart'=>33,'id_guest'=>7,'products'=>[['id_product'=>42,'quantity'=>1,'id_customization'=>$id,'harness'=>$selection]]]);
                self::fail('Selection overwritten');
            } catch(MlabFactoryApiException $error) { self::assertSame(409,$error->getStatusCode()); }
        }
        self::assertEqualsWithDelta(65,$cart->getProducts()[0]['price'],0.000001);
    }
    #[RunInSeparateProcess] #[PreserveGlobalState(false)]
    public function testUnpricedActiveRowsAndModifiedNativeNotesFailCheckout(): void
    {
        $module=$this->boot(); $cart=new Cart(33);
        $cart->updateQty(1,42,0,0);
        try { MlabFactoryHarnessCart::validateCart($module,$cart); self::fail('Unpriced row accepted'); }
        catch(MlabFactoryApiException $error) { self::assertSame(409,$error->getStatusCode()); }
        Db::getInstance()->execute('DELETE FROM ps_cart_product');
        MlabFactoryHarnessCart::mutate($module,$cart,$this->line($module));
        Db::getInstance()->execute("UPDATE ps_customized_data SET value='tampered'");
        $this->expectException(MlabFactoryApiException::class);
        MlabFactoryHarnessCart::validateCart($module,$cart);
    }
    #[RunInSeparateProcess] #[PreserveGlobalState(false)]
    public function testDisabledNativeCustomizationFeatureBlocksQuotesAndExistingRows(): void
    {
        $module=$this->boot(); $cart=new Cart(33); $line=$this->line($module);
        Configuration::$customizationActive=0;
        self::assertFalse(MlabFactoryHarnessCart::available());
        try { MlabFactoryHarnessCart::preflight($module,3,['products'=>[$line]]); self::fail('Disabled feature accepted'); }
        catch(MlabFactoryApiException $error) { self::assertSame(503,$error->getStatusCode()); }
        Configuration::$customizationActive=1;
        MlabFactoryHarnessCart::mutate($module,$cart,$line);
        Configuration::$customizationActive=0;
        $this->expectException(MlabFactoryApiException::class);
        MlabFactoryHarnessCart::validateCart($module,$cart);
    }
    #[RunInSeparateProcess] #[PreserveGlobalState(false)]
    public function testSnapshotTamperingFailsAndOrderCopySurvivesCartChanges(): void
    {
        $module=$this->boot(); $cart=new Cart(33);
        MlabFactoryHarnessCart::mutate($module,$cart,$this->line($module));
        $id=(int)$cart->getProducts()[0]['id_customization'];
        Db::getInstance()->execute('INSERT INTO ps_orders VALUES(9,33,3)');
        Db::getInstance()->execute('INSERT INTO ps_order_detail VALUES(9,'.$id.',42,0)');
        MlabFactoryHarnessCart::copyOrder((object)['id'=>9]);
        $before=Db::getInstance()->getRow('SELECT * FROM ps_webserviceapi_harness_order');
        Db::getInstance()->execute("UPDATE ps_webserviceapi_harness_cart SET snapshot_json='{}'");
        MlabFactoryHarnessCart::copyOrder((object)['id'=>9]);
        self::assertSame($before,Db::getInstance()->getRow('SELECT * FROM ps_webserviceapi_harness_order'));
        $this->expectException(MlabFactoryApiException::class);
        MlabFactoryHarnessCart::stored($cart,42,$id);
    }
}
