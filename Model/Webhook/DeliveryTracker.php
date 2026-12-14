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
 *
 * claim() distinguishes three outcomes because the webhook endpoint must only
 * acknowledge deliveries that were actually processed (or safely already
 * processed): an in-flight claim must be answered with a retryable error, not
 * success, or BTCPay's fast retries (10 s / 1 min) would exhaust themselves
 * while the orphaned event is never processed.
 */
class DeliveryTracker
{
    public const CLAIM_ACQUIRED = 'acquired';
    public const CLAIM_PROCESSING = 'processing';
    public const CLAIM_COMPLETED = 'completed';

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
     * @return string One of the CLAIM_* constants:
     *                - CLAIM_ACQUIRED: this request owns the delivery and must
     *                  process it (fresh claim, or an orphaned "processing"
     *                  claim was stolen after its TTL).
     *                - CLAIM_PROCESSING: another request is processing the
     *                  delivery right now (or died recently, within the TTL).
     *                  The caller must answer with a retryable error so
     *                  BTCPay redelivers instead of acknowledging unprocessed
     *                  work.
     *                - CLAIM_COMPLETED: the delivery was fully processed by an
     *                  earlier request. The caller can safely acknowledge it.
     * @throws \Exception When the claim fails for a reason other than an
     *                    existing claim for this delivery ID.
     */
    public function claim(string $deliveryId, ?string $invoiceId, ?string $eventType): string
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

            return self::CLAIM_ACQUIRED;
        } catch (\Exception $e) {
            // An orphaned processing claim (worker died between claim and
            // completion) may be stolen atomically; the winner refreshes the
            // timestamp so concurrent retries cannot all win.
            if ($this->stealStaleProcessingClaim($deliveryId)) {
                return self::CLAIM_ACQUIRED;
            }

            switch ($this->getClaimStatus($deliveryId)) {
                case self::STATUS_COMPLETED:
                    return self::CLAIM_COMPLETED;
                case self::STATUS_PROCESSING:
                    return self::CLAIM_PROCESSING;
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
        return $this->getClaimStatus($deliveryId) !== false;
    }

    /**
     * @return string|false The claim status ("processing"/"completed") or
     *                       false when no claim exists for the delivery ID.
     */
    private function getClaimStatus(string $deliveryId)
    {
        $table = $this->db->getTableName(self::TABLE);
        $select = $this->db->select()
            ->from($table, ['status'])
            ->where('delivery_id = ?', $deliveryId)
            ->limit(1);

        $status = $this->db->fetchOne($select);

        return ($status === false || $status === null) ? false : (string)$status;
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
