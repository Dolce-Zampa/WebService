<?php
declare(strict_types=1);

namespace PS\Webservice\Domain\Object;

final class CustomerAddresses
{
    /** Resolve roles from explicit selections, named addresses or unique defaults. */
    public static function fromPayload(array $data, array $requested = []): array
    {
        $source = is_array($data['addresses'] ?? null) ? $data['addresses'] : [];
        $addresses = $source['all'] ?? array_values(array_filter($source, 'is_array'));
        $addresses = is_array($addresses) ? array_values(array_filter($addresses, 'is_array')) : [];
        $result = ['addresses' => $addresses];

        foreach (['delivery', 'invoice'] as $type) {
            $field = "id_address_{$type}";
            $selected = null;
            $named = $data["{$type}_address"] ?? $data['customer']["{$type}_address"] ?? $source[$type] ?? $source["{$type}_address"] ?? null;
            $id = $requested[$field] ?? $data['cart'][$field] ?? $data[$field] ?? $data['customer'][$field] ?? null;
            // PrestaShop uses zero for an address that has not been selected yet.
            if (!array_key_exists($field, $requested) && ($id === 0 || $id === '0')) {
                $id = null;
            }
            if ($id !== null) {
                $validId = filter_var($id, FILTER_VALIDATE_INT);
                if ($validId === false || $validId <= 0) {
                    throw new \InvalidArgumentException("{$field} must be a positive integer", 400);
                }
                foreach ($addresses as $address) {
                    if ((int) ($address['id'] ?? $address['id_address'] ?? 0) === $validId) {
                        $selected = $address;
                        break;
                    }
                }
                if ($selected === null && is_array($named)
                    && (int) ($named['id'] ?? $named['id_address'] ?? 0) === $validId) {
                    $selected = $named;
                }
                if ($selected === null) {
                    throw new \InvalidArgumentException("Address {$validId} does not belong to the customer", 400);
                }
            } elseif (is_array($named)) {
                $selected = $named;
            } else {
                $defaults = array_values(array_filter($addresses, static fn (array $address): bool =>
                    in_array($address["is_default_{$type}"] ?? false, [true, 1, '1'], true)
                    || ($address['type'] ?? null) === $type
                ));
                $selected = count($defaults) === 1 ? $defaults[0] : (count($addresses) === 1 ? $addresses[0] : null);
            }
            $result["{$type}_address"] = $selected;
        }

        return $result;
    }
}
