<?php
declare(strict_types=1);

namespace Storefront\BTCPay\Test\Unit\Model\BTCPay;

use Magento\Config\Model\ResourceModel\Config\Data\Collection;
use Magento\Config\Model\ResourceModel\Config\Data\CollectionFactory;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\Config\ValueFactory;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\TransactionFactory;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Escaper;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Pricing\Helper\Data as PriceHelper;
use Magento\Framework\Url;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\OrderRepository;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\StoresConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Storefront\BTCPay\Model\BTCPay\BTCPayService;
use Storefront\BTCPay\Model\Webhook\DeliveryTracker;

class WebhookSecretTest extends TestCase
{
    /**
     * Secret stored at default scope (legacy global secret), encrypted form.
     *
     * @var string|null
     */
    private $defaultScopeValue;

    /**
     * Secrets stored per Magento store, encrypted form, keyed by store ID.
     *
     * @var array<int, string|null>
     */
    private $storeScopeValues = [];

    /**
     * Magento store ID => BTCPay store ID.
     *
     * @var array<int, string>
     */
    private $btcPayStores = [];

    /**
     * Values recorded by the config writer mock: [$path, $value, $scope, $scopeId].
     *
     * @var array<int, array<int, mixed>>
     */
    private $savedValues = [];

    /**
     * @var WriterInterface
     */
    private $configWriter;

    /**
     * @var EncryptorInterface
     */
    private $encryptor;

    /**
     * @var StoresConfig
     */
    private $storesConfig;

    /**
     * @var BTCPayService
     */
    private $service;

    protected function setUp(): void
    {
        $this->defaultScopeValue = null;
        $this->storeScopeValues = [];
        $this->btcPayStores = [];
        $this->savedValues = [];

        $collection = $this->createMock(Collection::class);
        // Strict eq-filter mock: mirrors the real collection semantics
        // (addFieldToFilter with 'eq' narrows; getIterator returns only rows
        // matching ALL filters) and rejects any non-eq filter so a prefix/LIKE
        // filter can never silently leak another store's config value again.
        $filters = [];
        $collection->method('addFieldToFilter')->willReturnCallback(
            function ($field, $condition) use ($collection, &$filters) {
                if (!is_array($condition)
                    || count($condition) !== 1
                    || !array_key_exists('eq', $condition)
                ) {
                    throw new \UnexpectedValueException(
                        'Config lookups must filter with exact eq conditions, got: ' . json_encode($condition)
                    );
                }
                $filters[$field] = $condition['eq'];
                return $collection;
            }
        );
        $collection->method('getIterator')->willReturnCallback(function () use (&$filters) {
            if (($filters['path'] ?? null) !== BTCPayService::CONFIG_WEBHOOK_SECRET) {
                return new \ArrayIterator([]);
            }

            $scope = $filters['scope'] ?? '';
            $scopeId = (int)($filters['scope_id'] ?? -1);

            $value = null;
            if ($scope === 'default' && $scopeId === 0) {
                $value = $this->defaultScopeValue;
            } elseif ($scope === 'stores') {
                $value = $this->storeScopeValues[$scopeId] ?? null;
            }

            if ($value === null) {
                return new \ArrayIterator([]);
            }

            $row = new class($value) {
                private $value;

                public function __construct(string $value)
                {
                    $this->value = $value;
                }

                public function getPath(): string
                {
                    return BTCPayService::CONFIG_WEBHOOK_SECRET;
                }

                public function getValue(): string
                {
                    return $this->value;
                }
            };

            return new \ArrayIterator([$row]);
        });

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')->willReturn($collection);

        $this->configWriter = $this->createMock(WriterInterface::class);
        $this->configWriter->method('save')->willReturnCallback(function ($path, $value, $scope = 'default', $scopeId = 0) {
            $this->savedValues[] = [$path, (string)$value, (string)$scope, (int)$scopeId];
        });

        $this->encryptor = $this->createMock(EncryptorInterface::class);

        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->createMock(AdapterInterface::class));

