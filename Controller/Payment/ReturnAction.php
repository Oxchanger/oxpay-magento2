<?php
/**
 * OxPay Customer Return / Cancel Controller for Magento 2.
 *
 * @copyright Copyright (c) 2026 OxWallet / OxLabs (https://oxwallet.app/oxpay)
 * @license   MIT
 */

declare(strict_types=1);

namespace OxLabs\OxPay\Controller\Payment;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Message\ManagerInterface;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use OxLabs\OxPay\Model\OxPayClient;
use Psr\Log\LoggerInterface;

class ReturnAction implements HttpGetActionInterface
{
    private RequestInterface $request;
    private CheckoutSession $checkoutSession;
    private OrderFactory $orderFactory;
    private OrderManagementInterface $orderManagement;
    private RedirectFactory $redirectFactory;
    private ManagerInterface $messageManager;
    private OxPayClient $oxPayClient;
    private LoggerInterface $logger;

    public function __construct(
        RequestInterface $request,
        CheckoutSession $checkoutSession,
        OrderFactory $orderFactory,
        OrderManagementInterface $orderManagement,
        RedirectFactory $redirectFactory,
        ManagerInterface $messageManager,
        OxPayClient $oxPayClient,
        LoggerInterface $logger
    ) {
        $this->request = $request;
        $this->checkoutSession = $checkoutSession;
        $this->orderFactory = $orderFactory;
        $this->orderManagement = $orderManagement;
        $this->redirectFactory = $redirectFactory;
        $this->messageManager = $messageManager;
        $this->oxPayClient = $oxPayClient;
        $this->logger = $logger;
    }

    public function execute(): Redirect
    {
        $redirect = $this->redirectFactory->create();
        $orderIncrementId = trim((string) $this->request->getParam('order_id', ''));
        $cancelled = (string) $this->request->getParam('cancelled', '0') === '1';

        /** @var Order $order */
        $order = $orderIncrementId !== ''
            ? $this->orderFactory->create()->loadByIncrementId($orderIncrementId)
            : $this->checkoutSession->getLastRealOrder();

        if (!$order || !$order->getEntityId()) {
            $this->messageManager->addWarningMessage(__('Order session expired. Please check your order history.'));
            return $redirect->setPath('checkout/cart');
        }

        if ($cancelled) {
            if (in_array($order->getState(), [Order::STATE_NEW, Order::STATE_PENDING_PAYMENT], true) && $order->canCancel()) {
                try {
                    $this->orderManagement->cancel((int) $order->getEntityId());
                } catch (\Throwable $e) {
                    $this->logger->warning('OxPay cancel on return failed', ['error' => $e->getMessage()]);
                }
            }
            $this->checkoutSession->restoreQuote();
            $this->messageManager->addNoticeMessage(__('Your OxPay crypto payment was cancelled. Your cart has been restored.'));
            return $redirect->setPath('checkout/cart');
        }

        $payment = $order->getPayment();
        $invoiceCode = $payment ? (string) $payment->getAdditionalInformation('oxpay_invoice_code') : '';
        if ($invoiceCode !== '') {
            try {
                $invoice = $this->oxPayClient->getInvoice($invoiceCode, (int) $order->getStoreId());
                $status = strtoupper((string) ($invoice['status'] ?? ''));
                if ($status === 'EXPIRED' || $status === 'FAILED') {
                    $this->checkoutSession->restoreQuote();
                    $this->messageManager->addErrorMessage(__('Your OxPay invoice expired or failed. Please try again.'));
                    return $redirect->setPath('checkout/cart');
                }
            } catch (\Throwable $e) {
                $this->logger->warning('OxPay return status check skipped', [
                    'invoice_code' => $invoiceCode,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->checkoutSession->setLastOrderId($order->getEntityId());
        $this->checkoutSession->setLastRealOrderId($order->getIncrementId());
        $this->checkoutSession->setLastSuccessQuoteId($order->getQuoteId());

        return $redirect->setPath('checkout/onepage/success');
    }
}
