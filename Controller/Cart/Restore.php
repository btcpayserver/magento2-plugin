<?php
declare(strict_types=1);

namespace Storefront\BTCPay\Controller\Cart;

use Exception;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\View\Result\PageFactory;
use Magento\Checkout\Model\Cart;
use Magento\Framework\Registry;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Psr\Log\LoggerInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Api\Data\OrderStatusHistoryInterface;
use Storefront\BTCPay\Model\BTCPay\BTCPayService;


class Restore extends Action
{

    protected $resultPageFactory;
    private $logger;

    /**
     * @var OrderRepositoryInterface $orderRepository
     */
    private $orderRepository;

    /**
     * @var Cart $cart
     */
    private $cart;

    /**
     * @var Registry $registry
     */
    private $registry;

    /**
     * @var OrderManagementInterface $orderManager
     */
    private $orderManager;

    /**
     * @var OrderStatusHistoryInterface $orderStatusHistory
     */
    private $orderStatusHistory;

    /**
     * @var BTCPayService
     */
    private $btcPayService;

    /**
     * @var CheckoutSession
     */
    private $checkoutSession;

    /**
     * @var OrderFactory
     */
    private $orderFactory;

    /**
     * @var OrderResource
     */
    private $orderResource;

    /**
     * @var LockManagerInterface
     */
    private $lockManager;

    /**
     * Constructor
     *
     * @param Context $context
     * @param LoggerInterface $logger
     * @param PageFactory $resultPageFactory
     * @param OrderRepositoryInterface $orderRepository
     * @param Cart $cart
     * @param Registry $registry
     * @param OrderManagementInterface $orderManager
     */
    public function __construct(Context $context, LoggerInterface $logger, PageFactory $resultPageFactory, OrderRepositoryInterface $orderRepository, Cart $cart, Registry $registry, OrderManagementInterface $orderManager, OrderStatusHistoryInterface $orderStatusHistory, BTCPayService $btcPayService, CheckoutSession $checkoutSession, LockManagerInterface $lockManager, OrderFactory $orderFactory, OrderResource $orderResource)
    {
        $this->resultPageFactory = $resultPageFactory;
        $this->logger = $logger;
        $this->orderRepository = $orderRepository;
        $this->cart = $cart;
        $this->registry = $registry;
        $this->orderManager = $orderManager;
        $this->orderStatusHistory;
        $this->btcPayService = $btcPayService;
        $this->checkoutSession = $checkoutSession;
        $this->lockManager = $lockManager;
        $this->orderFactory = $orderFactory;
        $this->orderResource = $orderResource;
        parent:: __construct($context);
    }

    /**
     * Execute view action
     *
     * @return ResultInterface
     */
    public function execute()
    {
        $resultRedirect = $this->resultRedirectFactory->create();
        $orderId = $this->getRequest()->getParam('order_id');
        $invoiceId = $this->getRequest()->getParam('invoice_id');
        $hash = $this->getRequest()->getParam('hash');
        if (!is_scalar($orderId)
            || !ctype_digit((string)$orderId)
            || !is_scalar($invoiceId)
            || (string)$invoiceId === ''
            || !is_scalar($hash)
            || (string)$hash === ''
        ) {
            return $resultRedirect->setPath('checkout/cart');
        }

        try {
            $order = $this->orderRepository->get((int)$orderId);
            if (!$this->checkoutSessionOwnsOrder($order)
                || !$this->btcPayService->isValidOrderHash($order, (string)$hash)
            ) {
                return $resultRedirect->setPath('checkout/cart');
            }

            // Serialize against webhook settlement processing of the same
            // order, so a restore can no longer cancel an order that is
            // concurrently being marked paid, and concurrent restores cannot
            // interleave.
            $lockName = $this->btcPayService->getOrderLockName((int)$orderId);
            if (!$this->lockManager->lock($lockName, BTCPayService::ORDER_LOCK_TIMEOUT)) {
                $this->logger->error('Could not acquire order lock for BTCPay cart restore of order ' . $orderId . '.');
                return $resultRedirect->setPath('checkout/cart');
            }

            try {
                // Load the order fresh from the DB under the lock and check it
                // BEFORE touching the cart: a settlement that committed while
                // this request was starting must not get its items duplicated
                // into the customer's cart, and a paid order is never canceled.
                // (OrderRepository caches instances, so a plain get() would
                // return the stale object read before the lock.)
                /** @var Order $freshOrder */
                $freshOrder = $this->orderFactory->create();
                $this->orderResource->load($freshOrder, (int)$orderId);
                if (!$freshOrder->getId()
                    || !$freshOrder->canCancel()
                    || $freshOrder->hasInvoices()
                ) {
                    $this->logger->error('BTCPay cart restore: order ' . $orderId . ' is no longer restorable, skipping.');
                    return $resultRedirect->setPath('checkout/cart');
                }

                $invoice = $this->btcPayService->getVerifiedInvoiceForOrder(
                    $freshOrder,
                    (string)$invoiceId
                );
                if (!$invoice
                    || !$invoice->isExpired()
                    || !$this->btcPayService->canRestoreExpiredOrder($freshOrder)
                ) {
                    return $resultRedirect->setPath('checkout/cart');
                }

                $items = $freshOrder->getItemsCollection();
                foreach ($items as $item) {
                    try {
                        $options = $item->getProductOptions();
                        $product = $item->getProduct();
                        if (isset($options['info_buyRequest'])) {
                            $options['info_buyRequest']['qty'] = $item['qty_ordered'];
                            $this->cart->addProduct($product, $options['info_buyRequest']);

                        } else {
                            $this->cart->addOrderItem($product);
                        }
                    } catch (Exception $e) {
                        $this->logger->critical($e);
                    }
                }

                $this->cart->save();

                $this->registry->register('isSecureArea', 'true');
                try {
                    // The per-order lock is held and the order was checked
                    // fresh above, so a settlement cannot have interleaved
                    // between the check and this cancel.
                    $freshOrder->cancel();
                    $freshOrder->addCommentToStatusHistory(__('The customer has left the payment page and has returned to the shop. The invoice is expired.'));
                    $freshOrder->save();
                } finally {
                    $this->registry->unregister('isSecureArea');
                }
            } finally {
                $this->lockManager->unlock($lockName);
            }


        } catch (\Exception $e) {
            $this->logger->error($e);
        }

        return $resultRedirect->setPath('checkout/cart');
    }

    private function checkoutSessionOwnsOrder(Order $order): bool
    {
        return (string)$this->checkoutSession->getLastOrderId() === (string)$order->getId()
            && (string)$this->checkoutSession->getLastRealOrderId()
                === (string)$order->getIncrementId();
    }
}
