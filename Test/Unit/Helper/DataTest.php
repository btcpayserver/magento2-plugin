<?php
declare(strict_types=1);

namespace Storefront\BTCPay\Test\Unit\Helper;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Escaper;
use Magento\Store\Api\StoreRepositoryInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Storefront\BTCPay\Helper\Data;
use Storefront\BTCPay\Model\BTCPay\BTCPayService;

class DataTest extends TestCase
{
    public function testSuperfluousPermissionIsEscapedInInstallationError(): void
    {
        $btcPayService = $this->createMock(BTCPayService::class);
        $btcPayService->method('getApiKeyPermissions')->willReturn([
            'btcpay.store.canviewinvoices',
            '<script>alert(1)</script>',
        ]);

        $errors = $this->createHelper($btcPayService)->getInstallationErrors(0, false);
        $rendered = implode("\n", array_map('strval', $errors));

        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $rendered);
        self::assertStringNotContainsString('<script>alert(1)</script>', $rendered);
    }

    public function testMissingPermissionIsEscapedInInstallationError(): void
    {
        $maliciousStoreId = '<script>alert(2)</script>';

        $btcPayService = $this->createMock(BTCPayService::class);
        $btcPayService->method('getApiKeyPermissions')->willReturn([
            'btcpay.store.canviewinvoices:' . $maliciousStoreId,
        ]);

        $errors = $this->createHelper($btcPayService)->getInstallationErrors(0, false);
        $rendered = implode("\n", array_map('strval', $errors));

        self::assertStringContainsString('&lt;script&gt;alert(2)&lt;/script&gt;', $rendered);
        self::assertStringNotContainsString('<script>alert(2)</script>', $rendered);
    }

    public function testWebhookSecretIsReadThroughService(): void
    {
        $btcPayService = $this->createMock(BTCPayService::class);
        $btcPayService->expects(self::once())
            ->method('getStoredWebhookSecret')
            ->willReturn('decrypted-secret');

        self::assertSame(
            'decrypted-secret',
            $this->createHelper($btcPayService)->getWebhookSecret()
        );
    }

    /**
     * @param array<string, mixed> $webhookData
     */
    private function createInstallServiceMock(array $webhookData, ?string $storedWebhookId, bool $expectsMigration): BTCPayService
    {
        $btcPayService = $this->createMock(BTCPayService::class);
        $btcPayService->method('getApiKey')->willReturn('api-key');
        $btcPayService->method('getBtcPayStore')->willReturn('btc-store-1');
        $btcPayService->method('getWebhookUrl')->willReturn('https://shop.example/rest/V2/btcpay/webhook');
        $btcPayService->method('getAllWebhooksForStoreUrl')->willReturn($webhookData === [] ? [] : [$webhookData]);
        $btcPayService->method('hasStoreWebhookSecret')->willReturn(true);
        $btcPayService->method('getStoredWebhookId')->willReturn($storedWebhookId);

        if ($expectsMigration) {
            $btcPayService->expects(self::once())
                ->method('migrateLegacyWebhookSecret')
                ->willReturn(true);
        } else {
            $btcPayService->expects(self::never())
                ->method('migrateLegacyWebhookSecret');
        }

        return $btcPayService;
    }

    private function healthyWebhookData(): array
    {
        return [
            'id' => 'webhook-1',
            'enabled' => true,
            'automaticRedelivery' => true,
            'authorizedEvents' => ['everything' => true, 'specificEvents' => []],
            'url' => 'https://shop.example/rest/V2/btcpay/webhook',
        ];
    }

    public function testHealthyWebhookWithMatchingStoredIdIsAccepted(): void
    {
        $btcPayService = $this->createInstallServiceMock($this->healthyWebhookData(), 'webhook-1', false);

        self::assertTrue($this->createHelper($btcPayService)->installWebhookIfNeeded(1, true));
    }

    public function testMissingStoredWebhookIdIsTreatedAsNeedingMigration(): void
    {
        // A remote webhook exists but no local registration: a locally created
        // secret may not match the remote webhook's secret, so the helper must
        // migrate (re-register + store both atomically) instead of reporting
        // a healthy installation.
        $btcPayService = $this->createInstallServiceMock($this->healthyWebhookData(), null, true);

        self::assertTrue($this->createHelper($btcPayService)->installWebhookIfNeeded(1, true));
    }

    public function testMissingStoredWebhookIdIsReportedUnhealthyWithoutAutoCreate(): void
    {
        $btcPayService = $this->createInstallServiceMock($this->healthyWebhookData(), null, false);

        self::assertFalse($this->createHelper($btcPayService)->installWebhookIfNeeded(1, false));
    }

    public function testMismatchedStoredWebhookIdIsTreatedAsNeedingMigration(): void
    {
        $btcPayService = $this->createInstallServiceMock($this->healthyWebhookData(), 'other-webhook', true);

        self::assertTrue($this->createHelper($btcPayService)->installWebhookIfNeeded(1, true));
    }

    public function testMissingWebhookIsNotCreatedWithoutAutoCreate(): void
    {
        $btcPayService = $this->createInstallServiceMock([], 'webhook-1', false);
        $btcPayService->expects(self::never())->method('createWebhook');

        self::assertFalse($this->createHelper($btcPayService)->installWebhookIfNeeded(1, false));
    }

    private function createHelper(BTCPayService $btcPayService): Data
    {
        $escaper = $this->createMock(Escaper::class);
        $escaper->method('escapeHtml')->willReturnCallback(function ($value) {
            return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        });

        $lockManager = $this->createMock(\Magento\Framework\Lock\LockManagerInterface::class);
        $lockManager->method('lock')->willReturn(true);

        return new Data(
            $btcPayService,
            $this->createMock(ScopeConfigInterface::class),
            $this->createMock(CacheInterface::class),
            $this->createMock(LoggerInterface::class),
            $this->createMock(StoreRepositoryInterface::class),
            $this->createMock(StoreManagerInterface::class),
            $escaper,
            $lockManager
        );
    }
}
