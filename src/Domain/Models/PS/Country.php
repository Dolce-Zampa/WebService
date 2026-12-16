<?php
declare(strict_types=1);

namespace PS\Webservice\Domain\Models\PS;

final class Country extends PsTable
{
    protected $table = 'country';
    protected $primaryKey = 'id_country';

    public static function resolveId(array $data): int
    {
        if (isset($data['id_country'])) {
            $id = filter_var($data['id_country'], FILTER_VALIDATE_INT);
            if ($id === false || $id <= 0) {
                throw new \InvalidArgumentException('Country ID must be a positive integer');
            }
            return $id;
        }

        $country = $data['country'] ?? null;
        if (!is_string($country) || trim($country) === '') {
            throw new \InvalidArgumentException('Address country is required');
        }
        $country = trim($country);
        if (strlen($country) === 2) {
            $id = static::query()->where('iso_code', strtoupper($country))->value('id_country');
            if ($id !== null) {
                return (int) $id;
            }
        }
        $ids = CountryLanguage::query()->where('name', $country)->distinct()->pluck('id_country');
        if ($ids->count() !== 1) {
            throw new \InvalidArgumentException('Country could not be resolved uniquely');
        }
        return (int) $ids->first();
    }
}
