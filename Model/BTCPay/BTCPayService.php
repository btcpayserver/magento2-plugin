<?php
declare(strict_types=1);
/**
 * Integrates BTCPay Server with Magento 2 for online payments
 * @copyright Copyright © 2019-2021 Storefront bv. All rights reserved.
 * @author    Wouter Samaey - wouter.samaey@storefront.be
 *
 * This file is part of Storefront/BTCPay.
 *
 * Storefront/BTCPay is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 */

namespace Storefront\BTCPay\Model\BTCPay;

use BTCPayServer\Client\InvoiceCheckoutOptions;
use BTCPayServer\Result\Invoice as BTCPayServerInvoice;
use BTCPayServer\Util\PreciseNumber;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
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
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Pricing\Helper\Data;
use Magento\Framework\Url;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\OrderRepository;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\StoresConfig;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Storefront\BTCPay\Model\BTCPay\Exception\ForbiddenException;
use Storefront\BTCPay\Model\Invoice;
use Storefront\BTCPay\Model\OrderStatuses;
use Storefront\BTCPay\Model\Security\PaymentDataValidator;
use Storefront\BTCPay\Model\Webhook\DeliveryTracker;

class BTCPayService
{
    const CONFIG_API_KEY = 'payment/btcpay/api_key';
    const CONFIG_WEBHOOK_SECRET = 'payment/btcpay/webhook_secret';
    const CONFIG_WEBHOOK_ID = 'payment/btcpay/webhook_id';
    const CONFIG_SEND_CUSTOMER_DATA = 'payment/btcpay/send_customer_data';
    const CONFIG_PAIRING_TOKEN = 'payment/btcpay/pairing_token';

    /**
     * Pairing tokens expire one hour after they have been minted.
     */
    const PAIRING_TOKEN_TTL = 3600;

    /**
     * Prefix of the per-order lock shared by webhook settlement processing and
     * the Cart/Restore controller so their mutations cannot interleave.
     */
    const ORDER_LOCK_PREFIX = 'btcpay_order_';

    /**
     * Seconds to wait for a per-order lock before giving up. Callers fail
     * closed: webhook processing throws (BTCPay retries), Restore redirects
     * back to the cart.
     */
    const ORDER_LOCK_TIMEOUT = 10;

    /**
     * @var ScopeConfigInterface
     */
    private $scopeConfig;

    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @var OrderRepository
     */
    private $orderRepository;

    /**
     * @var OrderFactory
     */
    private $orderFactory;

    /**
     * @var OrderResource
     */
    private $orderResource;

    /**
     * @var TransactionFactory
     */
    private $transactionFactory;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @var Url $urlBuilder
     */
    private $urlBuilder;

    /**
     * @var StoreManagerInterface $storeManager
     */
    private $storeManager;

    /**
     * @var WriterInterface $configWriter
     */
    private $configWriter;

    /**
     * @var ValueFactory
     */
    private $configValueFactory;

    /**
     * @var CollectionFactory $configCollectionFactory
     */
    private $configCollectionFactory;

    /**
     * @var RequestInterface $request
     */
    private $request;

    /**
     * @var StoresConfig $storesConfig
     */
    private $storesConfig;

    /**
     * @var ReinitableConfigInterface $reinitableConfig
     */
    private $reinitableConfig;

    /**
     * @var Data $priceHelper
     */
    private $priceHelper;

    /**
     * @var PaymentDataValidator
     */
    private $paymentDataValidator;

    /**
     * @var EncryptorInterface
     */
    private $encryptor;

    /**
     * @var Escaper
     */
    private $escaper;

    /**
     * @var LockManagerInterface
     */
    private $lockManager;

    /**
     * @var DeliveryTracker
     */
    private $deliveryTracker;


    public function __construct(ResourceConnection $resource, ScopeConfigInterface $scopeConfig, OrderRepository $orderRepository, OrderFactory $orderFactory, OrderResource $orderResource, TransactionFactory $transactionFactory, LoggerInterface $logger, Url $urlBuider, StoreManagerInterface $storeManager, WriterInterface $configWriter, ValueFactory $configValueFactory, CollectionFactory $configCollectionFactory, RequestInterface $request, StoresConfig $storesConfig, ReinitableConfigInterface $reinitableConfig, Data $priceHelper, EncryptorInterface $encryptor, Escaper $escaper, LockManagerInterface $lockManager, DeliveryTracker $deliveryTracker)
    {
        $this->scopeConfig = $scopeConfig;
        $this->db = $resource->getConnection();
        $this->orderRepository = $orderRepository;
        $this->orderFactory = $orderFactory;
        $this->orderResource = $orderResource;
        $this->transactionFactory = $transactionFactory;
        $this->logger = $logger;
        $this->urlBuilder = $urlBuider;
        $this->storeManager = $storeManager;
        $this->configWriter = $configWriter;
        $this->configValueFactory = $configValueFactory;
        $this->configCollectionFactory = $configCollectionFactory;
        $this->request = $request;
        $this->storesConfig = $storesConfig;
        $this->reinitableConfig = $reinitableConfig;
        $this->priceHelper = $priceHelper;
        $this->encryptor = $encryptor;
        $this->escaper = $escaper;
        $this->lockManager = $lockManager;
        $this->deliveryTracker = $deliveryTracker;
    }

    /**
     * @param int $storeId
     * @return Client
     */
    private function getClient(int $storeId): Client
    {
        $host = $this->getHost($storeId);
        $port = $this->getPort($storeId);
        $scheme = $this->getScheme($storeId);

        $client = new Client(['base_uri' => $scheme . '://' . $host . ':' . $port]);

        return $client;
    }

    public function getBtcPayServerBaseUrl(): ?string
    {
        $r = $this->getStoreConfig('payment/btcpay/btcpay_base_url', 0);

        if (!$r) {
            return null;
        }

        $r = rtrim((string)$r, '/') . '/';
        return $r;
    }

