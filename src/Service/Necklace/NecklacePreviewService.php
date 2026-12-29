<?php
declare(strict_types=1);
namespace PS\Webservice\Service\Necklace;

use Illuminate\Support\Facades\Cache;
use PS\Webservice\Facades\S3Service;
use PS\Webservice\Service\OpenAIService;

final class NecklacePreviewService
{
    public function __construct(private NecklacePreviewGateway $gateway, private OpenAIService $ai) {}

    public function context(int $productId, ?int $customerId, array $cart, string $requestIdentity = 'unknown'): array
    {
        $this->limit('context-request:' . $requestIdentity, 20, 600);
        return $this->gateway->call('context', $productId, $customerId, $cart);
    }

    public function generate(int $productId, ?int $customerId, array $cart, array $selection, string $requestIdentity): array
    {
        $prepared = $this->gateway->call('prepare', $productId, $customerId, $cart, $selection);
        $canonical = $prepared['selection'] ?? null;
        $materials = $prepared['materials'] ?? null;
        $nativeCart = $prepared['cart'] ?? null;
        if (!is_array($canonical) || !is_array($materials) || !is_array($nativeCart) || !isset($materials['baseImage'], $materials['charms'], $materials['version'])) {
            throw new \RuntimeException('Necklace materials unavailable.', 503);
        }
        // Throttle even material downloads; the separate cart and IP budgets prevent cheap cart rotation.
        $this->limit('cart:' . $nativeCart['id'], 20, 600);
        $this->limit('request:' . $requestIdentity, 40, 600);
        S3Service::ensurePrivateNecklaceStorage();
        $references = $this->ai->necklaceReferences(array_merge([$materials['baseImage']], array_column($materials['charms'], 'image')));
        $identity = ['cart' => $nativeCart['id'], 'product' => $productId, 'selection' => $canonical, 'materials' => $materials['version'],
            'references' => array_column($references, 'digest'), 'generator' => $this->ai->necklaceGeneratorVersion()];
        $key = 'necklace-preview:' . hash('sha256', json_encode($identity, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $lock = Cache::lock($key . ':lock', 300);
        if (!$lock->get()) throw new \RuntimeException('Preview already being generated. Retry shortly.', 409);
        try {
            $storageKey = Cache::get($key);
            $cached = is_string($storageKey) && str_starts_with($storageKey, 'private/necklace-previews/');
            if (!$cached) {
                $this->limit('generation-cart:' . $nativeCart['id'], 5, 3600);
                $this->limit('generation-request:' . $requestIdentity, 10, 3600);
                $bytes = $this->ai->generateNecklacePreview($canonical, $materials, $references);
                $storageKey = 'private/necklace-previews/' . bin2hex(random_bytes(24)) . '.png';
                $temporary = tempnam(sys_get_temp_dir(), 'necklace-private-');
                if ($temporary === false) throw new \RuntimeException('Private image storage unavailable.', 503);
                try {
                    if (file_put_contents($temporary, $bytes) === false || !S3Service::uploadPrivateNecklaceImage($storageKey, $temporary)) {
                        throw new \RuntimeException('Private image storage unavailable.', 503);
                    }
                } finally { @unlink($temporary); }
                Cache::put($key, $storageKey, 86400);
            }
            // Revalidate the live selection/catalog before binding an image to this cart.
            $current = $this->gateway->call('prepare', $productId, $customerId, $cart, $selection);
            if (($current['materials']['version'] ?? null) !== $materials['version'] || ($current['selection'] ?? null) !== $canonical) {
                throw new \RuntimeException('Necklace materials changed. Retry preview.', 409);
            }
            $registered = $this->gateway->call('register', $productId, $customerId, $cart, $canonical, $storageKey);
            $id = $registered['id'] ?? null;
            if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)) throw new \RuntimeException('Private image reference unavailable.', 503);
            return ['productId' => $productId, 'selection' => $canonical, 'cart' => $nativeCart,
                'preview' => ['id' => $id, 'url' => S3Service::privateImageUrl($storageKey)], 'cached' => $cached];
        } finally { $lock->release(); }
    }

    private function limit(string $identity, int $maximum, int $seconds): void
    {
        $key = 'necklace-preview-rate:' . hash('sha256', $identity . ':' . (int) floor(time() / $seconds));
        Cache::add($key, 0, $seconds + 1);
        if (Cache::increment($key) > $maximum) throw new \RuntimeException('Preview request limit reached. Retry later.', 429);
    }
}
