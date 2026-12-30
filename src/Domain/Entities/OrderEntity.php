<?php

declare(strict_types=1);

namespace PS\Webservice\Domain\Entities;

use PS\Webservice\Domain\Models\PS\Configuration;
use PS\Webservice\Domain\ObjectInterface;
use PS\Webservice\Service\PS\PrestashopServiceInterface;
use PS\Webservice\Traits\UuidGenerator;

class OrderEntity implements ObjectInterface
{
	use UuidGenerator;

	/** @var array<string, mixed> */
	private array $data;
    private PrestashopServiceInterface $service;
    
    private function __construct(array $data, PrestashopServiceInterface $service)
    {
        $this->service = $service;
        $this->data = $data;
        $this->normalizeData();
	}

	public static function create(array $data, PrestashopServiceInterface $service): self
	{
		return new self($data, $service);
	}

	public static function createFromCart(CartEntity $cart, PrestashopServiceInterface $service): self
	{
		return new self($cart->toArray(), $service);
	}

	public function getId(): int
	{
		return (int) ($this->data['id'] ?? 0);
	}

	public function toArray(): array
	{
		return $this->data;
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
        if (!is_array($this->data['customer'] ?? null)) {
            throw new \InvalidArgumentException('Order customer is required');
        }
        // Checkout drafts have no persisted order identity, dates or paid totals yet.
        foreach (['id_carrier', 'id_cart'] as $field) {
            if (!array_key_exists($field, $this->data) || $this->data[$field] === null) {
                throw new \InvalidArgumentException("Order {$field} is required");
            }
        }
		$customerData = $this->data['customer'];
		$customerData['delivery_address'] = $this->data['delivery_address'] ?? $customerData['delivery_address'] ?? null;
		$customerData['invoice_address'] = $this->data['invoice_address'] ?? $customerData['invoice_address'] ?? null;
		$customer = CustomerEntity::create($customerData, $this->service);
		$idLang = null;
		foreach ([$this->data['id_lang'] ?? null, $this->data['cart']['id_lang'] ?? null, $customerData['id_lang'] ?? null] as $languageId) {
			if ($languageId !== null) {
				$idLang = $languageId;
				break;
			}
		}
		if ($idLang === null) {
			$idLang = Configuration::valueFor('PS_LANG_DEFAULT');
		}
		if (filter_var($idLang, FILTER_VALIDATE_INT) === false || (int) $idLang <= 0) {
			throw new \InvalidArgumentException('Order language is required and must be a positive integer');
		}
		$data = [
			'id' => $this->data['id'] ?? null,
			'id_carrier' => $this->data['id_carrier'], //
			'id_guest' => $this->data['id_guest'] ?? null,
			'id_customer' => $this->data['id_customer'] ?? $customerData['id'] ?? null,
			'reference' => (string) ($this->data['reference'] ?? ''),
			'id_cart' => $this->data['id_cart'],
			'payment_module' => $this->data['payment_module'] ?? null,
			'create_account' => $this->data['create_account'] ?? false,
			'current_state' => (int) ($this->data['current_state'] ?? 0),
			'date_add' => (string) ($this->data['date_add'] ?? ''),
			'total_paid_tax_incl' => (float) ($this->data['total_paid_tax_incl'] ?? 0),
			'total_paid_tax_excl' => (float) ($this->data['total_paid_tax_excl'] ?? 0),
			'customer' => $customer->toArray(),
			'expires_at' => $this->data['expires_at'] ?? time() + 3600,
			'recovery_attempt' => $this->data['recovery_attempt'] ?? false,
			'id_lang' => (int) $idLang,
			'tracking' => $this->data['tracking'] ?? null,
		];
        foreach (['current_state_name', 'products', 'currency', 'payment', 'total_products_wt', 'total_shipping_tax_incl'] as $field) {
            if (array_key_exists($field, $this->data)) {
                $data[$field] = $this->data[$field];
            }
        }
        if (is_array($data['products'] ?? null)) {
            foreach ($data['products'] as &$line) {
                if (is_array($line['necklace'] ?? null)) $line['necklace'] = \PS\Webservice\Service\Necklace\NecklacePresentation::decorate($line['necklace']);
            }
            unset($line);
        }
        foreach (['id_address_delivery', 'id_address_invoice'] as $field) {
            if (array_key_exists($field, $this->data)) {
                $data[$field] = $this->data[$field];
            }
        }
		$this->data = $data;
	}

	public function generatePayload(): \PS\Webservice\Domain\Object\PayloadServiceData
	{
		return new \PS\Webservice\Domain\Object\PayloadServiceData($this->data, ['id' => 'order', 'id_cart' => 'cart']);
	}

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }

	public function hash(): string
    {
        return md5(json_encode($this->data));
    }

}