        $this->storesConfig = $this->createMock(StoresConfig::class);
        $this->storesConfig->method('getStoresConfigByPath')->willReturnCallback(
            function (string $path): array {
                if ($path === 'payment/btcpay/btcpay_store_id') {
                    return $this->btcPayStores;
                }
                return [];
            }
        );

        $this->service = new BTCPayService(
            $resource,
            $this->createMock(ScopeConfigInterface::class),
            $this->createMock(OrderRepository::class),
            $this->createMock(OrderFactory::class),
            $this->createMock(OrderResource::class),
            $this->createMock(TransactionFactory::class),
            $this->createMock(LoggerInterface::class),
            $this->createMock(Url::class),
            $this->createMock(StoreManagerInterface::class),
            $this->configWriter,
            $this->createMock(ValueFactory::class),
            $collectionFactory,
            $this->createMock(RequestInterface::class),
            $this->storesConfig,
            $this->createMock(ReinitableConfigInterface::class),
            $this->createMock(PriceHelper::class),
            $this->encryptor,
            new Escaper(),
            $this->createMock(LockManagerInterface::class),
            $this->createMock(DeliveryTracker::class)
        );
    }

    public function testLegacyPlaintextSecretIsReturnedUnchanged(): void
    {
        $this->defaultScopeValue = str_repeat('a', 64);
        $this->encryptor->expects(self::never())->method('decrypt');
        $this->configWriter->expects(self::never())->method('save');

        self::assertSame($this->defaultScopeValue, $this->service->getWebhookSecret(0));
    }

    public function testEncryptedSecretIsDecrypted(): void
    {
        $this->defaultScopeValue = '0:3:encrypted-value';
        $this->encryptor->expects(self::once())
            ->method('decrypt')
            ->with($this->defaultScopeValue)
            ->willReturn(str_repeat('b', 64));
        $this->configWriter->expects(self::never())->method('save');

        self::assertSame(str_repeat('b', 64), $this->service->getWebhookSecret(0));
    }

    public function testMissingSecretIsCreatedAndStoredEncrypted(): void
    {
        $this->defaultScopeValue = null;
        $this->encryptor->expects(self::once())
            ->method('encrypt')
            ->willReturn('0:3:encrypted-value');

        $secret = $this->service->getWebhookSecret(0);

        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string)$secret);
        self::assertSame([BTCPayService::CONFIG_WEBHOOK_SECRET, '0:3:encrypted-value', 'default', 0], $this->savedValues[0]);
    }

    public function testMissingSecretForStoreIsStoredAtStoreScope(): void
    {
        $this->defaultScopeValue = null;
        $this->encryptor->method('encrypt')->willReturn('0:3:encrypted-value');

        $secret = $this->service->getWebhookSecret(1);

        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string)$secret);
        self::assertSame([BTCPayService::CONFIG_WEBHOOK_SECRET, '0:3:encrypted-value', 'stores', 1], $this->savedValues[0]);
    }

    public function testStoreFallsBackToLegacyDefaultSecret(): void
    {
        $this->defaultScopeValue = '0:3:legacy-secret';
        $this->encryptor->method('decrypt')->willReturn('legacy-plain');
        $this->configWriter->expects(self::never())->method('save');

        self::assertSame('legacy-plain', $this->service->getStoredWebhookSecretForStore(1));
    }

    public function testStoreScopeSecretTakesPrecedenceOverLegacy(): void
    {
        $this->defaultScopeValue = '0:3:legacy-secret';
        $this->storeScopeValues = [1 => '0:3:store-secret'];
        $this->encryptor->method('decrypt')->willReturnCallback(
            static fn (string $value): string => $value === '0:3:store-secret' ? 'store-plain' : 'legacy-plain'
        );

        self::assertSame('store-plain', $this->service->getStoredWebhookSecretForStore(1));
        self::assertSame('legacy-plain', $this->service->getStoredWebhookSecretForStore(2));
    }

    public function testUndecryptableSecretReturnsNullWithoutOverwriting(): void
    {
        $this->defaultScopeValue = '0:3:broken-value';
        $this->encryptor->method('decrypt')->willThrowException(new \RuntimeException('Cannot decrypt'));
        $this->configWriter->expects(self::never())->method('save');

        self::assertNull($this->service->getWebhookSecret(0));
    }

    public function testStoredSecretIsNullWhenMissing(): void
    {
        $this->defaultScopeValue = null;

        self::assertNull($this->service->getStoredWebhookSecret());
    }

    public function testStoredSecretReturnsLegacyPlaintext(): void
    {
        $this->defaultScopeValue = str_repeat('c', 64);

        self::assertSame($this->defaultScopeValue, $this->service->getStoredWebhookSecret());
    }

    public function testStoredSecretIsDecrypted(): void
    {
        $this->defaultScopeValue = '0:3:encrypted-value';
        $this->encryptor->method('decrypt')->willReturn('decrypted-secret');

        self::assertSame('decrypted-secret', $this->service->getStoredWebhookSecret());
    }

    public function testHasStoreWebhookSecretReflectsStoreScopeOnly(): void
    {
        // Legacy default-scope secret does not count as a per-store secret.
        $this->defaultScopeValue = '0:3:legacy-secret';
        self::assertFalse($this->service->hasStoreWebhookSecret(1));
        self::assertFalse($this->service->hasStoreWebhookSecret(0));

        $this->storeScopeValues = [1 => '0:3:store-secret'];
        self::assertTrue($this->service->hasStoreWebhookSecret(1));
        self::assertFalse($this->service->hasStoreWebhookSecret(2));
    }

    public function testSecretsForBtcPayStoreResolvesOwningStore(): void
    {
        $this->defaultScopeValue = '0:3:legacy-secret';
        $this->storeScopeValues = [1 => '0:3:store-a-secret'];
        $this->btcPayStores = [1 => 'btcpay-a', 2 => 'btcpay-b'];
        $this->encryptor->method('decrypt')->willReturnCallback(
            static function (string $value): string {
                switch ($value) {
                    case '0:3:store-a-secret':
                        return 'store-a-plain';
                    case '0:3:legacy-secret':
                        return 'legacy-plain';
                    default:
                        throw new \RuntimeException('Cannot decrypt');
                }
            }
        );

        // Store 1 owns btcpay-a and has its own per-store secret.
        self::assertSame(['store-a-plain'], $this->service->getWebhookSecretsForBtcPayStore('btcpay-a'));

        // Store 2 owns btcpay-b and still falls back to the legacy secret.
        self::assertSame(['legacy-plain'], $this->service->getWebhookSecretsForBtcPayStore('btcpay-b'));

        // An unknown BTCPay store has no authorized secrets at all.
        self::assertSame([], $this->service->getWebhookSecretsForBtcPayStore('unknown'));
        self::assertSame([], $this->service->getWebhookSecretsForBtcPayStore(''));
    }

    public function testSecretsForSharedBtcPayStoreIncludeAllOwners(): void
    {
        // Two Magento stores point at the same BTCPay store; BTCPay fires every
        // webhook of that store, so both secrets must be accepted.
        $this->defaultScopeValue = '0:3:legacy-secret';
        $this->storeScopeValues = [1 => '0:3:store-a-secret'];
        $this->btcPayStores = [1 => 'btcpay-shared', 2 => 'btcpay-shared'];
        $this->encryptor->method('decrypt')->willReturnCallback(
            static function (string $value): string {
                switch ($value) {
                    case '0:3:store-a-secret':
                        return 'store-a-plain';
                    case '0:3:legacy-secret':
                        return 'legacy-plain';
                    default:
                        throw new \RuntimeException('Cannot decrypt');
                }
            }
        );

        $secrets = $this->service->getWebhookSecretsForBtcPayStore('btcpay-shared');

        self::assertCount(2, $secrets);
        self::assertContains('store-a-plain', $secrets);
        self::assertContains('legacy-plain', $secrets);
    }
}
