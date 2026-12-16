<?php
declare(strict_types=1);

namespace PS\Webservice\Service\PS;

final class NecklaceQuoteException extends \RuntimeException
{
    public function __construct(public readonly string $errorCode, int $status)
    {
        parent::__construct(match ($errorCode) {
            'invalid_necklace_configuration' => 'Configurazione collana non valida.',
            'necklace_product_unavailable' => 'Prodotto non disponibile.',
            'necklace_configurator_unavailable' => 'Configuratore collana non disponibile.',
            default => 'Prezzo collana temporaneamente non disponibile.',
        }, $status);
    }

    public function payload(): array
    {
        return ['code' => $this->errorCode, 'error' => $this->getMessage()];
    }
}
