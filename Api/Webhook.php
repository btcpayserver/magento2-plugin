<?php
declare(strict_types=1);

namespace Storefront\BTCPay\Api;

use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Webapi\Rest\Request;
use RuntimeException;
use Storefront\BTCPay\Model\BTCPay\BTCPayService;
use Storefront\BTCPay\Model\Webhook\DeliveryTracker;

class Webhook implements WebhookInterface
{
    /**
     * @var BTCPayService
     */
    private $btcPayService;
    /**
     * @var Request
     */
    private $request;
    /**
     * @var DeliveryTracker
     */
    private $deliveryTracker;

    public function __construct(
        BTCPayService $btcPayService,
        Request $request,
        DeliveryTracker $deliveryTracker
    ) {
        $this->btcPayService = $btcPayService;
        $this->request = $request;
        $this->deliveryTracker = $deliveryTracker;
    }

    /**
     * @return bool
     * @throws InputException
     * @throws LocalizedException
     * @throws NoSuchEntityException
     */
    public function process(): bool
    {
        $logPayment = false;
        $postedString = $this->request->getContent();
        if (!$postedString) {
            throw new RuntimeException('No data posted. Cannot process BTCPay Server Webhook.');
        }
        $data = \json_decode($postedString, true);
        $signatureHeader = $this->request->getHeader('BTCPay-Sig');

        if ($signatureHeader) {
            // The signature must verify against the secret of the Magento store
            // that owns the BTCPay store in the body, so a secret from one store
            // cannot authorize events for another.
            $btcpayStoreId = isset($data['storeId']) && is_string($data['storeId']) ? $data['storeId'] : '';
            $secrets = $this->btcPayService->getWebhookSecretsForBtcPayStore($btcpayStoreId);

            $validSignature = false;
            foreach ($secrets as $secret) {
                $expectedHeader = 'sha256=' . hash_hmac('sha256', $postedString, $secret);

                if (hash_equals($expectedHeader, (string)$signatureHeader)) {
                    $validSignature = true;
                    break;
                }
            }

            if (!$validSignature) {
                // TODO is there a better way to trigger a 403 Access Denied?
                throw new RuntimeException('Access Denied');
            }

            // Event "Invoice created"
            // {
            //  "deliveryId": "string",
            //  "webhookId": "string",
            //  "originalDeliveryId": "string",
            //  "isRedelivery": true,
            //  "type": "InvoiceCreated",
            //  "timestamp": 1592312018,
            //  "storeId": "string",
            //  "invoiceId": "string"
            //}

            // Event "Invoice expired"
            // Same as "Invoice created", but contains an extra field: "partiallyPaid" true/false

            // Event "InvoiceReceivedPayment"
            // Same as "Invoice created", but contains an extra field: "afterExpiration" true/false

            // Event "Invoice processing"
            // Same as "Invoice created", but contains an extra field: "overPaid" true/false

            // Event "Invoice invalid"
            // Same as "Invoice created", but contains an extra field: "manuallyMarked" true/false

            // Event "Invoice settled"
            // Same as "Invoice created", but contains an extra field: "manuallyMarked" true/false

            $btcpayInvoiceId = $data['invoiceId'] ?? null;
            $dataType = $data['type'];

            // A redelivery is the same event as the delivery it refers to.
            // Deduplicating on the original ID also makes BTCPay retries
            // idempotent once the original delivery has been processed.
            $deliveryId = $data['deliveryId'] ?? null;
            if (!empty($data['isRedelivery']) && !empty($data['originalDeliveryId'])) {
                $deliveryId = $data['originalDeliveryId'];
            }
            if (!is_string($deliveryId) || $deliveryId === '') {
                $deliveryId = null;
            }

            // Only use the "id" field from the POSTed data and discard the rest. We are not trusting the other posted data.
            unset($data);
            if ($btcpayInvoiceId) {

                if ($dataType === 'InvoiceReceivedPayment') {
                    $logPayment = true;
                }

                if ($deliveryId !== null) {
                    $claim = $this->deliveryTracker->claim($deliveryId, $btcpayInvoiceId, $dataType);

                    if ($claim === DeliveryTracker::CLAIM_COMPLETED) {
                        // This delivery was already fully processed. Do not
                        // touch the invoice, the order, or the local
                        // invoice record again.
                        return true;
                    }

                    if ($claim === DeliveryTracker::CLAIM_PROCESSING) {
                        // Another request is processing this delivery (or a
                        // worker died mid-processing and its claim is not
                        // stale yet). Answer with an error so BTCPay
                        // redelivers: acknowledging here would swallow the
                        // event, because BTCPay's fast retries (10 s / 1 min)
                        // all land inside the claim TTL and would stop
                        // retrying after the last one.
                        throw new RuntimeException('BTCPay webhook delivery is already being processed.');
                    }
                }

                try {
                    // markProcessed() for the claim runs inside the same DB
                    // transaction as the order processing, so a crash after
                    // the commit can never produce duplicate side effects.
                    $this->btcPayService->updateInvoice($btcpayStoreId, $btcpayInvoiceId, $logPayment, $deliveryId);
                } catch (\Throwable $e) {
                    if ($deliveryId !== null) {
                        // Processing failed, so allow BTCPay to retry.
                        $this->deliveryTracker->release($deliveryId);
                    }
                    throw $e;
                }

                return true;
            }

        }
        // TODO is there a better way to trigger a 400 Bad Request?
        throw new RuntimeException('Invalid data POSTed');
    }
}