    /**
     * @param Order $order
     * @return Invoice
     * @throws NoSuchEntityException
     * @throws \JsonException
     */
    public function createInvoice(Order $order, ?string $returnReference = null): array
    {
        $magentoStoreId = (int)$order->getStoreId();
        $btcPayStoreId = $this->getBtcPayStore($magentoStoreId);
        if (!$btcPayStoreId) {
            throw new \Storefront\BTCPay\Model\BTCPay\Exception\NoBtcPayStoreConfigured();
        }
        $client = new \BTCPayServer\Client\Invoice($this->getBtcPayServerBaseUrl(), $this->getApiKey('default', 0));

        // TODO limit payment methods. By default all methods are shown.
        $paymentMethods = null;
        // Example: array with 'BTC', 'BTC-LightningNetwork'

        $expirationMinutes = null;

        if ($returnReference !== null
            && preg_match('/^[a-f0-9]{64}$/D', $returnReference) === 1
        ) {
            $returnUrl = $order->getStore()->getUrl('btcpay/redirect/returnreference', [
                'reference' => $returnReference,
                '_secure' => true,
                '_nosid' => true,
            ]);
        } else {
            // Invoice creation outside a browser checkout (for example via CLI)
            // must not put order access credentials in BTCPay's public metadata.
            $returnUrl = $order->getStore()->getUrl('checkout/cart', [
                '_secure' => true,
                '_nosid' => true,
            ]);
        }

        $orderLocale = $this->getStoreConfig('general/locale/code', $magentoStoreId);
        $defaultLanguage = str_replace('_', '-', $orderLocale);

        $postData = [];
        $postData['amount'] = PreciseNumber::parseString((string)$order->getGrandTotal());
        $postData['currency'] = $order->getOrderCurrencyCode();
        $postData['metadata']['physical'] = !$order->getIsVirtual();
        $postData['metadata']['taxIncluded'] = $order->getTaxAmount() > 0;

        $buyerEmail = null;
        if ($this->scopeConfig->isSetFlag(
            self::CONFIG_SEND_CUSTOMER_DATA,
            ScopeInterface::SCOPE_STORE,
            $magentoStoreId
        )) {
            $ba = $order->getBillingAddress();
            $sa = ($order->getIsVirtual() || $order->getIsDownloadable())
                ? $ba
                : $order->getShippingAddress();
            $buyerEmail = $order->getCustomerEmail();

            $postData['metadata']['buyerName'] = trim($ba->getCompany() . ', ' . $order->getCustomerName(), ', ');
            $postData['metadata']['buyerCountry'] = $sa->getCountryId();
            $postData['metadata']['buyerZip'] = $sa->getPostcode();
            $postData['metadata']['buyerCity'] = $sa->getCity();
            $postData['metadata']['buyerState'] = $sa->getRegionCode();
            $postData['metadata']['buyerAddress1'] = $sa->getStreetLine(1);
            $postData['metadata']['buyerAddress2'] = $sa->getStreetLine(2);
            $postData['metadata']['buyerPhone'] = $ba->getTelephone();
            $postData['metadata']['buyerAddress3'] = $sa->getStreetLine(3);
            $postData['metadata']['buyerCompany'] = $ba->getCompany();
            $postData['metadata']['buyerFirstname'] = $order->getCustomerFirstname();
            $postData['metadata']['buyerMiddlename'] = $order->getCustomerMiddlename();
            $postData['metadata']['buyerLastname'] = $order->getCustomerLastname();
        }

        //$postData['metadata']['posData'] = null;
        // $postData['metadata']['itemCode'] = '';
        // $postData['metadata']['itemDesc'] = '';
        // $postData['checkout']['speedPolicy'] = $speedPolicy;
        // $btcpayInvoice['checkout']['paymentMethods'] = $paymentMethods;
        // $btcpayInvoice['checkout']['monitoringMinutes'] = 90;
        // $btcpayInvoice['checkout']['paymentTolerance'] = 0;
        $postData['checkout']['redirectURL'] = $returnUrl;
        $postData['checkout']['redirectAutomatically'] = true;
        $postData['checkout']['defaultLanguage'] = $defaultLanguage;

        $checkoutOptions = InvoiceCheckoutOptions::create(null, null, null, null, null, $returnUrl, true, $defaultLanguage);

        $invoice = $client->createInvoice(
            $btcPayStoreId,
            $postData['currency'],
            $postData['amount'],
            $order->getIncrementId(),
            $buyerEmail,
            $postData['metadata'],
            $checkoutOptions
        );

        $this->getPaymentDataValidator()->assertInvoiceMatchesOrder(
            $order,
            $invoice,
            $invoice->getId(),
            $btcPayStoreId
        );

        // These local association values must come from Magento, not from the
        // remote response that saveInvoiceInDb() persists.
        $invoiceData = $invoice->getData();
        $invoiceData['metadata']['magentoOrderId'] = $order->getId();
        $invoiceData['metadata']['magentoStoreId'] = $magentoStoreId;

        return $invoiceData;

        // Example:
        // {
        //  "id": "7ePcu635UAV9CiGBKDDQvr",
        //  "checkoutLink": "https:\/\/mybtcpay.com\/i\/7ePcu635UAV9CiGBKDDQvr",
        //  "status": "New",
        //  "additionalStatus": "None",
        //  "monitoringExpiration": 1622043882,
        //  "expirationTime": 1622040282,
        //  "createdTime": 1622039382,
        //  "amount": "166.0000",
        //  "currency": "EUR",
        //  "metadata": {
        //    "orderId": "1",
        //    "buyerName": "ACME Corp, Test Tester",
        //    "buyerEmail": "test.tester@acme.com",
        //    "buyerCountry": "US",
        //    "buyerZip": "1000",
        //    "buyerCity": "Test City",
        //    "buyerState": "TE",
        //    "buyerAddress1": "Test Street",
        //    "buyerAddress2": "100",
        //    "buyerPhone": "+123456789101",
        //    "physical": true,
        //    "taxIncluded": false,
        //    "orderIncrementId": "000000001"
        //  },
        //  "checkout": {
        //    "speedPolicy": "MediumSpeed",
        //    "paymentMethods": [
        //      "BTC"
        //    ],
        //    "expirationMinutes": 15,
        //    "monitoringMinutes": 60,
        //    "paymentTolerance": 0,
        //    "redirectURL": "http:\/\/domain.com\/btcpay\/redirect\/returnafterpayment\/orderId\/1\/invoiceId\/%7BInvoiceId%7D\/hash\/ab49d6c0a6696e17cffc9ae6386be83997741a4f\/",
        //    "redirectAutomatically": true,
        //    "defaultLanguage": "en"
        //  }
        //}
    }

    public function getBtcPayInvoiceIdFromMagentoId(int $magentoInvoiceId): ?string
    {
        $tableName = $this->db->getTableName('btcpay_invoices');
        $select = $this->db->select()->from($tableName, ['invoice_id'])->where('id = ?', $magentoInvoiceId)->limit(1);

        $btcPayInvoiceId = $this->db->fetchOne($select);
        if ($btcPayInvoiceId) {
            return $btcPayInvoiceId;
        } else {
            return null;
        }
    }

