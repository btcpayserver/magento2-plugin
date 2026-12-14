<?php
declare(strict_types=1);

namespace Storefront\BTCPay\Model\Webhook;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Psr\Log\LoggerInterface;

/**
 * Tracks BTCPay webhook deliveries that have already been processed.
 *
 * A delivery is claimed ("processing") before it is processed and marked
 * "completed" after its processing committed. Concurrent or replayed requests
 * carrying the same delivery ID cannot change the invoice or order a second
 * time. If processing throws, the claim is released so a later retry can
 * process the delivery. If the worker dies between claim and completion, the
 * claim stays "processing" and is stolen by a retrying delivery after a TTL —
 * a hard crash therefore does not swallow the event.
 */
class DeliveryTracker
{
    private const TABLE = 'btcpay_webhook_deliveries';

    private const STATUS_PROCESSING = 'processing';
    private const STATUS_COMPLETED = 'completed';

    /**
     * Deliveries older than this are pruned. Replaying an event after this
     * window is still safe because invoice status changes are conditional.
     */
    private const RETENTION_DAYS = 30;

    /**
     * A claim stuck in "processing" for longer than this is considered
     * orphaned (the worker died before completing or releasing it) and may be
     * stolen by a retrying delivery. Must be comfortably longer than the
     * longest legitimate processing run.
     */
    private const PROCESSING_TTL_SECONDS = 300;

    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @var LoggerInterface
     */
    private $logger;

    public function __construct(ResourceConnection $resource, LoggerInterface $logger)
    {
        $this->db = $resource->getConnection();
        $this->logger = $logger;
    }

    /**
     * Atomically claim a delivery ID for processing.
     *
     * @return bool True when this request owns the delivery, false when it was
     *              already claimed by an in-flight request or already
     *              processed by an earlier one.
     * @throws \Exception When the claim fails for a reason other than an
     *                    existing claim for this delivery ID.
     */
    public function claim(string $deliveryId, ?string $invoiceId, ?string $eventType): bool
    {
        $table = $this->db->getTableName(self::TABLE);
        $this->prune($table);

        try {
            $this->db->insert($table, [
                'delivery_id' => $deliveryId,
                'invoice_id' => $invoiceId,
                'event_type' => $eventType,
                'status' => self::STATUS_PROCESSING,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);

            return true;
        } catch (\Exception $e) {
            // An orphaned processing claim (worker died between claim and
            // completion) may be stolen atomically; the winner refreshes the
            // timestamp so concurrent retries cannot all win.
            if ($this->stealStaleProcessingClaim($deliveryId)) {
                return true;
            }

            if ($this->isClaimed($deliveryId)) {
                // A completed claim means the delivery was fully processed. A
                // fresh processing claim means another request is working on
                // it right now. Neither may be processed a second time.
                return false;
            }

            throw $e;
        }
    }

    /**
     * Mark a claimed delivery as fully processed. Claim rows stay (dedup for
     * BTCPay retries and replays) until the retention prune removes them.
     */
    public function markProcessed(string $deliveryId): void
    {
        $table = $this->db->getTableName(self::TABLE);
        $this->db->update(
            $table,
            ['status' => self::STATUS_COMPLETED],
            ['delivery_id = ?' => $deliveryId]
        );
    }

    /**
     * Release a claim after processing failed so the delivery can be retried.
     */
    public function release(string $deliveryId): void
    {
        $table = $this->db->getTableName(self::TABLE);
        $this->db->delete($table, ['delivery_id = ?' => $deliveryId]);
    }

    public function isClaimed(string $deliveryId): bool
    {
        $table = $this->db->getTableName(self::TABLE);
        $select = $this->db->select()
            ->from($table, ['status'])
            ->where('delivery_id = ?', $deliveryId)
            ->limit(1);

        $status = $this->db->fetchOne($select);

        return $status !== false && $status !== null;
    }

    /**
     * Steal an orphaned "processing" claim, atomically.
     *
     * A claim is orphaned when its worker died between claiming and completing
     * (hard crash, killed worker, server restart): no exception handler ran,
     * so the claim was never released. After the TTL a retrying delivery takes
     * the claim over by refreshing its timestamp; only one concurrent retry
     * can win the atomic UPDATE.
     */
    public function stealStaleProcessingClaim(string $deliveryId): bool
    {
        $table = $this->db->getTableName(self::TABLE);

        $stolen = $this->db->update($table, ['created_at' => gmdate('Y-m-d H:i:s')], [
            'delivery_id = ?' => $deliveryId,
            'status = ?' => self::STATUS_PROCESSING,
            'created_at < ?' => gmdate('Y-m-d H:i:s', time() - self::PROCESSING_TTL_SECONDS),
        ]);

        return $stolen === 1;
    }

    private function prune(string $table): void
    {
        $cutoff = gmdate('Y-m-d H:i:s', time() - self::RETENTION_DAYS * 86400);

        try {
            $this->db->delete($table, ['created_at < ?' => $cutoff]);
        } catch (\Throwable $e) {
            // Pruning is best-effort and must never block webhook processing.
            $this->logger->warning(
                'Could not prune processed BTCPay webhook deliveries: ' . $e->getMessage()
            );
        }
    }
}
