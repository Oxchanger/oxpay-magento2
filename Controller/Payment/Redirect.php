<?php
/**
 * OxPay Checkout Redirect Controller.
 * Creates an OxPay invoice for the last placed order and redirects to hosted checkout.
 *
 * @copyright Copyright (c) 2026 OxWallet / OxLabs (https://oxwallet.app/oxpay)
 * @license   MIT
 */

declare(strict_types=1);

namespace OxLabs\OxPay\Controller\Payment;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Redirect as RedirectResult;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\UrlInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Store\Model\StoreManagerInterface;
use OxLabs\OxPay\Model\OxPayClient;
use Psr\Log\LoggerInterface;

class Redirect implements HttpGetActionInterface
{
    private CheckoutSession $checkoutSession;
    private OrderRepositoryInterface $orderRepository;
    private RedirectFactory $redirectFactory;
    private UrlInterface $urlBuilder;
    private StoreManagerInterface $storeManager;
    private ManagerInterface $messageManager;
    private OxPayClient $oxPayClient;
    private LoggerInterface $logger;

    public function __construct(
        CheckoutSession $checkoutSession,
        OrderRepositoryInterface $orderRepository,
        RedirectFactory $redirectFactory,
        UrlInterface $urlBuilder,
        StoreManagerInterface $storeManager,
        ManagerInterface $messageManager,
        OxPayClient $oxPayClient,
        LoggerInterface $logger
    ) {
        $this->checkoutSession = $checkoutSession;
        $this->orderRepository = $orderRepository;
        $this->redirectFactory = $redirectFactory;
        $this->urlBuilder = $urlBuilder;
        $this->storeManager = $storeManager;
        $this->messageManager = $messageManager;
        $this->oxPayClient = $oxPayClient;
        $this->logger = $logger;
    }

    public function execute(): RedirectResult
    {
        $redirect = $this->redirectFactory->create();
        $order = $this->checkoutSession->getLastRealOrder();

        if (!$order || !$order->getEntityId()) {
            $this->messageManager->addErrorMessage(__('Unable to locate your order for OxPay checkout.'));
            return $redirect->setPath('checkout/cart');
        }

        $storeId = (int) $order->getStoreId();
        $storeName = (string) $this->storeManager->getStore($storeId)->getName();
        $incrementId = (string) $order->getIncrementId();
        $currency = strtoupper((string) $order->getOrderCurrencyCode());
        $amount = number_format((float) $order->getGrandTotal(), 2, '.', '');

        $customerName = trim(
            (string) $order->getCustomerFirstname() . ' ' . (string) $order->getCustomerLastname()
        );
        if ($customerName === '' && $order->getBillingAddress()) {
            $customerName = trim(
                (string) $order->getBillingAddress()->getFirstname() . ' ' .
                (string) $order->getBillingAddress()->getLastname()
            );
        }

        $returnUrl = $this->urlBuilder->getUrl('oxpay/payment/returnaction', [
            '_secure' => true,
            '_query' => ['order_id' => $incrementId],
        ]);
        $cancelUrl = $this->urlBuilder->getUrl('oxpay/payment/returnaction', [
            '_secure' => true,
            '_query' => ['order_id' => $incrementId, 'cancelled' => '1'],
        ]);
        $webhookUrl = $this->urlBuilder->getUrl('oxpay/payment/webhook', ['_secure' => true]);

        $payload = [
            'amount' => $amount,
            'currency' => $currency,
            'orderId' => $incrementId,
            'title' => sprintf('%s Order #%s', $storeName, $incrementId),
            'custodyMode' => $this->oxPayClient->getCustodyMode($storeId),
            'returnUrl' => $returnUrl,
            'cancelUrl' => $cancelUrl,
            'webhookUrl' => $webhookUrl,
            'customer' => [
                'email' => (string) $order->getCustomerEmail(),
                'name' => $customerName,
            ],
            'metadata' => [
                'platform' => 'magento2',
                'pluginVersion' => OxPayClient::PLUGIN_VERSION,
            ],
        ];

        try {
            $invoice = $this->oxPayClient->createInvoice($payload, $storeId);
            $invoiceCode = (string) ($invoice['invoiceCode'] ?? '');
            $checkoutUrl = (string) ($invoice['checkoutUrl'] ?? '');

            $payment = $order->getPayment();
            if ($payment) {
                $payment->setAdditionalInformation('oxpay_invoice_code', $invoiceCode);
                $payment->setAdditionalInformation('oxpay_checkout_url', $checkoutUrl);
                $payment->setAdditionalInformation('oxpay_status', (string) ($invoice['status'] ?? 'PENDING'));
            }

            $order->addCommentToStatusHistory(
                sprintf('OxPay invoice created (%s). Redirecting customer to crypto checkout.', $invoiceCode)
            );
            $this->orderRepository->save($order);

            return $redirect->setUrl($checkoutUrl);
        } catch (\Throwable $e) {
            $this->logger->error('OxPay invoice creation failed', [
                'order_id' => $incrementId,
                'error' => $e->getMessage(),
            ]);
            $this->checkoutSession->restoreQuote();
            $this->messageManager->addErrorMessage(__('OxPay payment initialization failed: %1', $e->getMessage()));
            return $redirect->setPath('checkout/cart');
        }
    }
}
