<?php
declare(strict_types=1);

namespace Storefront\BTCPay\Test\Unit\Model\Webhook;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Storefront\BTCPay\Model\Webhook\DeliveryTracker;

class DeliveryTrackerTest extends TestCase
{
    private const TABLE = 'btcpay_webhook_deliveries';

    /**
     * @var AdapterInterface
     */
    private $adapter;

    /**
     * @var DeliveryTracker
     */
    private $tracker;

    protected function setUp(): void
    {
        $this->adapter = $this->createMock(AdapterInterface::class);
        $this->adapter->method('getTableName')->willReturn(self::TABLE);

        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->adapter);

        $this->tracker = new DeliveryTracker(
            $resource,
            $this->createMock(LoggerInterface::class)
        );
    }

    public function testClaimInsertsProcessingDelivery(): void
    {
        $this->adapter->expects(self::once())->method('delete');
        $this->adapter->expects(self::once())
            ->method('insert')
            ->with(self::TABLE, self::callback(function (array $data): bool {
                return $data['delivery_id'] === 'delivery-1'
                    && $data['invoice_id'] === 'invoice-1'
                    && $data['event_type'] === 'InvoiceSettled'
                    && $data['status'] === 'processing'
                    && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $data['created_at']) === 1;
            }));

        self::assertSame(DeliveryTracker::CLAIM_ACQUIRED, $this->tracker->claim('delivery-1', 'invoice-1', 'InvoiceSettled'));
    }

    public function testCompletedDeliveryIsReportedAsCompleted(): void
    {
        $this->adapter->method('delete');
        $this->adapter->method('insert')->willThrowException(new \Exception('Duplicate entry'));
        // Conflict with a completed claim; no stale processing claim to steal.
        $this->adapter->method('update')->willReturn(0);
        $this->mockFetchOne('completed');

        self::assertSame(DeliveryTracker::CLAIM_COMPLETED, $this->tracker->claim('delivery-1', 'invoice-1', 'InvoiceSettled'));
    }

    public function testInFlightProcessingClaimIsReportedAsProcessing(): void
    {
        $this->adapter->method('delete');
        $this->adapter->method('insert')->willThrowException(new \Exception('Duplicate entry'));
        // Another request is processing right now: the atomic steal UPDATE
        // matches no rows (created_at is fresh).
        $this->adapter->expects(self::once())
            ->method('update')
            ->with(self::TABLE, self::callback(function (array $data): bool {
                return preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string)$data['created_at']) === 1;
            }), self::callback(function (array $where): bool {
                return $where['delivery_id = ?'] === 'delivery-1'
                    && $where['status = ?'] === 'processing'
                    && isset($where['created_at < ?']);
            }))
            ->willReturn(0);
        $this->mockFetchOne('processing');

        self::assertSame(DeliveryTracker::CLAIM_PROCESSING, $this->tracker->claim('delivery-1', 'invoice-1', 'InvoiceSettled'));
    }

    public function testOrphanedProcessingClaimIsStolenAfterTtl(): void
    {
        $this->adapter->method('delete');
        $this->adapter->method('insert')->willThrowException(new \Exception('Duplicate entry'));
        // The claim is older than the TTL: the atomic steal UPDATE wins for
        // exactly one concurrent retry.
        $this->adapter->expects(self::once())->method('update')->willReturn(1);

        self::assertSame(DeliveryTracker::CLAIM_ACQUIRED, $this->tracker->claim('delivery-1', 'invoice-1', 'InvoiceSettled'));
    }

    public function testClaimFailureIsRethrownWhenDeliveryIsNotStored(): void
    {
        $this->adapter->method('delete');
        $this->adapter->method('insert')->willThrowException(new \Exception('Table missing'));
        $this->adapter->method('update')->willReturn(0);
        $this->mockFetchOne(false);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Table missing');

        $this->tracker->claim('delivery-1', 'invoice-1', 'InvoiceSettled');
    }

    public function testMarkProcessedCompletesClaim(): void
    {
        $this->adapter->expects(self::once())
            ->method('update')
            ->with(self::TABLE, ['status' => 'completed'], ['delivery_id = ?' => 'delivery-1']);

        $this->tracker->markProcessed('delivery-1');
    }

    public function testReleaseDeletesDelivery(): void
    {
        $this->adapter->expects(self::once())
            ->method('delete')
            ->with(self::TABLE, ['delivery_id = ?' => 'delivery-1']);

        $this->tracker->release('delivery-1');
    }

    public function testIsClaimedReturnsTrueWhenRowExists(): void
    {
        $this->mockFetchOne('completed');

        self::assertTrue($this->tracker->isClaimed('delivery-1'));
    }

    public function testIsClaimedReturnsFalseWhenRowIsMissing(): void
    {
        $this->mockFetchOne(false);

        self::assertFalse($this->tracker->isClaimed('delivery-1'));
    }

    /**
     * @param mixed $value
     */
    private function mockFetchOne($value): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('limit')->willReturnSelf();

        $this->adapter->method('select')->willReturn($select);
        $this->adapter->method('fetchOne')->willReturn($value);
    }
}
