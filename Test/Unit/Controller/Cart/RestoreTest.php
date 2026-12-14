<?php
declare(strict_types=1);

namespace Storefront\BTCPay\Test\Unit\Controller\Cart;

use Magento\Checkout\Model\Cart;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\Response\RedirectInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Registry;
use Magento\Framework\View\Result\PageFactory;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\Data\OrderStatusHistoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Storefront\BTCPay\Controller\Cart\Restore;
use Storefront\BTCPay\Model\BTCPay\BTCPayService;

class RestoreTest extends TestCase
{
    private const ORDER_ID = 5;
    private const ORDER_INCREMENT_ID = '000000005';
    private const INVOICE_ID = 'invoice-1';
    private const HASH = 'valid-hash';

    /**
     * @var Restore
     */
    private $controller;

    /**
     * @var OrderRepositoryInterface&MockObject
     */
    private $orderRepository;

    /**
     * @var Order&MockObject
     */
    private $order;

    /**
     * @var Order&MockObject
     */
    private $freshOrder;

    /**
     * @var BTCPayService&MockObject
     */
    private $btcPayService;

    /**
     * @var CheckoutSession&MockObject
     */
    private $checkoutSession;

    /**
     * @var LockManagerInterface&MockObject
     */
    private $lockManager;

    /**
     * @var Cart&MockObject
     */
    private $cart;

    /**
     * @var LoggerInterface&MockObject
     */
    private $logger;

    /**
     * @var bool
     */
    private $lockAcquired = true;

    /**
     * Request parameters handed to the controller, keyed by param name.
     *
     * @var array<string, string|null>
     */
    private array $requestParams = [
        'order_id' => '5',
        'invoice_id' => 'invoice-1',
        'hash' => 'valid-hash',
    ];

    /**
     * @var Redirect
     */
    private $redirect;

    /**
     * @var RequestInterface&MockObject
     */
    private $request;

