<?php

declare(strict_types=1);

namespace App\Service\Payment;

use JsonException;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class NowPaymentsClient
{
    private const API_URL = 'https://api.nowpayments.io/v1/payment';

    private const SUPPORTED_PAY_CURRENCIES = [
        'usdttrc20',
        'trx',
    ];

    private const PRICE_CURRENCY = 'usd';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
                #[Autowire('%env(NOWPAYMENTS_API_KEY)%')]
                private readonly string $apiKey,
    ) {
        if (trim($this->apiKey) === '') {
            throw new RuntimeException(
                'NOWPayments API key is not configured.'
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function createPayment(
        string $priceAmount,
        string $payCurrency,
        string $orderPublicId,
        string $callbackUrl
    ): array {
        $priceAmount = trim($priceAmount);
        $payCurrency = strtolower(trim($payCurrency));
        $orderPublicId = trim($orderPublicId);
        $callbackUrl = trim($callbackUrl);

        if (!preg_match('/^\d{1,16}(?:\.\d{1,8})?$/D', $priceAmount)) {
            throw new \InvalidArgumentException('Invalid payment amount.');
        }

        if (bccomp($priceAmount, '0', 8) <= 0) {
            throw new \InvalidArgumentException(
                'Payment amount must be greater than zero.'
            );
        }

        if (!in_array($payCurrency, self::SUPPORTED_PAY_CURRENCIES, true)) {
            throw new \InvalidArgumentException(
                'Unsupported NOWPayments payment currency.'
            );
        }

        if ($orderPublicId === '' || mb_strlen($orderPublicId) > 100) {
            throw new \InvalidArgumentException(
                'Invalid order identifier.'
            );
        }

        if (
            !filter_var($callbackUrl, FILTER_VALIDATE_URL) ||
            parse_url($callbackUrl, PHP_URL_SCHEME) !== 'https'
        ) {
            throw new \InvalidArgumentException(
                'The NOWPayments callback URL must be a valid HTTPS URL.'
            );
        }

        // Normalize the decimal string without converting it to float.
        $priceAmount = bcadd($priceAmount, '0', 8);

        try {
            $payload = [
                'price_currency' => self::PRICE_CURRENCY,
                'pay_currency' => $payCurrency,
                'ipn_callback_url' => $callbackUrl,
                'order_id' => $orderPublicId,
                'order_description' => 'Bitcoin Lottery Order ' . $orderPublicId,
            ];

            $jsonPayload = '{"price_amount":'
                . $priceAmount
                . ','
                . substr(
                    json_encode($payload, JSON_THROW_ON_ERROR),
                    1
                );

        } catch (JsonException $exception) {
            throw new RuntimeException(
                'Could not encode the NOWPayments request.',
                0,
                $exception
            );
        }

        try {
            $response = $this->httpClient->request(
                'POST',
                self::API_URL,
                [
                    'headers' => [
                        'x-api-key' => $this->apiKey,
                        'Accept' => 'application/json',
                        'Content-Type' => 'application/json',
                    ],
                    'body' => $jsonPayload,
                    'timeout' => 20,
                ]
            );

            $statusCode = $response->getStatusCode();
            $responseBody = $response->getContent(false);

        } catch (TransportExceptionInterface $exception) {
            throw new RuntimeException(
                'Could not connect to NOWPayments.',
                0,
                $exception
            );
        }

        try {
            $data = json_decode(
                $responseBody,
                true,
                512,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException $exception) {
            throw new RuntimeException(
                'NOWPayments returned an invalid JSON response.',
                0,
                $exception
            );
        }

        if (!is_array($data)) {
            throw new RuntimeException(
                'Invalid NOWPayments response structure.'
            );
        }

        if ($statusCode < 200 || $statusCode >= 300) {
            $message = $data['message'] ?? $data['error'] ?? null;

            if (!is_string($message) || $message === '') {
                $message = 'NOWPayments API request failed.';
            }

            throw new RuntimeException(
                sprintf(
                    'NOWPayments API error (HTTP %d): %s',
                    $statusCode,
                    $message
                )
            );
        }

        $requiredFields = [
            'payment_id',
            'payment_status',
            'pay_address',
            'pay_amount',
        ];

        foreach ($requiredFields as $field) {
            if (
                !array_key_exists($field, $data) ||
                $data[$field] === null ||
                $data[$field] === ''
            ) {
                throw new RuntimeException(
                    sprintf(
                        'NOWPayments response is missing field: %s',
                        $field
                    )
                );
            }
        }

        if (
            !is_string($data['pay_address']) ||
            !is_numeric($data['pay_amount']) ||
            (!is_numeric($data['payment_id']) && !is_string($data['payment_id'])) ||
            !is_string($data['payment_status'])
        ) {
            throw new RuntimeException(
                'NOWPayments returned invalid payment data.'
            );
        }

        if (bccomp((string) $data['pay_amount'], '0', 8) <= 0) {
            throw new RuntimeException(
                'NOWPayments returned an invalid pay amount.'
            );
        }

        return $data;
    }
}
