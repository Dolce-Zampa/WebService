<?php
declare(strict_types=1);
use GuzzleHttp\Psr7\ServerRequest;
use Illuminate\Database\Capsule\Manager;
use PHPUnit\Framework\TestCase;
use PS\Webservice\Service\Necklace\NecklacePreviewAccess;
use PS\Webservice\Service\AWS\S3ManagerService;

final class NecklacePreviewAccessTest extends TestCase
{
    private array $env = [];
    protected function setUp(): void
    {
        foreach (['AWS_DEFAULT_REGION' => 'eu-west-1', 'AWS_COGNITO_USER_POOL_ID' => 'pool', 'AWS_COGNITO_CLIENT_ID' => 'app', 'NECKLACE_PREVIEW_PRIVATE_BUCKET' => 'necklace-private'] as $name => $value) {
            $this->env[$name] = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null]; $_ENV[$name] = $_SERVER[$name] = $value;
        }
    }
    protected function tearDown(): void
    {
        foreach ($this->env as $key => [$env, $server]) {
            if ($env === null) unset($_ENV[$key]); else $_ENV[$key] = $env;
            if ($server === null) unset($_SERVER[$key]); else $_SERVER[$key] = $server;
        }
    }
    public function test_guest_capability_is_cart_scoped_and_registered_owner_comes_from_validated_claims(): void
    {
        $capsule = new Manager(); $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']); $db = $capsule->getConnection();
        $db->statement('CREATE TABLE cart(id_cart INTEGER,id_customer INTEGER,id_guest INTEGER DEFAULT 6)'); $db->table('cart')->insert([['id_cart' => 10, 'id_customer' => 0], ['id_cart' => 11, 'id_customer' => 0], ['id_cart' => 12, 'id_customer' => 9]]);
        $db->statement('CREATE TABLE webserviceapi_necklace_guest_owner(id_cart INTEGER,token_hash TEXT)');
        $key = str_repeat('a', 64); $db->table('webserviceapi_necklace_guest_owner')->insert(['id_cart' => 10, 'token_hash' => hash('sha256', $key)]);
        $db->statement('CREATE TABLE customer(id_customer INTEGER,sub TEXT,deleted INTEGER)'); $db->table('customer')->insert(['id_customer' => 9, 'sub' => 'verified-sub', 'deleted' => 0]);
        $access = new NecklacePreviewAccess($db); $guest = new ServerRequest('POST', '/preview');
        self::assertTrue($access->canAccessPreviewCart(10, $guest, $key));
        self::assertFalse($access->canAccessPreviewCart(11, $guest, $key));
        self::assertFalse($access->canAccessPreviewCart(10, $guest, 'numeric-lookup-secure-key'));
        self::assertFalse($access->canAccessPreviewCart(12, $guest, $key));
        $claims = ['sub' => 'verified-sub', 'iss' => 'https://cognito-idp.eu-west-1.amazonaws.com/pool', 'token_use' => 'access', 'client_id' => 'app', 'exp' => time() + 60];
        $signed = $guest->withHeader('Authorization', 'Bearer verified-by-upstream')->withAttribute('auth_claims', $claims);
        self::assertSame(9, $access->customerId($signed)); self::assertTrue($access->canAccessPreviewCart(12, $signed, null));
        foreach ([['client_id' => 'wrong'], ['exp' => time() - 1], ['token_use' => 'id'], ['sub' => 'foreign-sub'], ['iss' => 'https://attacker.test/pool']] as $invalid) {
            self::assertFalse($access->canAccessPreviewCart(12, $signed->withAttribute('auth_claims', array_replace($claims, $invalid)), null));
        }
        $this->expectExceptionCode(401); $access->customerId($guest->withHeader('Authorization', 'Basic spoofed'));
    }
    public function test_s3_requires_dedicated_bucket_and_all_public_access_blocks(): void
    {
        $requests = [];
        $client = new \Aws\S3\S3Client(['version' => 'latest', 'region' => 'eu-west-1', 'credentials' => ['key' => 'test', 'secret' => 'test'],
            'handler' => function ($command) use (&$requests) { $requests[] = $command->getName(); return \GuzzleHttp\Promise\Create::promiseFor(new \Aws\Result(['PublicAccessBlockConfiguration' => ['BlockPublicAcls' => true, 'IgnorePublicAcls' => true, 'BlockPublicPolicy' => true, 'RestrictPublicBuckets' => true]])); }]);
        $service = new S3ManagerService($client, 'public-assets'); $service->ensurePrivateNecklaceStorage(); self::assertSame(['GetPublicAccessBlock'], $requests);
        $insecure = new \Aws\S3\S3Client(['version' => 'latest', 'region' => 'eu-west-1', 'credentials' => ['key' => 'test', 'secret' => 'test'],
            'handler' => fn () => \GuzzleHttp\Promise\Create::promiseFor(new \Aws\Result(['PublicAccessBlockConfiguration' => ['BlockPublicAcls' => true]]))]);
        try { (new S3ManagerService($insecure, 'public-assets'))->ensurePrivateNecklaceStorage(); self::fail('Insecure bucket allowed'); }
        catch (RuntimeException $error) { self::assertStringContainsString('block all', $error->getMessage()); }
        $_ENV['NECKLACE_PREVIEW_PRIVATE_BUCKET'] = $_SERVER['NECKLACE_PREVIEW_PRIVATE_BUCKET'] = 'public-assets';
        $this->expectException(RuntimeException::class); $service->ensurePrivateNecklaceStorage();
    }
}
