<?php
/**
 * OxPay HMAC-SHA256 Verified Webhook Controller for Magento 2.
 *
 * @copyright Copyright (c) 2026 OxWallet / OxLabs (https://oxwallet.app/oxpay)
 * @license   MIT
 */

declare(strict_types=1);

namespace OxLabs\OxPay\Controller\Payment;

use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\DB\TransactionFactory;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\Service\InvoiceService;
use OxLabs\OxPay\Model\OxPayClient;
use Psr\Log\LoggerInterface;

class Webhook implements HttpPostActionInterface, CsrfAwareActionInterface
{
    private RequestInterface $request;
    private JsonFactory $jsonFactory;
    private OrderFactory $orderFactory;
    private OrderRepositoryInterface $orderRepository;
    private OrderManagementInterface $orderManagement;
    private InvoiceService $invoiceService;
    private TransactionFactory $transactionFactory;
    private OxPayClient $oxPayClient;
    private LoggerInterface $logger;

    public function __construct(
        RequestInterface $request,
        JsonFactory $jsonFactory,
        OrderFactory $orderFactory,
        OrderRepositoryInterface $orderRepository,
        OrderManagementInterface $orderManagement,
        InvoiceService $invoiceService,
        TransactionFactory $transactionFactory,
        OxPayClient $oxPayClient,
        LoggerInterface $logger
    ) {
        $this->request = $request;
        $this->jsonFactory = $jsonFactory;
        $this->orderFactory = $orderFactory;
        $this->orderRepository = $orderRepository;
        $this->orderManagement = $orderManagement;
        $this->invoiceService = $invoiceService;
        $this->transactionFactory = $transactionFactory;
        $this->oxPayClient = $oxPayClient;
        $this->logger = $logger;
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }

    public function execute(): Json
    {
        $result = $this->jsonFactory->create();
        $rawBody = (string) $this->request->getContent();
        $headerEvent = trim((string) $this->getHeader('X-OxPay-Event'));
        $timestamp = trim((string) $this->getHeader('X-OxPay-Timestamp'));
        $signature = trim((string) $this->getHeader('X-OxPay-Signature'));

        if (!$this->oxPayClient->verifyWebhookSignature($rawBody, $timestamp, $signature)) {
            return $result->setHttpResponseCode(401)->setData([
                'ok' => false,
                'error' => 'Invalid HMAC signature',
            ]);
        }

        $data = json_decode($rawBody, true);
        if (!is_array($data)) {
            return $result->setHttpResponseCode(400)->setData([
                'ok' => false,
                'error' => 'Invalid JSON payload',
            ]);
        }

        $event = (string) ($data['event'] ?? $headerEvent);
        if ($event === 'webhook.test') {
            return $result->setHttpResponseCode(200)->setData([
                'ok' => true,
                'message' => 'OxPay Magento 2 webhook verified',
            ]);
        }

        $invoiceData = isset($data['invoice']) && is_array($data['invoice']) ? $data['invoice'] : [];
        $orderIncrementId = (string) ($invoiceData['externalOrderId'] ?? $invoiceData['orderId'] ?? '');
        if ($orderIncrementId === '') {
            return $result->setHttpResponseCode(400)->setData([
                'ok' => false,
                'error' => 'Missing orderId in webhook payload',
            ]);
        }

        /** @var Order $order */
        $order = $this->orderFactory->create()->loadByIncrementId($orderIncrementId);
        if (!$order->getEntityId()) {
            return $result->setHttpResponseCode(404)->setData([
                'ok' => false,
                'error' => 'Order not found',
            ]);
        }

        $storeId = (int) $order->getStoreId();
        if (!$this->oxPayClient->verifyWebhookSignature($rawBody, $timestamp, $signature, $storeId)) {
            return $result->setHttpResponseCode(401)->setData([
                'ok' => false,
                'error' => 'Invalid HMAC signature for store',
            ]);
        }

        $status = strtoupper((string) ($invoiceData['status'] ?? ''));
        $invoiceCode = (string) ($invoiceData['invoiceCode'] ?? '');
        $txHash = (string) ($invoiceData['txHash'] ?? '');
        $receivedCrypto = (string) ($invoiceData['receivedCrypto'] ?? '');
        $symbol = (string) ($invoiceData['symbol'] ?? '');

        try {
            $this->processInvoiceStatus($order, $status, $invoiceCode, $txHash, $receivedCrypto, $symbol);
        } catch (\Throwable $e) {
            $this->logger->error('OxPay webhook processing failed', [
                'order_id' => $orderIncrementId,
                'status' => $status,
                'error' => $e->getMessage(),
            ]);
            return $result->setHttpResponseCode(500)->setData([
                'ok' => false,
                'error' => 'Internal error while updating order',
            ]);
        }

        return $result->setHttpResponseCode(200)->setData([
            'ok' => true,
            'orderId' => $orderIncrementId,
            'status' => $status,
        ]);
    }

