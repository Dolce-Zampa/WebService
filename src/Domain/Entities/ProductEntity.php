<?php
declare(strict_types=1);

namespace PS\Webservice\Domain\Entities;

use Illuminate\Support\Facades\Log;
use PS\Webservice\Domain\Entities\Validations\ProductValidator;
use PS\Webservice\Domain\Models\PS\Products\ProductConfigurator;
use PS\Webservice\Domain\Models\PS\Products\ProductBundle;
use PS\Webservice\Domain\ObjectInterface;
use PS\Webservice\Service\PS\PrestashopServiceInterface;
use PS\Webservice\Traits\ProductBuilder;
use PS\Webservice\Traits\ProductManipulation;

class ProductEntity extends Entity implements ObjectInterface
{
    use ProductManipulation, ProductBuilder;

    /** @var array<string, mixed> */
    protected array $data;
    protected ?PrestashopServiceInterface $service;

    protected string $cacheTag = 'product';

    private $filters = [];

    protected int $cacheTTL = 0;

    protected bool $isNormalized = false;
    protected bool $haveFeatures = false;

    public function __construct(array $data, PrestashopServiceInterface|null $service, bool $snapshot = false)
    {
        $this->service = $service;
        $this->data = $data;

        if ($snapshot) {
            $this->isNormalized = true;
            return;
        }
        $this->normalizeData();
    }

    /** Restore an already normalized snapshot without applying VAT or loading associations again. */
    public static function fromSnapshot(array $data, PrestashopServiceInterface $service, bool $complete = false): self
    {
        $entity = new self($data, $service, true);
        $entity->haveFeatures = $complete;
        return $entity;
    }

    public static function create(array $data, PrestashopServiceInterface $service): self
    {
        if (count($data) === 1 && isset($data['id'])) {
            $product = $service->getProductById((int) $data['id']);
            if ($product === null) {
                throw new \RuntimeException('Product not found: ' . $data['id']);
            }
            return $product;
        }
        foreach (['name', 'url', 'price', 'original_price'] as $field) {
            if (!array_key_exists($field, $data)) {
                $product = $service->getProductById((int) ($data['id'] ?? 0));
                if ($product === null) {
                    throw new \RuntimeException('Product not found: ' . ($data['id'] ?? 'unknown'));
                }
                return $product;
            }
        }
        $class = new self($data, $service);
        if(ProductValidator::isValid($class)) {
            return $class;
        } else {
            $product = $service->getProductById((int) $data['id']);
            if ($product === null) {
                throw new \RuntimeException('Product not found: ' . $data['id']);
            }
            return $product;
        }
    }

    public function getId(): int
    {
        return (int) $this->data['id'];
    }

    public function getName(): string
    {
        return (string) $this->data['name'];
    }

    public function getDescription(): string
    {
        return (string) $this->data['description'];
    }

    public function getPrice(): float
    {
        return (float) $this->data['price'];
    }

    public function toArray(): array
    {
        return $this->data;
    }

    public function getImages(): array
    {
        return $this->data['associations']['images'] ?? [];
    }

    public function toJson($options = 0): string
    {
        return json_encode($this->toArray(), $options);
    }

    public function __get(string $name): mixed
    {
        if (!array_key_exists($name, $this->data)) {
            throw new \InvalidArgumentException('No argument found with ' . $name);
        }

        return $this->data[$name];
    }

    public function normalizeData(): void
    {
        if($this->isNormalized === true) {
            Log::debug("ProductEntity: Data already normalized for product ID {$this->getId()}");
            return;
        }

        if (!empty($this->data['filters'])) {
            foreach ($this->data as $key => $value) {
                if (in_array($key, $this->filters)) {
                    $this->data[$key] = $value;
                } else {
                    unset($this->data[$key]);
                }
            }
        }

        //normalize urls
        if(!is_null($this->data['url'])) {
            $this->data['url'] = str_replace('http://aidyis-prod-backoffice.dolcezampa.com', '', $this->data['url']);
        }

        $this->calculateFullPrice();

        // Compare the tax-inclusive prices supplied by PrestaShop.
        $originalePrice = round((float)($this->data['original_price'] ?? $this->data['price'] ?? 0), 2, PHP_ROUND_HALF_UP);
        $currentPrice = round((float)$this->data['price'], 2, PHP_ROUND_HALF_UP);
        $this->data['on_sale'] = $originalePrice < $currentPrice;

        $this->isNormalized = true;

        //configurator
        $this->buildConfigurator();

    }