    protected function setUp(): void
    {
        $this->order = $this->createMock(Order::class);
        $this->order->method('getId')->willReturn(self::ORDER_ID);
        $this->order->method('getIncrementId')->willReturn(self::ORDER_INCREMENT_ID);

        $this->freshOrder = $this->createMock(Order::class);
        $this->freshOrder->method('getId')->willReturn(self::ORDER_ID);

        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $this->orderRepository->method('get')->with(self::ORDER_ID)->willReturn($this->order);

        $orderFactory = $this->createMock(OrderFactory::class);
        $orderFactory->method('create')->willReturn($this->freshOrder);

        $orderResource = $this->createMock(OrderResource::class);
        $orderResource->method('load')->willReturnCallback(
            static function (Order $order, $value): void {
                // Loading is a no-op for the mocks; the fresh order mock is
                // pre-configured in setUp().
            }
        );

        $this->btcPayService = $this->createMock(BTCPayService::class);
        $this->btcPayService->method('isValidOrderHash')->willReturn(true);
        $this->btcPayService->method('getOrderLockName')
            ->with(self::ORDER_ID)
            ->willReturn('btcpay_order_' . self::ORDER_ID);

        $invoice = $this->createMock(\BTCPayServer\Result\Invoice::class);
        $invoice->method('isExpired')->willReturn(true);
        $this->btcPayService->method('getVerifiedInvoiceForOrder')->willReturn($invoice);
        $this->btcPayService->method('canRestoreExpiredOrder')->willReturn(true);

        $this->checkoutSession = new class extends CheckoutSession {
            public function __construct()
            {
                // Intentionally skip the parent constructor; only the two
                // ownership getters below are used by the controller.
            }

            public function getLastOrderId(): string
            {
                return '5';
            }

            public function getLastRealOrderId(): string
            {
                return '000000005';
            }
        };

        $this->lockManager = $this->createMock(LockManagerInterface::class);
        $this->lockAcquired = true;
        $this->lockManager->method('lock')->willReturnCallback(
            fn (): bool => $this->lockAcquired
        );

        $this->cart = $this->createMock(Cart::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        $this->redirect = $this->createMock(Redirect::class);
        $this->redirect->method('setPath')->willReturnSelf();

        $resultRedirectFactory = $this->createMock(RedirectFactory::class);
        $resultRedirectFactory->method('create')->willReturn($this->redirect);

        $this->request = $this->createMock(RequestInterface::class);
        $this->request->method('getParam')->willReturnCallback(
            fn (string $key) => $this->requestParams[$key] ?? null
        );

        $this->controller = new Restore(
            $this->createMock(Context::class),
            $this->logger,
            $this->createMock(PageFactory::class),
            $this->orderRepository,
            $this->cart,
            $this->createMock(Registry::class),
            $this->createMock(OrderManagementInterface::class),
            $this->createMock(OrderStatusHistoryInterface::class),
            $this->btcPayService,
            $this->checkoutSession,
            $this->lockManager,
            $orderFactory,
            $orderResource
        );

        $this->setProtectedProperty('_request', $this->request);
        $this->setProtectedProperty('resultRedirectFactory', $resultRedirectFactory);
    }

    public function testInvalidOrderIdRedirectsWithoutAnyProcessing(): void
    {
        $this->requestParams['order_id'] = 'not-a-number';

        $this->orderRepository->expects(self::never())->method('get');
        $this->lockManager->expects(self::never())->method('lock');

        self::assertSame($this->redirect, $this->controller->execute());
    }

    public function testLockFailureSkipsRestore(): void
    {
        $this->lockAcquired = false;

        $this->cart->expects(self::never())->method('save');
        $this->freshOrder->expects(self::never())->method('cancel');
        $this->lockManager->expects(self::never())->method('unlock');

        self::assertSame($this->redirect, $this->controller->execute());
    }

    public function testRestoreAddsItemsToCartAndCancelsExpiredOrder(): void
    {
        $errors = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('error')->willReturnCallback(function ($msg) use (&$errors) {
            $errors[] = is_string($msg) ? $msg : $msg->getMessage();
        });
        $loggerProperty = new \ReflectionProperty(Restore::class, 'logger');
        $loggerProperty->setValue($this->controller, $logger);

        $this->freshOrder->method('canCancel')->willReturn(true);
        $this->freshOrder->method('hasInvoices')->willReturn(false);

        $item = $this->createMock(Order\Item::class);
        $item->method('getProductOptions')->willReturn(['info_buyRequest' => ['qty' => 1]]);
        $item->method('offsetGet')->with('qty_ordered')->willReturn(2);
        $item->method('getProduct')->willReturn($this->createMock(\Magento\Catalog\Model\Product::class));

        $items = new \ArrayIterator([$item]);
        $this->freshOrder->method('getItemsCollection')->willReturn($items);

        $this->cart->expects(self::once())->method('save');
        $this->freshOrder->expects(self::once())->method('cancel');
        $this->freshOrder->expects(self::once())->method('save');
        $this->freshOrder->expects(self::once())->method('addCommentToStatusHistory');
        $this->lockManager->expects(self::once())->method('lock')->with('btcpay_order_' . self::ORDER_ID);
        $this->lockManager->expects(self::once())->method('unlock')->with('btcpay_order_' . self::ORDER_ID);

        self::assertSame($this->redirect, $this->controller->execute());

        self::assertSame([], $errors, 'Controller logged: ' . json_encode($errors));
    }

    public function testOrderThatJustGotPaidIsNeverCanceled(): void
    {
        $item = $this->createMock(Order\Item::class);
        $item->method('getProductOptions')->willReturn(['info_buyRequest' => ['qty' => 1]]);
        $item->method('offsetGet')->with('qty_ordered')->willReturn(2);
        $item->method('getProduct')->willReturn($this->createMock(\Magento\Catalog\Model\Product::class));
        $this->order->method('getItemsCollection')->willReturn(new \ArrayIterator([$item]));

        // The settlement webhook committed while this request was reading the
        // order; the fresh DB load must see it and refuse to cancel — and
        // since the guard runs before any cart mutation, the cart is left
        // untouched as well.
        $this->freshOrder->method('canCancel')->willReturn(false);

        $this->cart->expects(self::never())->method('save');
        $this->freshOrder->expects(self::never())->method('cancel');
        $this->freshOrder->expects(self::never())->method('save');
        $this->lockManager->expects(self::once())->method('unlock');

        self::assertSame($this->redirect, $this->controller->execute());
    }

    public function testOrderWithInvoicesIsNeverCanceled(): void
    {
        $this->freshOrder->method('canCancel')->willReturn(true);
        $this->freshOrder->method('hasInvoices')->willReturn(true);

        $this->freshOrder->expects(self::never())->method('cancel');
        $this->lockManager->expects(self::once())->method('unlock');

        self::assertSame($this->redirect, $this->controller->execute());
    }

    public function testOrderThatIsNoLongerExpiredIsNotTouched(): void
    {
        $invoice = $this->createMock(\BTCPayServer\Result\Invoice::class);
        $invoice->method('isExpired')->willReturn(false);
        $this->btcPayService->method('getVerifiedInvoiceForOrder')->willReturn($invoice);

        $this->cart->expects(self::never())->method('save');
        $this->freshOrder->expects(self::never())->method('cancel');
        $this->lockManager->expects(self::once())->method('unlock');

        self::assertSame($this->redirect, $this->controller->execute());
    }

    public function testUnlockHappensEvenWhenCancellationFails(): void
    {
        $this->freshOrder->method('canCancel')->willReturn(true);
        $this->freshOrder->method('hasInvoices')->willReturn(false);

        $item = $this->createMock(Order\Item::class);
        $item->method('getProductOptions')->willReturn(['info_buyRequest' => ['qty' => 1]]);
        $item->method('offsetGet')->with('qty_ordered')->willReturn(2);
        $item->method('getProduct')->willReturn($this->createMock(\Magento\Catalog\Model\Product::class));
        $this->order->method('getItemsCollection')->willReturn(new \ArrayIterator([$item]));

        $this->freshOrder->method('cancel')->willThrowException(new \RuntimeException('cancel failed'));

        $this->lockManager->expects(self::once())->method('unlock');

        self::assertSame($this->redirect, $this->controller->execute());
    }

    private function setProtectedProperty(string $name, $value): void
    {
        // setAccessible() is a no-op (and deprecated) since PHP 8.1.
        $property = new \ReflectionProperty(\Magento\Framework\App\Action\AbstractAction::class, $name);
        $property->setValue($this->controller, $value);
    }
}