    private function processInvoiceStatus(
        Order $order,
        string $status,
        string $invoiceCode,
        string $txHash,
        string $receivedCrypto,
        string $symbol
    ): void {
        $payment = $order->getPayment();
        if ($payment) {
            if ($invoiceCode !== '') {
                $payment->setAdditionalInformation('oxpay_invoice_code', $invoiceCode);
            }
            if ($txHash !== '') {
                $payment->setAdditionalInformation('oxpay_tx_hash', $txHash);
                $payment->setLastTransId($txHash);
            }
            $payment->setAdditionalInformation('oxpay_status', $status);
        }

        if ($status === 'PAID' || $status === 'OVERPAID') {
            if ($order->getState() === Order::STATE_PROCESSING || $order->getState() === Order::STATE_COMPLETE) {
                return;
            }

            if ($order->canInvoice()) {
                $invoice = $this->invoiceService->prepareInvoice($order);
                $invoice->setRequestedCaptureCase(Invoice::CAPTURE_OFFLINE);
                if ($txHash !== '') {
                    $invoice->setTransactionId($txHash);
                }
                $invoice->register();
                $invoice->pay();

                $order->setState(Order::STATE_PROCESSING);
                $order->setStatus($order->getConfig()->getStateDefaultStatus(Order::STATE_PROCESSING));
                $order->addCommentToStatusHistory(
                    sprintf(
                        'OxPay confirmed crypto payment (%s). Received: %s %s. Invoice: %s. TxHash: %s',
                        $status,
                        $receivedCrypto !== '' ? $receivedCrypto : 'full',
                        $symbol,
                        $invoiceCode,
                        $txHash !== '' ? $txHash : 'N/A'
                    )
                );

                $transaction = $this->transactionFactory->create();
                $transaction->addObject($invoice)->addObject($order)->save();
            } else {
                $order->setState(Order::STATE_PROCESSING);
                $order->setStatus($order->getConfig()->getStateDefaultStatus(Order::STATE_PROCESSING));
                $order->addCommentToStatusHistory(
                    sprintf('OxPay confirmed payment (%s). TxHash: %s', $status, $txHash !== '' ? $txHash : 'N/A')
                );
                $this->orderRepository->save($order);
            }
            return;
        }

        if ($status === 'PARTIALLY_PAID') {
            $order->setState(Order::STATE_HOLDED);
            $order->setStatus(Order::STATE_HOLDED);
            $order->addCommentToStatusHistory(
                sprintf(
                    'OxPay partial payment received (%s %s). Invoice: %s. TxHash: %s. Order placed on hold.',
                    $receivedCrypto,
                    $symbol,
                    $invoiceCode,
                    $txHash !== '' ? $txHash : 'N/A'
                )
            );
            $this->orderRepository->save($order);
            return;
        }

        if ($status === 'EXPIRED' || $status === 'FAILED') {
            if (in_array($order->getState(), [Order::STATE_NEW, Order::STATE_PENDING_PAYMENT], true) && $order->canCancel()) {
                $order->addCommentToStatusHistory(
                    sprintf('OxPay invoice %s marked as %s. Cancelling pending order.', $invoiceCode, $status)
                );
                $this->orderRepository->save($order);
                $this->orderManagement->cancel((int) $order->getEntityId());
            }
        }
    }

    private function getHeader(string $name): string
    {
        if (method_exists($this->request, 'getHeader')) {
            $value = $this->request->getHeader($name);
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        return isset($_SERVER[$serverKey]) ? (string) $_SERVER[$serverKey] : '';
    }
}