    /**
     * @param string $btcPayStoreId
     * @param string $invoiceId
     * @param bool|null $logPayment
     * @return Order|null
     * @throws InputException
     * @throws LocalizedException
     * @throws NoSuchEntityException
     * @throws \JsonException
     */
    public function updateInvoice(string $btcPayStoreId, string $invoiceId, $logPayment = false, ?string $deliveryId = null): ?Order
    {
        $tableName = $this->db->getTableName('btcpay_invoices');
        $select = $this->db->select()->from($tableName)->where('invoice_id = ?', $invoiceId)->where('btcpay_store_id = ?', $btcPayStoreId)->limit(1);

        $row = $this->db->fetchRow($select);
        if (!$row) {
            // No invoice record found: a no-op, but the delivery must still be
            // acknowledged as processed — otherwise its claim would stay
            // "processing" and every BTCPay retry would be answered with a
            // retryable error until the TTL steal cycle loops forever.
            if ($deliveryId !== null) {
                $this->deliveryTracker->markProcessed($deliveryId);
            }
            return null;
        }

        $orderId = (int)$row['order_id'];

        // Serialize per order FIRST: concurrent webhook deliveries and the
        // Cart/Restore controller must not interleave with anything below.
        $lockName = $this->getOrderLockName($orderId);
        if (!$this->lockManager->lock($lockName, self::ORDER_LOCK_TIMEOUT)) {
            $this->logger->error('Could not acquire order lock for BTCPay invoice processing.', ['order_id' => $orderId, 'invoice_id' => $invoiceId]);
            throw new \RuntimeException('Could not acquire order lock for BTCPay invoice processing.');
        }

        try {
            // Load the order fresh from the DB: the order repository caches
            // instances, so a state change committed between the row lookup
            // above and the lock acquisition (e.g. Cart/Restore canceling the
            // order) would otherwise be invisible here.
            /* @var Order $order */
            $order = $this->orderFactory->create();
            $this->orderResource->load($order, $orderId);
            if (!$order->getId()) {
                // Order row is gone: no-op; acknowledge the delivery claim so
                // BTCPay retries do not loop (see the not-found branch above).
                if ($deliveryId !== null) {
                    $this->deliveryTracker->markProcessed($deliveryId);
                }
                return null;
            }

            $magentoStoreId = (int)$order->getStoreId();

            // BTCPay API calls run under the lock (but outside the DB
            // transaction, which stays short) so the status used below is
            // current: an event that fetched "Processing" must never store it
            // after a Settled event already committed, and vice versa a
            // Settlement arriving while an older delivery waits on the lock is
            // seen on re-fetch.
            $invoice = $this->getInvoice($invoiceId, $btcPayStoreId, $magentoStoreId);

            $this->getPaymentDataValidator()->assertInvoiceMatchesOrder(
                $order,
                $invoice,
                $invoiceId,
                $btcPayStoreId
            );

            $invoiceStatus = $invoice->getStatus();

            $paymentInfo = null;
            if ($logPayment) {
                $paymentInfo = $this->getPaymentInfo($magentoStoreId, $btcPayStoreId, $invoiceId, $invoice);
            }

            $changed = false;
            $modified = false;

            $this->db->beginTransaction();

            try {
                // Compare-and-swap: only transition the row when it is not
                // already at the target status. The status UPDATE and every
                // order side effect run in one transaction, so a failure in
                // between rolls both back and a BTCPay redelivery can start
                // over from a clean state.
                $rowsChanged = $this->db->update($tableName, ['status' => $invoiceStatus], [
                    'order_id = ?' => $orderId,
                    'invoice_id = ?' => $invoiceId,
                    'status <> ?' => $invoiceStatus,
                ]);

                $alreadyAtStatus = false;
                if ($rowsChanged !== 1) {
                    $currentStatus = $this->db->fetchOne(
                        $this->db->select()
                            ->from($tableName, ['status'])
                            ->where('order_id = ?', $orderId)
                            ->where('invoice_id = ?', $invoiceId)
                            ->limit(1)
                    );
                    $alreadyAtStatus = is_string($currentStatus) && $currentStatus === $invoiceStatus;
                }

                if ($logPayment) {
                    $modified = $this->addPaymentComment($order, $invoice, $paymentInfo) || $modified;
                }

                if ($rowsChanged === 1) {
                    $changed = true;
                    $modified = true;

                    // The auto-cancel branch below re-fetches invoices from
                    // BTCPay Server inside the transaction; that is a rare path
                    // and keeping it here preserves the original semantics.
                    switch ($invoiceStatus) {
                        case BTCPayServerInvoice::STATUS_PROCESSING:

                            if ($invoice->isOverpaid()) {
                                // overpaid
                                $overPaidStatus = OrderStatuses::STATUS_CODE_OVERPAID;
                                $order->addCommentToStatusHistory('Payment underway: overpaid. Not confirmed yet.', $overPaidStatus, true);
                            } else {
                                // paid correctly
                                $paidCorrectlyStatus = OrderStatuses::STATUS_CODE_PAID_CORRECTLY;
                                $order->addCommentToStatusHistory('Payment underway: paid correctly. Not confirmed yet.', $paidCorrectlyStatus, true);
                            }
                            break;
                        case BTCPayServerInvoice::STATUS_SETTLED:
                            // 2) Payments are settled (marked or not)
                            $settledStatus = \Magento\Sales\Model\Order::STATE_PROCESSING;

                            if ($order->getState() === \Magento\Sales\Model\Order::STATE_CANCELED) {
                                // The order was canceled (e.g. Cart/Restore) while
                                // the payment was settling. Never re-open the
                                // order silently, but leave the merchant a trail.
                                $order->addCommentToStatusHistory('Payment confirmed, but the order was already canceled.');
                                break;
                            }

                            if ($invoice->isOverpaid()) {
                                $order->addCommentToStatusHistory('Payment confirmed: overpaid.', $settledStatus, true);
                            } elseif ($order->canInvoice()) {

                                // You can't be sure of the amount, when marked manually the additionalStatus is set to 'Marked' and has priority over 'Overpaid'
                                $comment = 'Payment confirmed.';

                                $marked = $invoice->isMarked();
                                if ($marked) {
                                    $comment .= ' Marked manually.';
                                }
                                $order->addCommentToStatusHistory($comment, $settledStatus, true);
                                $this->createOrderInvoice($order);
                            }

                            break;
                        case BTCPayServerInvoice::STATUS_INVALID:
                            // 3) Payment invalid (marked or not)

                            //When invalid you can't be sure of the amount either..

                            $invalidStatus = OrderStatuses::STATUS_CODE_INVALID;
                            $comment = 'Failed to confirm the order. The order will automatically update when the status changes.';
                            $marked = $invoice->isMarked();
                            if ($marked) {
                                $comment .= ' Marked manually.';
                            }
                            $order->addCommentToStatusHistory($comment, $invalidStatus, true);
                            break;
                        case BTCPayServerInvoice::STATUS_EXPIRED:

                            if ($invoice->isPartiallyPaid()) {
                                //Customer underpaid and the payment has been expired.
                                $order->addCommentToStatusHistory(('Payment is expired.'));
                            } else {

                                // Auto-cancel on Expiry
                                $autoCancel = $this->autoCancelOnExpiry();
                                if ($autoCancel) {
                                    $btcpayInvoices = $this->getInvoicesByOrderIds($magentoStoreId, [$order->getIncrementId()]);
                                    $isEverythingExpired = true;
                                    foreach ($btcpayInvoices->all() as $invoice) {
                                        if (!$invoice->isExpired()) {
                                            $isEverythingExpired = false;
                                            break;
                                        }
                                    }

                                    if ($isEverythingExpired) {
                                        //Cancel Order
                                        $order->cancel();
                                        $order->addCommentToStatusHistory(('Payment is expired. Order is canceled'));
                                    }
                                } else {
                                    $order->addCommentToStatusHistory('Payment is expired.');
                                }
                            }

                            // TODO: Restore cart the cart even though the customer is not around. Can (s)he recover his/her cart without session?
                            break;
                        default:
                            $order->addCommentToStatusHistory('Invoice status: ' . $this->escaper->escapeHtml($invoiceStatus));
                            $this->logger->error('Unknown invoice state "' . $invoiceStatus . '" for invoice "' . $invoiceId . '"');
                            break;
                    }
                } elseif ($alreadyAtStatus && $invoiceStatus === BTCPayServerInvoice::STATUS_SETTLED) {
                    // Recovery: an older version committed the status row before
                    // creating the invoice, so a crashed delivery left the row
                    // Settled with an un-invoiced order. Complete the settlement
                    // instead of skipping it. $order was loaded fresh under the
                    // lock above, and the same business conditions as the
                    // regular settlement path apply (overpaid invoices are
                    // never auto-invoiced).
                    if (!$invoice->isOverpaid() && $order->canInvoice() && !$order->hasInvoices()) {
                        $changed = true;
                        $modified = true;
                        $order->addCommentToStatusHistory(
                            'Payment confirmed. (Invoice was recovered after an earlier processing failure.)',
                            Order::STATE_PROCESSING,
                            true
                        );
                        $this->createOrderInvoice($order);
                    }
                }

                // Never save a stale object when nothing changed: it could
                // overwrite state a concurrent delivery just committed.
                if ($modified) {
                    $order->save();
                }
                if ($deliveryId !== null) {
                    // Mark the delivery claim completed inside the same
                    // transaction: a crash after the commit can never produce
                    // duplicate side effects, and a crash before the commit
                    // leaves the claim "processing" (retryable/stealable).
                    $this->deliveryTracker->markProcessed($deliveryId);
                }
                $this->db->commit();
            } catch (\Throwable $e) {
                $this->db->rollBack();
                throw $e;
            }
        } finally {
            $this->lockManager->unlock($lockName);
        }

        return $changed ? $order : null;
    }