    private function buildConfigurator(): void
    {
        $productId = $this->getId();
        $shopId = $this->service instanceof \PS\Webservice\Service\PS\PrestashopService
            ? $this->service->getShopId() : (int) env('PS_SHOP_ID', 1);
        $configurator = ProductConfigurator::activeForShop($productId, $shopId);

        unset($this->data['associations']['configurator']);
        if ($configurator !== null) {
            $this->data['associations']['configurator'] = $configurator;
        }
    }

    // una combinazione se ha il valore di price > 0 significa che ha un prezzo incrementale quindi non è in promozione.
    // se invece il price = 0 non ha prezzo incrementale quindi se original_price è diverso da base price allora è in promozione
    // @deprecated non è performante
    private function checkIfCombinationProductHasPromotion(): void
    {
        if (!empty($this->data['associations']['combinations'])) {
            foreach ($this->data['associations']['combinations'] as $combination) {
                if($combination['price'] == 0) {
                    $originalePrice = round((float)$combination['original_price'], 2, PHP_ROUND_HALF_UP);
                    $currentPrice = round((float)$this->data['price'], 2, PHP_ROUND_HALF_UP);
                    if ($originalePrice < $currentPrice) {
                        $this->data['on_sale'] = true;
                        $this->data['original_price'] = $originalePrice;
                        return;
                    }
                }
            }
        }
    }

    public function withCombinations(): self
    {
        $this->buildCombinations();
        // $this->checkIfCombinationProductHasPromotion();
        return $this;
    }

    public function withProductFeatures(): self
    {
        $this->buildProductFeatures();
        return $this;
    }

    public function withAccessories(): self
    {
        $this->buildAccessories();
        return $this;
    }

    public function withCategories(): self
    {
        $this->buildCategories();
        return $this;
    }

    public function withStockAvailables(): self
    {
        $this->buildStockAvailables();
        return $this;
    }

    public function withCustomizations(): self
    {
        $this->buildCustomizations();
        return $this;
    }

    public function withReviews(): self
    {
        $this->buildReviews();
        return $this;
    }

    public function withFeatures(): self
    {
        if($this->haveFeatures) {
            return $this;
        }
        $this->haveFeatures = true;
        $this->withCombinations();
        $this->buildProductFeatures();
        $this->buildAccessories();
        $this->buildCategories();
        $this->buildStockAvailables();
        $this->buildBundles();
        $this->buildCustomizations();
        $this->buildReviews();

        return $this;
    }

    private function buildBundles(): void
    {
        $bundles = ProductBundle::query()
            ->where('parent_product_id', $this->getId())
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        if ($bundles->isNotEmpty()) {
            foreach ($bundles as $bundle) {
                try {
                    $bundleFound = $this->service->getProductById($bundle->bundled_product_id);
                    if ($bundleFound === null) {
                        Log::warning("Bundle product with ID {$bundle->bundled_product_id} not found for product ID {$this->getId()}");
                        continue;
                    }
                    $bundleFound = $bundleFound->toArray();
                    $bundleFound['bundle_reduction'] = $bundle->reduction;
                    $bundleFound['bundle_reduction_type'] = $bundle->reduction_type;
                    $bundleFound['bundle_active_reduction'] = $bundle->active_reduction;
                    $this->data['bundles'][] = $bundleFound;
                } catch (\Exception $e) {
                    Log::error("Error retrieving bundle product with ID {$bundle->bundled_product_id} for product ID {$this->getId()}: " . $e->getMessage());
                }
            }
        }
    }

    public function generatePayload(): \PS\Webservice\Domain\Object\PayloadServiceData
    {
        return new \PS\Webservice\Domain\Object\PayloadServiceData($this->toArray());
    }

    public function addFiler(FilterEntity $filter): void
    {
        $this->data['filters'][] = $filter->toArray();
    }

    public function isNormalized(): bool
    {
        return $this->isNormalized;
    }

    public static function createFromId(int $id, PrestashopServiceInterface $service): self
    {
        return self::create(['id' => $id], $service);
    }

    public function getImageUrl(): int|string
    {
        return $this->data['id_default_image'];
    }
}
