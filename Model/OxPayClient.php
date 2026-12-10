<?php
/**
 * OxPay REST API & HMAC Webhook Client for Magento 2.
 *
 * @copyright Copyright (c) 2026 OxWallet / OxLabs (https://oxwallet.app/oxpay)
 * @license   MIT
 */

declare(strict_types=1);

namespace OxLabs\OxPay\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Model\ScopeInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

class OxPayClient
{
    public const PLUGIN_VERSION = '1.0.0';
    public const DEFAULT_API_URL = 'https://oxwallet.app';

    private const XML_PATH_API_URL = 'payment/oxpay/api_url';
    private const XML_PATH_API_KEY = 'payment/oxpay/api_key';
    private const XML_PATH_WEBHOOK_SECRET = 'payment/oxpay/webhook_secret';
    private const XML_PATH_CUSTODY_MODE = 'payment/oxpay/custody_mode';

    private ScopeConfigInterface $scopeConfig;
    private EncryptorInterface $encryptor;
    private LoggerInterface $logger;

    public function __construct(
        ScopeConfigInterface $scopeConfig,
        EncryptorInterface $encryptor,
        LoggerInterface $logger
    ) {
        $this->scopeConfig = $scopeConfig;
        $this->encryptor = $encryptor;
        $this->logger = $logger;
    }

    public function getApiUrl(?int $storeId = null): string
    {
        $url = trim((string) $this->scopeConfig->getValue(
            self::XML_PATH_API_URL,
            ScopeInterface::SCOPE_STORE,
            $storeId
        ));

        return rtrim($url !== '' ? $url : self::DEFAULT_API_URL, '/');
    }

    public function getApiKey(?int $storeId = null): string
    {
        $raw = (string) $this->scopeConfig->getValue(
            self::XML_PATH_API_KEY,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        return trim($this->decryptIfNeeded($raw));
    }

    public function getWebhookSecret(?int $storeId = null): string
    {
        $raw = (string) $this->scopeConfig->getValue(
            self::XML_PATH_WEBHOOK_SECRET,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        return trim($this->decryptIfNeeded($raw));
    }

    public function getCustodyMode(?int $storeId = null): string
    {
        $mode = trim((string) $this->scopeConfig->getValue(
            self::XML_PATH_CUSTODY_MODE,
            ScopeInterface::SCOPE_STORE,
            $storeId
        ));

        return in_array($mode, ['', 'non_custodial', 'custodial'], true) ? $mode : '';
    }

    /**
     * Create an OxPay invoice via POST {api_url}/v1/pay/invoices.
     *
     * @param array<string, mixed> $payload
     * @param int|null $storeId
     * @return array<string, mixed>
     */
    public function createInvoice(array $payload, ?int $storeId = null): array
    {
        $apiKey = $this->getApiKey($storeId);
        if ($apiKey === '') {
            throw new RuntimeException('OxPay API Key is not configured.');
        }

        if (!isset($payload['metadata']) || !is_array($payload['metadata'])) {
            $payload['metadata'] = [];
        }
        $payload['metadata']['platform'] = 'magento2';
        $payload['metadata']['pluginVersion'] = self::PLUGIN_VERSION;

        $endpoint = $this->getApiUrl($storeId) . '/v1/pay/invoices';
        $response = $this->request('POST', $endpoint, $apiKey, $payload);

        if (empty($response['ok']) || empty($response['invoice']['checkoutUrl'])) {
            $error = isset($response['error']) ? (string) $response['error'] : 'Failed to create OxPay invoice.';
            throw new RuntimeException($error);
        }

        return (array) $response['invoice'];
    }

    /**
     * Fetch an OxPay invoice via GET {api_url}/v1/pay/invoices/{invoiceCode}.
     *
     * @param string $invoiceCode
     * @param int|null $storeId
     * @return array<string, mixed>
     */
    public function getInvoice(string $invoiceCode, ?int $storeId = null): array
    {
        $apiKey = $this->getApiKey($storeId);
        if ($apiKey === '') {
            throw new RuntimeException('OxPay API Key is not configured.');
        }

        $endpoint = $this->getApiUrl($storeId) . '/v1/pay/invoices/' . rawurlencode($invoiceCode);
        $response = $this->request('GET', $endpoint, $apiKey);

        if (empty($response['ok']) || empty($response['invoice'])) {
            $error = isset($response['error']) ? (string) $response['error'] : 'Failed to fetch OxPay invoice.';
            throw new RuntimeException($error);
        }

        return (array) $response['invoice'];
    }

    /**
     * Verify HMAC-SHA256 webhook signature using constant-time comparison.
     */
    public function verifyWebhookSignature(
        string $rawBody,
        string $timestamp,
        string $signature,
        ?int $storeId = null
    ): bool {
        $secret = $this->getWebhookSecret($storeId);
        if ($secret === '') {
            return true;
        }
        if ($timestamp === '' || $signature === '') {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
        return hash_equals($expected, $signature);
    }

    /**
     * Execute HTTP request against OxPay API using cURL.
     *
     * @param string $method
     * @param string $url
     * @param string $apiKey
     * @param array<string, mixed>|null $payload
     * @return array<string, mixed>
     */
    private function request(string $method, string $url, string $apiKey, ?array $payload = null): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Unable to initialize cURL session.');
        }

        $headers = [
            'Accept: application/json',
            'X-OxPay-Key: ' . $apiKey,
        ];

        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CUSTOMREQUEST => $method,
        ];

        if ($payload !== null) {
            $jsonBody = json_encode($payload, JSON_UNESCAPED_SLASHES);
            if ($jsonBody === false) {
                curl_close($ch);
                throw new RuntimeException('Failed to encode OxPay request payload.');
            }
            $headers[] = 'Content-Type: application/json';
            $options[CURLOPT_POSTFIELDS] = $jsonBody;
        }

        $options[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $options);

        $rawResponse = curl_exec($ch);
        $curlError = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($rawResponse === false) {
            $this->logger->error('OxPay API cURL error', ['url' => $url, 'error' => $curlError]);
            throw new RuntimeException('OxPay API connection error: ' . $curlError);
        }

        $decoded = json_decode((string) $rawResponse, true);
        if (!is_array($decoded)) {
            $this->logger->error('OxPay API invalid JSON', ['url' => $url, 'http_code' => $httpCode]);
            throw new RuntimeException('OxPay API returned an invalid JSON response (HTTP ' . $httpCode . ').');
        }

        if ($httpCode < 200 || $httpCode >= 300) {
            $message = isset($decoded['error']) ? (string) $decoded['error'] : 'OxPay API HTTP error ' . $httpCode;
            $this->logger->error('OxPay API error response', ['url' => $url, 'http_code' => $httpCode, 'error' => $message]);
            throw new RuntimeException($message);
        }

        return $decoded;
    }

    private function decryptIfNeeded(string $value): string
    {
        if ($value === '') {
            return '';
        }

        try {
            $decrypted = $this->encryptor->decrypt($value);
            return $decrypted !== '' ? $decrypted : $value;
        } catch (\Throwable $e) {
            return $value;
        }
    }
}