    /**
     * Order-lock name shared between webhook settlement processing and the
     * Cart/Restore controller.
     */
    public function getOrderLockName(int $orderId): string
    {
        return self::ORDER_LOCK_PREFIX . $orderId;
    }

    /**
     * Build the "Incoming payment" status-history comment from BTCPay payment
     * method data. Every BTCPay-sourced value is escaped; the comment is
     * rendered as HTML in the admin and on the storefront order view.
     *
     * @return bool True when a comment was added to the order.
     */
    private function addPaymentComment(Order $order, BTCPayServerInvoice $invoice, ?array $paymentInfo): bool
    {
        if ($paymentInfo === null || empty($paymentInfo['payments'])) {
            return false;
        }

        $comment = 'Incoming payment:';
        foreach ($paymentInfo['payments'] as $payment) {
            $comment .= '<br> Received: ' . $payment['amount_paid_store_currency']
                . ' - ' . $this->escaper->escapeHtml($payment['amount_received']) . ' ' . $this->escaper->escapeHtml($payment['currency'])
                . '<br> Rate at time of payment: 1 ' . $this->escaper->escapeHtml($payment['currency'])
                . ' = ' . $this->escaper->escapeHtml($payment['rate']) . ' ' . $this->escaper->escapeHtml($paymentInfo['store_currency']);
        }
        $comment .= '<br> Total invoice amount in ' . $paymentInfo['invoice_amount']
            . '<br> Payment received: ' . $this->escaper->escapeHtml($paymentInfo['paid_at']);

        $status = false;
        if ($invoice->isPartiallyPaid()) {
            // paid partially
            $status = OrderStatuses::STATUS_CODE_UNDERPAID;
        }
        $order->addCommentToStatusHistory($comment, $status, true);

        return true;
    }

    /**
     * Create the Magento invoice for a settled order and save it together with
     * the order. Runs inside the surrounding DB transaction.
     */
    private function createOrderInvoice(Order $order): void
    {
        $invoice = $order->prepareInvoice();
        $invoice->setRequestedCaptureCase(Order\Invoice::CAPTURE_OFFLINE);
        $invoice->register();

        // A fresh Transaction per settlement: the DI singleton would accumulate
        // objects across calls and re-save stale ones.
        $this->transactionFactory->create()
            ->addObject($invoice)
            ->addObject($invoice->getOrder())
            ->save();
    }

    public function updateIncompleteInvoices(): int
    {
        $tableName = $this->db->getTableName('btcpay_invoices');
        $select = $this->db->select()->from($tableName);
        $select->where('status != ?', BTCPayServerInvoice::STATUS_SETTLED);

        $r = 0;

        $rows = $this->db->fetchAll($select);

        foreach ($rows as $row) {
            $invoiceId = $row['invoice_id'];
            $btcPayStoreId = $row['btcpay_store_id'];
            try {
                $this->updateInvoice($btcPayStoreId, $invoiceId);
            } catch (\Throwable $e) {
                // One broken row must not stop the cron run for the others.
                $this->logger->error('BTCPay invoice update failed for invoice "' . $invoiceId . '": ' . $e->getMessage());
                continue;
            }
            $r++;
        }

        // Recovery pass: rows already stored as Settled whose order has no
        // Magento invoice yet — damage from pre-transaction versions or a
        // delivery that died after the status update but before the order
        // save. These rows are excluded from the query above, so without this
        // pass they would never be revisited. updateInvoice()'s recovery
        // branch completes the settlement; for orders that are legitimately
        // un-invoiced (e.g. overpaid) it is a no-op.
        //
        // Canceled orders are excluded in SQL (their orders can never be
        // invoiced again) and every successfully checked row is stamped with
        // recovered_at, so no row is re-fetched from BTCPay on every cron run.
        $recoverySelect = $this->db->select()
            ->from(['i' => $tableName], ['invoice_id', 'btcpay_store_id'])
            ->join(['o' => $this->db->getTableName('sales_order')], 'o.entity_id = i.order_id', [])
            ->joinLeft(['s' => $this->db->getTableName('sales_invoice')], 's.order_id = i.order_id', [])
            ->where('i.status = ?', BTCPayServerInvoice::STATUS_SETTLED)
            ->where('i.recovered_at IS NULL')
            ->where('o.state <> ?', Order::STATE_CANCELED)
            ->where('s.entity_id IS NULL');

        foreach ($this->db->fetchAll($recoverySelect) as $row) {
            $invoiceId = (string)$row['invoice_id'];
            $btcPayStoreId = (string)$row['btcpay_store_id'];
            try {
                $recovered = $this->updateInvoice($btcPayStoreId, $invoiceId);
            } catch (\Throwable $e) {
                $this->logger->error('BTCPay settlement recovery failed for invoice "' . $invoiceId . '": ' . $e->getMessage());
                continue;
            }
            if ($recovered !== null) {
                $r++;
            }
            // Stamp the row either way (recovered, or verified as legitimately
            // un-invoiced) so the cron does not re-fetch it every five minutes.
            // Rows whose processing threw stay unstamped and are retried next run.
            $this->db->update($tableName, ['recovered_at' => gmdate('Y-m-d H:i:s')], [
                'invoice_id = ?' => $invoiceId,
                'btcpay_store_id = ?' => $btcPayStoreId,
            ]);
        }

        return $r;
    }

