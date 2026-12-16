<?php

declare(strict_types=1);

namespace PS\Webservice\Domain\Entities;

use PS\Webservice\Domain\Models\PS\State;
use PS\Webservice\Domain\Models\PS\Country;
use PS\Webservice\Domain\ObjectInterface;
use PS\Webservice\Service\PS\PrestashopServiceInterface;
use PS\Webservice\Traits\UuidGenerator;
use Ramsey\Uuid\Uuid;

class CustomerEntity implements ObjectInterface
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
			return null;
		}

		return $this->data[$name];
	}

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }

	public function normalizeData(): void
	{
            $this->data = $this->normalizeCustomerPayload($this->data);
            if (($this->data['uuid'] ?? null) === null) {
                $this->data['uuid'] = Uuid::uuid4()->toString();
            }
	}

    /**
     * @param array<string, mixed> $customer
     * @return array<string, mixed>
     */
    private function normalizeCustomerPayload(array $customer): array
    {
        foreach (['email', 'firstname', 'lastname'] as $field) {
            if (!isset($customer[$field]) || !is_string($customer[$field]) || trim($customer[$field]) === '') {
                throw new \InvalidArgumentException("Customer {$field} is required");
            }
        }

        foreach (['delivery_address', 'invoice_address'] as $field) {
            if (isset($customer[$field]) && !is_array($customer[$field])) {
                throw new \InvalidArgumentException("Customer {$field} must be an object");
            }
        }
        $deliveryAddress = $customer['delivery_address'] ?? [];
        $phone = self::firstPhone($customer['phone'] ?? null, $customer['phone_mobile'] ?? null,
            $deliveryAddress['phone_mobile'] ?? null, $deliveryAddress['phone'] ?? null);
        $normalized = [
            'email' => (string) ($customer['email'] ?? ''),
            'password' => $customer['password'] ?? null,
            'firstname' => (string) ($customer['firstname'] ?? ''),
            'lastname' => (string) ($customer['lastname'] ?? ''),
            'phone' => $phone,
            'newsletter' => (bool) ($customer['newsletter'] ?? false),
        ];

        if(isset($customer['id'])) {
            $normalized['id'] = $customer['id'];
        }
        if (isset($customer['id_lang'])) {
            $idLang = filter_var($customer['id_lang'], FILTER_VALIDATE_INT);
            if ($idLang === false || $idLang <= 0) {
                throw new \InvalidArgumentException('Customer language must be a positive integer');
            }
            $normalized['id_lang'] = $idLang;
        }
        foreach (['uuid', 'sub', 'birthday', 'is_seller', 'id_gender', 'newsletter_date_add'] as $field) {
            if (array_key_exists($field, $customer)) {
                $normalized[$field] = $customer[$field];
            }
        }

        if (is_array($customer['delivery_address'] ?? null)) {
            $normalized['delivery_address'] = $this->normalizeDeliveryAddress($customer['delivery_address'], $phone);
        }

        if (is_array($customer['invoice_address'] ?? null)) {
            $normalized['invoice_address'] = $this->normalizeDeliveryAddress($customer['invoice_address'], $phone);
        } else {
            $normalized['invoice_address'] = null;
        }

        return $normalized;
    }

    /**
     * @param array<string, mixed> $deliveryAddress
     * @return array<string, mixed>
     */
    private function normalizeDeliveryAddress(array $deliveryAddress, ?string $fallbackPhone = null): array
    {
        $countryId = Country::resolveId($deliveryAddress);
        foreach (['address1', 'city'] as $field) {
            if (!is_string($deliveryAddress[$field] ?? null) || trim($deliveryAddress[$field]) === '') {
                throw new \InvalidArgumentException("Address {$field} is required");
            }
        }

        $normalized = [
            'alias' => (string) ($deliveryAddress['alias'] ?? 'home'),
            'firstname' => (string) ($deliveryAddress['firstname'] ?? $this->data['firstname'] ?? ''),
            'lastname' => (string) ($deliveryAddress['lastname'] ?? $this->data['lastname'] ?? ''),
            'address1' => (string) trim(str_replace("\xc2\xa0", ' ', str_replace(',', ' ', (string) ($deliveryAddress['address1'] ?? '')))),
            'city' => (string) ($deliveryAddress['city'] ?? ''),
            'postcode' => (string) ($deliveryAddress['postcode'] ?? ''),
            'id_country' => $countryId,
            'phone_mobile' => self::firstPhone($deliveryAddress['phone_mobile'] ?? null, $deliveryAddress['phone'] ?? null, $fallbackPhone),
            'phone' => self::firstPhone($deliveryAddress['phone'] ?? null),
            'id_state' => $this->resolveStateId($deliveryAddress, $countryId),
        ];
        foreach (['address2', 'state', 'country', 'company', 'vat_number', 'dni'] as $field) {
            if (isset($deliveryAddress[$field]) && is_string($deliveryAddress[$field])) {
                $normalized[$field] = $deliveryAddress[$field];
            }
        }

        foreach (['id', 'id_address'] as $field) {
            if (isset($deliveryAddress[$field])) {
                $normalized[$field] = $deliveryAddress[$field];
            }
        }
        return $normalized;
    }

    private static function firstPhone(mixed ...$phones): string
    {
        foreach ($phones as $phone) {
            if (is_string($phone) && trim($phone) !== '') {
                return trim($phone);
            }
        }
        return '';
    }

    /**
     * Resolves a province supplied by the checkout without ever falling back
     * to an unrelated hard-coded state.
     */
    private function resolveStateId(array $address, int $countryId): int
    {
        $id = $address['id_state'] ?? null;
        $state = trim((string) ($address['state'] ?? ''));
        if (($id === null || $id === 0 || $id === '0') && $state === '') {
            return 0;
        }
        $query = State::query()->where('id_country', $countryId);
        if ($id !== null && $id !== 0 && $id !== '0') {
            $validId = filter_var($id, FILTER_VALIDATE_INT);
            if ($validId === false || $validId <= 0) {
                throw new \InvalidArgumentException('State ID must be a positive integer');
            }
            $query->where('id_state', $validId);
        } else {
            $query->where(function ($query) use ($state) {
                $query->where('iso_code', strtoupper($state))->orWhere('name', $state);
            });
        }
        $ids = $query->pluck('id_state');
        if ($ids->count() !== 1) {
            throw new \InvalidArgumentException('Address state does not match the supplied country');
        }
        return (int) $ids->first();
    }

    public function generatePayload(): \PS\Webservice\Domain\Object\PayloadServiceData
    {
        return new \PS\Webservice\Domain\Object\PayloadServiceData($this->data, ['id' => 'customer']);
    }

    public function hash(): string
    {
        return md5(json_encode($this->data));
    }
}