    public function getStoreConfig(string $path, int $storeId): ?string
    {
        $r = $this->scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE, $storeId);
        return $r;
    }

    private function getHost(int $storeId): ?string
    {
        $r = $this->getStoreConfig('payment/btcpay/host', $storeId);
        return $r;
    }

    private function getScheme(int $storeId): ?string
    {
        $r = $this->getStoreConfig('payment/btcpay/http_scheme', $storeId);
        return $r;
    }

    public function getInvoiceDetailUrl(int $magentoStoreId, string $invoiceId): string
    {
        $baseUrl = $this->getBtcPayServerBaseUrl();
        $r = $baseUrl . 'invoices/' . $invoiceId;
        return $r;
    }

    private function getPort(int $storeId): int
    {
        $r = $this->getStoreConfig('payment/btcpay/http_port', $storeId);
        if (!$r) {
            $scheme = $this->getScheme($storeId);
            if ($scheme === 'https') {
                $r = 443;
            } elseif ($scheme === 'http') {
                $r = 80;
            }
        }
        return (int)$r;
    }

    /**
     * Create a unique hash for an order
     * @param Order $order
     * @return string
     */
    public function getOrderHash(Order $order): string
    {
        return $this->getPaymentDataValidator()->createOrderToken($order);
    }

    public function isValidOrderHash(Order $order, string $hash): bool
    {
        return $this->getPaymentDataValidator()->isValidOrderToken($order, $hash);
    }

    public function isValidLegacyOrderHash(Order $order, string $hash): bool
    {
        return $this->getPaymentDataValidator()->isValidLegacyOrderToken($order, $hash);
    }

    public function getApiKeyPermissions($scope, $scopeId): ?array
    {
        try {
            $apiKey = $this->getApiKey($scope, $scopeId);
            if ($apiKey) {
                $client = new \BTCPayServer\Client\ApiKey($this->getBtcPayServerBaseUrl(), $apiKey);
                $data = $client->getCurrent();
                $data = $data->getData();
                $currentPermissions = $data['permissions'];
                sort($currentPermissions);
                return $currentPermissions;
            }
            return null;
        } catch (\Exception $e) {
            return null;
        }
    }

    private function doRequest(int $magentoStoreId, string $url, string $method, ?array $postData = null): ResponseInterface
    {
        $apiKey = $this->getApiKey('default', 0);
        $client = $this->getClient($magentoStoreId);
        $options = [
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                'Authorization' => 'token ' . $apiKey
            ],
        ];

        if ($postData) {
            $options['json'] = $postData;
        }

        try {
            $r = $client->request($method, $url, $options);
        } catch (ClientException $e) {
            $r = $e->getResponse();
            if ($r->getStatusCode() === 403) {
                throw new ForbiddenException($e);
            }
        }
        return $r;
    }

    public function getApiKey($scope, $scopeId): ?string
    {
        return $this->decryptConfigValue(
            $this->getConfigWithoutCache(self::CONFIG_API_KEY, $scope, $scopeId)
        );
    }

    /**
     * Decrypt a config value written with EncryptorInterface.
     *
     * Magento ciphertext is prefixed with "<key version>:<cipher version>:".
     * Legacy plaintext values are returned unchanged so existing installations
     * keep working until the value is written again.
     */
    private function decryptConfigValue(?string $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        if (preg_match('/^\d+:\d+:/', $value) === 1) {
            try {
                $decrypted = $this->encryptor->decrypt($value);
            } catch (\Throwable $e) {
                return null;
            }
            return $decrypted !== '' ? $decrypted : null;
        }

        return $value;
    }

    private function getConfigWithoutCache($path, $scope, $scopeId): ?string
    {
        $dataCollection = $this->configCollectionFactory->create();
        // Exact matches only: a prefix/LIKE filter on scope_id would match
        // store 1 as well as 10, 11, ... and the loop below lets the last row
        // win, leaking another store's config value (secrets included).
        $dataCollection->addFieldToFilter('path', ['eq' => $path]);
        $dataCollection->addFieldToFilter('scope', ['eq' => $scope]);
        $dataCollection->addFieldToFilter('scope_id', ['eq' => $scopeId]);

        $config = null;
        foreach ($dataCollection as $row) {
            $config[$row->getPath()] = $row->getValue();
        }

        return $config[$path] ?? null;
    }

    public function getInvoice(string $invoiceId, string $btcpayStoreId, int $magentoStoreId): \BTCPayServer\Result\Invoice
    {
        $client = new \BTCPayServer\Client\Invoice($this->getBtcPayServerBaseUrl(), $this->getApiKey('default', 0));

        $invoice = $client->getInvoice($btcpayStoreId, $invoiceId);

        return $invoice;
    }

    public function getVerifiedInvoiceForOrder(Order $order, string $invoiceId): ?BTCPayServerInvoice
    {
        if ($invoiceId === '') {
            return null;
        }

        $tableName = $this->db->getTableName('btcpay_invoices');
        $row = $this->db->fetchRow(
            $this->db->select()
                ->from($tableName)
                ->where('order_id = ?', (int)$order->getId())
                ->where('invoice_id = ?', $invoiceId)
                ->limit(1)
        );
        if (!$row || (int)$row['magento_store_id'] !== (int)$order->getStoreId()) {
            return null;
        }

        $btcPayStoreId = (string)$row['btcpay_store_id'];
        $invoice = $this->getInvoice(
            $invoiceId,
            $btcPayStoreId,
            (int)$order->getStoreId()
        );
        $this->getPaymentDataValidator()->assertInvoiceMatchesOrder(
            $order,
            $invoice,
            $invoiceId,
            $btcPayStoreId
        );

        return $invoice;
    }

    public function canRestoreExpiredOrder(Order $order): bool
    {
        if (!$order->canCancel() || $order->hasInvoices()) {
            return false;
        }

        $tableName = $this->db->getTableName('btcpay_invoices');
        $rows = $this->db->fetchAll(
            $this->db->select()
                ->from($tableName)
                ->where('order_id = ?', (int)$order->getId())
        );
        if (!$rows) {
            return false;
        }

        foreach ($rows as $row) {
            if ((int)$row['magento_store_id'] !== (int)$order->getStoreId()) {
                return false;
            }

            $invoiceId = (string)$row['invoice_id'];
            $btcPayStoreId = (string)$row['btcpay_store_id'];
            $invoice = $this->getInvoice(
                $invoiceId,
                $btcPayStoreId,
                (int)$order->getStoreId()
            );
            $this->getPaymentDataValidator()->assertInvoiceMatchesOrder(
                $order,
                $invoice,
                $invoiceId,
                $btcPayStoreId
            );
            if (!$this->getPaymentDataValidator()->isTerminalUnpaidInvoice($invoice)) {
                return false;
            }
        }

        return true;
    }

    public function getAllBtcPayStores($baseUrl, $apiKey): ?array
    {
        $client = new \BTCPayServer\Client\Store($baseUrl, $apiKey);

        $stores = $client->getStores();

        return $stores;
    }

    public function getBtcPayStore(int $magentoStoreId): ?string
    {
        $btcPayStoreId = $this->getStoreConfig('payment/btcpay/btcpay_store_id', $magentoStoreId);

        return $btcPayStoreId;
    }

    public function removeDeletedBtcPayStores()
    {
        $storedBtcPayStores = array_filter($this->storesConfig->getStoresConfigByPath('payment/btcpay/btcpay_store_id'));

        $baseUrl = $this->getBtcPayServerBaseUrl();
        $apiKey = $this->getApiKey('default', 0);

        $allActiveBtcPayStores = $this->getAllBtcPayStoresAssociative($baseUrl, $apiKey);

        foreach ($storedBtcPayStores as $storedBtcPayStore) {
            $storeStillExists = array_key_exists($storedBtcPayStore, $allActiveBtcPayStores);
            if (!$storeStillExists) {
                $tableName = 'core_config_data';
                $whereConditions = [
                    $this->db->quoteInto('value = ?', $storedBtcPayStore),
                ];
                $deleteRows = $this->db->delete($tableName, $whereConditions);
                $this->reinitableConfig->reinit();
            }
        }
        return true;
    }

    public function getWebhooksForStore(int $magentoStoreId, $btcPayStoreId, string $apiKey): ?array
    {
        $client = new \BTCPayServer\Client\Webhook($this->getBtcPayServerBaseUrl(), $apiKey);

        $webhooks = $client->getStoreWebhooks($btcPayStoreId);

        $url = $this->getWebhookUrl($magentoStoreId);

        foreach ($webhooks->all() as $webhook) {
            $data = $webhook->getData();
            if ($data['url'] === $url) {
                return $data;
            }
        }
        return null;
    }

    /**
     * All webhooks registered on the BTCPay store that point at this Magento
     * store's webhook URL. More than one usually means an interrupted
     * migration left a stale duplicate whose secret can no longer verify.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getAllWebhooksForStoreUrl(int $magentoStoreId, $btcPayStoreId, string $apiKey): array
    {
        $client = new \BTCPayServer\Client\Webhook($this->getBtcPayServerBaseUrl(), $apiKey);

        $url = $this->getWebhookUrl($magentoStoreId);

        $result = [];
        foreach ($client->getStoreWebhooks($btcPayStoreId)->all() as $webhook) {
            $data = $webhook->getData();
            if (($data['url'] ?? null) === $url) {
                $result[] = $data;
            }
        }
        return $result;
    }

    /**
     * Replace every webhook registered for this store's URL with one fresh
     * webhook signed by a new per-store secret. Used for the one-time
     * migration away from the legacy global default-scope secret (BTCPay only
     * reveals the secret at creation) and for cleaning up stale duplicates
     * from an interrupted migration.
     *
     * The new webhook is created (and its secret + webhook id stored locally)
     * first; only then are the old webhooks removed. A failure never leaves
     * the store without a usable webhook: if the create fails the old webhook
     * stays signed with the legacy secret, which the verification path still
     * accepts until the migration succeeds.
     *
     * The caller MUST hold the per-BTCPay-store+URL migration lock (see
     * Helper\Data::installWebhookIfNeeded) — the decision to migrate and the
     * migration itself have to happen atomically, and multiple Magento store
     * views can share one BTCPay store, so the lock key must not be the
     * Magento store ID.
     */
    public function migrateLegacyWebhookSecret(int $magentoStoreId, $btcPayStoreId, string $apiKey): bool
    {
        $created = $this->createWebhook($magentoStoreId, $apiKey);
        if (!$created || empty($created['id'])) {
            return false;
        }

        $removedAll = true;
        foreach ($this->getAllWebhooksForStoreUrl($magentoStoreId, $btcPayStoreId, $apiKey) as $webhook) {
            if (($webhook['id'] ?? null) === $created['id']) {
                continue;
            }
            // deleteWebhook() swallows API exceptions and reports them through
            // its return value, so the return value has to be checked.
            if (!$this->deleteWebhook($magentoStoreId, (string)$btcPayStoreId, (string)($webhook['id'] ?? ''), $apiKey)) {
                $removedAll = false;
                $this->logger->error('Could not remove stale BTCPay webhook "' . ($webhook['id'] ?? '?') . '".');
            }
        }

        return $removedAll;
    }

    public function createWebhook(int $magentoStoreId, $apiKey): ?array
    {
        $client = new \BTCPayServer\Client\Webhook($this->getBtcPayServerBaseUrl(), $apiKey);
        $btcPayStoreId = $this->getBtcPayStore($magentoStoreId);
        if ($btcPayStoreId) {
            $url = $this->getWebhookUrl($magentoStoreId);
            $secret = $this->createWebhookSecret();

            // API first, local persistence second: if the API call fails,
            // nothing has been stored locally and a retry starts clean. BTCPay
            // only reveals the secret in this create response, so the locally
            // stored value must be exactly what was registered here.
            try {
                $data = $client->createWebhook($btcPayStoreId, $url, null, $secret);
            } catch (\Exception $e) {
                return null;
            }

            $createdData = $data->getData();
            try {
                $this->saveStoreWebhookRegistration($magentoStoreId, $secret, (string)($createdData['id'] ?? ''));
            } catch (\Throwable $e) {
                // The webhook exists in BTCPay but its secret cannot be stored
                // locally, so no delivery of it could ever be verified. Remove
                // it again so a retry starts from a consistent state.
                if (!empty($createdData['id'])) {
                    try {
                        $this->deleteWebhook($magentoStoreId, (string)$btcPayStoreId, (string)$createdData['id'], $apiKey);
                    } catch (\Throwable $ignored) {
                        // Best effort; a leftover webhook for our URL is removed
                        // by the next migration run via deleteWebhook checks.
                    }
                }
                $this->logger->error('Could not store the BTCPay webhook registration locally: ' . $e->getMessage());
                return null;
            }

            return $createdData;
        }
        return null;
    }

    /**
     * Persist the webhook registration for one Magento store: the secret
     * (encrypted at rest) and the BTCPay webhook ID it belongs to. Store
     * 0/admin falls back to the default scope.
     *
     * The webhook itself is a property of the BTCPay store ID + webhook URL
     * combination, not of a single Magento store view: every Magento store
     * sharing that combination uses the same webhook and the same secret. The
     * registration is therefore written for ALL of them — storing it for one
     * store only would make parallel store views see each other's webhook ID
     * as drift and rotate webhooks forever.
     *
     * Secret and webhook ID are written atomically: a partial failure must not
     * leave a new secret paired with a stale/missing webhook ID while the old
     * webhook stays active in BTCPay.
     */
    private function saveStoreWebhookRegistration(int $magentoStoreId, string $secret, string $webhookId): void
    {
        $this->db->beginTransaction();
        try {
            foreach ($this->getStoreIdsSharingWebhookUrl($magentoStoreId) as $storeId) {
                if ($storeId > 0) {
                    $scope = 'stores';
                    $scopeId = $storeId;
                } else {
                    $scope = 'default';
                    $scopeId = 0;
                }
                $this->configWriter->save(
                    self::CONFIG_WEBHOOK_SECRET,
                    $this->encryptor->encrypt($secret),
                    $scope,
                    $scopeId
                );
                $this->configWriter->save(
                    self::CONFIG_WEBHOOK_ID,
                    $webhookId,
                    $scope,
                    $scopeId
                );
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * All Magento store IDs whose BTCPay store ID and webhook URL match the
     * given store's — always includes the given store itself. Those stores
     * share one webhook and one secret.
     *
     * @return int[]
     */
    public function getStoreIdsSharingWebhookUrl(int $magentoStoreId): array
    {
        $btcPayStoreId = $this->getBtcPayStore($magentoStoreId);
        if (!$btcPayStoreId) {
            return [$magentoStoreId];
        }

        $url = $this->getWebhookUrl($magentoStoreId);
        $storeIds = [$magentoStoreId];

        foreach ($this->storesConfig->getStoresConfigByPath('payment/btcpay/btcpay_store_id') as $candidateId => $candidateBtcPayStoreId) {
            $candidateId = (int)$candidateId;
            if ($candidateId === $magentoStoreId
                || $candidateId === 0
                || (string)$candidateBtcPayStoreId !== (string)$btcPayStoreId
            ) {
                continue;
            }
            if ($this->getWebhookUrl($candidateId) === $url) {
                $storeIds[] = $candidateId;
            }
        }

        return $storeIds;
    }

    /**
     * The BTCPay webhook ID this Magento store's webhook was last registered
     * under, or null when unknown (registrations from before the ID was
     * tracked). Used to detect drift between the locally known registration
     * and the webhooks actually present on the BTCPay store.
     */
    public function getStoredWebhookId(int $magentoStoreId): ?string
    {
        if ($magentoStoreId > 0) {
            $stored = $this->getConfigWithoutCache(self::CONFIG_WEBHOOK_ID, 'stores', $magentoStoreId);
            if (is_string($stored) && $stored !== '') {
                return $stored;
            }
        }

        return $this->getConfigWithoutCache(self::CONFIG_WEBHOOK_ID, 'default', 0);
    }

    public function getWebhookUrl(int $magentoStoreId): string
    {
        $url = $this->getStoreConfig('web/secure/base_url', $magentoStoreId);
        $url .= 'rest/V2/btcpay/webhook';
        return $url;
    }

    public function getReceiveApikeyUrl(int $magentoStoreId, ?string $baseUrl = null): string
    {
        $url = $this->getStoreConfig('web/secure/base_url', $magentoStoreId);
        $url = rtrim($url, '/');
        $url .= '/btcpay/apikey/save';

        $normalizedBaseUrl = $baseUrl === null ? null : $this->normalizeBtcPayServerBaseUrl($baseUrl);
        $params = [
            'token' => $this->createPairingToken($normalizedBaseUrl),
            'store' => $magentoStoreId,
        ];
        if ($normalizedBaseUrl !== null) {
            $params['base_url'] = $normalizedBaseUrl;
        }

        return $url . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    public function normalizeBtcPayServerBaseUrl(string $baseUrl): string
    {
        $baseUrl = trim($baseUrl);
        $parts = parse_url($baseUrl);

        if (
            $parts === false
            || !isset($parts['scheme'], $parts['host'])
            || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
        ) {
            throw new \InvalidArgumentException('Invalid BTCPay Server URL.');
        }

        return rtrim($baseUrl, '/') . '/';
    }

    /**
     * Mint a single-use pairing token for the public API-key callback.
     *
     * Only the hash of the token is persisted, together with the creation
     * timestamp and the normalized BTCPay Server URL the pairing is bound to.
     * The token itself is only ever present in the callback URL.
     *
     * @param string|null $normalizedBaseUrl Normalized BTCPay Server URL, or null to pair against the currently configured URL
     * @return string The raw token to place in the callback URL
     */
    public function createPairingToken(?string $normalizedBaseUrl): string
    {
        $token = bin2hex(random_bytes(32));
        $this->configWriter->save(
            self::CONFIG_PAIRING_TOKEN,
            implode(':', [
                hash('sha256', $token),
                (string)time(),
                rawurlencode($normalizedBaseUrl ?? ''),
            ])
        );
        return $token;
    }

    /**
     * Verify and consume a pairing token.
     *
     * A token is single-use, expires after PAIRING_TOKEN_TTL seconds, and is
     * only valid for the BTCPay Server URL it was minted for.
     *
     * A request presenting a wrong token is rejected without touching the
     * stored token, so public garbage requests cannot disrupt a pending
     * pairing. Consumption of a presented correct token is atomic: the stored
     * row is removed with a conditional delete matching its exact value, so
     * only one of several concurrent requests can succeed and the token can
     * never be replayed. A token whose hash matches is consumed even when it
     * has expired or is presented for the wrong URL, because the presenter has
     * proven possession of the token.
     *
     * @param string $token Raw token from the callback request
     * @param string|null $normalizedBaseUrl Normalized BTCPay Server URL from the callback request, or null
     * @return bool
     */
    public function consumePairingToken(string $token, ?string $normalizedBaseUrl): bool
    {
        $stored = $this->getConfigWithoutCache(self::CONFIG_PAIRING_TOKEN, 'default', 0);
        if (!is_string($stored) || $stored === '') {
            return false;
        }

        // rawurlencode() removed all colons from the URL, so the value has
        // exactly the three parts hash, creation timestamp, and encoded URL.
        $parts = explode(':', $stored, 3);
        if (count($parts) !== 3) {
            return false;
        }
        [$storedHash, $created, $encodedBaseUrl] = $parts;

        if (!hash_equals($storedHash, hash('sha256', $token))) {
            return false;
        }

        // Atomic single use: only the request whose conditional delete removes
        // the stored row succeeds, every concurrent request deletes nothing.
        $deleted = $this->db->delete(
            $this->db->getTableName('core_config_data'),
            [
                'path = ?' => self::CONFIG_PAIRING_TOKEN,
                'scope = ?' => 'default',
                'scope_id = ?' => 0,
                'value = ?' => $stored,
            ]
        );
        if ($deleted !== 1) {
            return false;
        }

        if (time() - (int)$created > self::PAIRING_TOKEN_TTL) {
            return false;
        }

        return ($normalizedBaseUrl ?? '') === rawurldecode($encodedBaseUrl);
    }

    public function getCurrentMagentoStoreId(): ?int
    {
        $storeId = $this->request->getParam('store');
        if (!$storeId) {
            return null;
        }
        return (int)$storeId;
    }

    public function getWebhookSecret(int $magentoStoreId): ?string
    {
        $stored = $this->getStoredWebhookSecretConfigValue($magentoStoreId);
        if (!is_string($stored) || $stored === '') {
            $secret = $this->createWebhookSecret();

            // Encrypt at rest. The value is written directly through the config
            // writer, so Magento's encrypted backend model is not invoked.
            // New secrets are stored per Magento store so every store's webhook
            // is registered with its own secret; legacy secrets at default
            // scope keep working until then.
            if ($magentoStoreId > 0) {
                $scope = 'stores';
                $scopeId = $magentoStoreId;
            } else {
                $scope = 'default';
                $scopeId = 0;
            }
            $this->configWriter->save(
                self::CONFIG_WEBHOOK_SECRET,
                $this->encryptor->encrypt($secret),
                $scope,
                $scopeId
            );

            return $secret;
        }

        return $this->decryptConfigValue($stored);
    }

    /**
     * Read the stored webhook secret without creating a new one.
     *
     * This is used when verifying an incoming webhook signature: a missing
     * secret must not trigger creation of a new secret that BTCPay Server does
     * not know about.
     */
    public function getStoredWebhookSecret(): ?string
    {
        return $this->decryptConfigValue(
            $this->getConfigWithoutCache(self::CONFIG_WEBHOOK_SECRET, 'default', 0)
        );
    }

    /**
     * Read the stored webhook secret for one Magento store without creating a
     * new one. Falls back to the legacy default-scope secret for installations
     * that have not regenerated per-store secrets yet.
     */
    public function getStoredWebhookSecretForStore(int $magentoStoreId): ?string
    {
        return $this->decryptConfigValue(
            $this->getStoredWebhookSecretConfigValue($magentoStoreId)
        );
    }

    /**
     * All webhook secrets that could have signed an event for one BTCPay store.
     *
     * Incoming webhook bodies are only trusted when their signature verifies
     * against the secret of the Magento store that owns the BTCPay store given
     * in the body, so a secret from one store cannot authorize events for
     * another. Multiple Magento stores may point at the same BTCPay store, and
     * BTCPay fires every webhook of that store, so all candidates are returned
     * for verification.
     *
     * @return string[]
     */
    public function getWebhookSecretsForBtcPayStore(string $btcPayStoreId): array
    {
        if ($btcPayStoreId === '') {
            return [];
        }

        $secrets = [];
        foreach ($this->storesConfig->getStoresConfigByPath('payment/btcpay/btcpay_store_id') as $magentoStoreId => $configuredBtcPayStoreId) {
            if ((string)$configuredBtcPayStoreId !== $btcPayStoreId) {
                continue;
            }

            $secret = $this->getStoredWebhookSecretForStore((int)$magentoStoreId);
            if (is_string($secret) && $secret !== '' && !in_array($secret, $secrets, true)) {
                $secrets[] = $secret;
            }
        }

        return $secrets;
    }

    private function getStoredWebhookSecretConfigValue(int $magentoStoreId): ?string
    {
        if ($magentoStoreId > 0) {
            $stored = $this->getConfigWithoutCache(self::CONFIG_WEBHOOK_SECRET, 'stores', $magentoStoreId);
            if (is_string($stored) && $stored !== '') {
                return $stored;
            }
        }

        return $this->getConfigWithoutCache(self::CONFIG_WEBHOOK_SECRET, 'default', 0);
    }

    public function createWebhookSecret(): string
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * True when this Magento store has its own webhook secret (per-store
     * scope). Installs still using the legacy default-scope secret return
     * false; their webhooks should be re-registered to complete the
     * per-store-secret migration.
     */
    public function hasStoreWebhookSecret(int $magentoStoreId): bool
    {
        if ($magentoStoreId > 0) {
            $stored = $this->getConfigWithoutCache(self::CONFIG_WEBHOOK_SECRET, 'stores', $magentoStoreId);
            if (is_string($stored) && $stored !== '') {
                return true;
            }
        }

        return false;
    }

    public function deleteWebhook(int $magentoStoreId, string $btcStoreId, string $webhookId, string $apiKey)
    {
        $client = new \BTCPayServer\Client\Webhook($this->getBtcPayServerBaseUrl(), $apiKey);

        try {
            $deleted = $client->deleteWebhook($btcStoreId, $webhookId);
            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    public function getAllBtcPayStoresAssociative($baseUrl, $apiKey): array
    {
        $storesArray = [];
        $stores = $this->getAllBtcPayStores($baseUrl, $apiKey);

        foreach ($stores as $store) {
            $storeData = $store->getData();
            $storeId = $storeData['id'];
            $storesArray[$storeId] = $storeData;
        }
        return $storesArray;
    }

    public function getInvoicesByOrderIds(int $magentoStoreId, array $orderIds): \BTCPayServer\Result\InvoiceList
    {
        $client = new \BTCPayServer\Client\Invoice($this->getBtcPayServerBaseUrl(), $this->getApiKey('default', 0));
        $btcStoreId = $this->getBtcPayStore($magentoStoreId);
        $invoices = $client->getInvoicesByOrderIds($btcStoreId, $orderIds);
        return $invoices;
    }

    public function saveInvoiceInDb($invoice): bool
    {
        $tableName = $this->db->getTableName('btcpay_invoices');

        $magentoStoreId = $invoice['metadata']['magentoStoreId'];
        $magentoOrderId = $invoice['metadata']['magentoOrderId'];
        $invoiceId = $invoice['id'];
        $status = $invoice['status'];
        $btcPayStoreId = $invoice['storeId'];

        $affectedRows = $this->db->insert($tableName, ['order_id' => $magentoOrderId, 'invoice_id' => $invoiceId, 'status' => $status, 'btcpay_store_id' => $btcPayStoreId, 'magento_store_id' => $magentoStoreId]);

        if ($affectedRows > 0) {
            return true;
        }
        return false;
    }

    public function getPaymentInfo($magentoStoreId, $btcPayStoreId, $btcPayInvoiceId, $invoice)
    {
        $r = [];

        $btcPayInvoiceClient = new \BTCPayServer\Client\Invoice($this->getBtcPayServerBaseUrl(), $this->getApiKey('default', 0));
        $paymentMethods = $btcPayInvoiceClient->getPaymentMethods($btcPayStoreId, $btcPayInvoiceId);

        bcscale(16);

        $storeCurrency = $invoice->getData()['currency'];
        $invoiceAmount = $invoice->getData()['amount'];

        // An invoice can be paid with several payment methods/currencies
        // (e.g. on-chain and Lightning both paid). Record one entry per
        // currency instead of failing the whole webhook. BTCPay mirrors the
        // invoice's paid amount onto every payment method of the invoice
        // (only the method that actually received the payment carries
        // "payments" entries), so methods without payment entries are only
        // used as a fallback and deduplicated.
        $paidMethods = [];
        $mirrorMethods = [];
        $seenMirrors = [];
        foreach ($paymentMethods as $paymentMethod) {
            $pmData = $paymentMethod->getData();

            //TODO: getTotalPaid is the total, fees included. Maybe it is possible later to get the exact amount the shopkeeper will receive
            $totalPaid = $paymentMethod->getTotalPaid();

            //TODO: get due (amount left to be paid to shopkeeper, not actual amount that customer has to pay with fees included)

            //$due = $paymentMethod->getDue();
            //$amountOfTransactions = count($paymentMethod->getPayments());

            if (!isset($totalPaid) || bccomp((string)$totalPaid, '0') !== 1) {
                continue;
            }

            $currency = explode('-', (string)$paymentMethod->getPaymentMethod())[0];
            $rate = (string)($pmData['rate'] ?? '0');
            $amountPaid = bcmul($rate, (string)$totalPaid);

            $entry = [
                'currency' => $currency,
                'amount_received' => (string)$totalPaid,
                'rate' => $rate,
                'amount_paid_store_currency' => $this->getFormattedPrice((int)$magentoStoreId, (float)$amountPaid),
            ];

            $actualPayments = is_array($pmData['payments'] ?? null) ? count($pmData['payments']) : 0;
            if ($actualPayments > 0) {
                $paidMethods[] = $entry;
            } else {
                $mirrorKey = $entry['currency'] . '|' . $entry['amount_received'] . '|' . $entry['rate'];
                if (!isset($seenMirrors[$mirrorKey])) {
                    $seenMirrors[$mirrorKey] = true;
                    $mirrorMethods[] = $entry;
                }
            }
        }

        $payments = $paidMethods !== [] ? $paidMethods : $mirrorMethods;
        if ($payments === []) {
            return $r;
        }

        $r['store_currency'] = $storeCurrency;
        $r['invoice_amount'] = $this->getFormattedPrice((int)$magentoStoreId, (float)$invoiceAmount);
        $r['paid_at'] = date('Y-m-d H:i:s', $invoice->getData()['createdTime']);
        $r['payments'] = $payments;

        return $r;
    }

    public function getFormattedPrice(int $storeId, float $price)
    {
        return $this->priceHelper->currencyByStore($price, $storeId, true, false);
    }

    public function getBtcPayStorePaymentMethods(string $btcStoreId): array
    {
        $btcPayInvoiceClient = new \BTCPayServer\Client\StorePaymentMethod($this->getBtcPayServerBaseUrl(), $this->getApiKey('default', 0));

        return $btcPayInvoiceClient->getPaymentMethods($btcStoreId);
    }

    public function autoCancelOnExpiry(): bool
    {
        return (bool)$this->scopeConfig->getValue('payment/btcpay/auto_cancel');
    }

    public function markBtcPayInvoice(string $orderId, string $markInvoiceAs): array
    {
        // ONLY MARK MOST RECENT BTCPay Invoice
        $tableName = $this->db->getTableName('btcpay_invoices');
        $select = $this->db->select()->from($tableName);
        $select->where('order_id = ?', $orderId);
        $select->order('created_at DESC');
        $select->limit(1);

        $btcPayInvoice = $this->db->fetchAll($select)[0];

        $btcPayStoreId = $btcPayInvoice['btcpay_store_id'];
        $btcPayinvoiceId = $btcPayInvoice['invoice_id'];

        $client = new \BTCPayServer\Client\Invoice($this->getBtcPayServerBaseUrl(), $this->getApiKey('default', 0));

        $invoice = $client->markInvoiceStatus($btcPayStoreId, $btcPayinvoiceId, $markInvoiceAs);
        return $invoice->getData();
    }

    private function getPaymentDataValidator(): PaymentDataValidator
    {
        if ($this->paymentDataValidator === null) {
            $this->paymentDataValidator = new PaymentDataValidator();
        }

        return $this->paymentDataValidator;
    }
}
