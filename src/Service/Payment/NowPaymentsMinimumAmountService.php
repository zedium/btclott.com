<?php

declare(strict_types=1);

namespace App\Service\Payment;

use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

final class NowPaymentsMinimumAmountService
{
    private const API_URL = 'https://api.nowpayments.io/v1/min-amount';

    private const CURRENCY_TO = 'usdttrc20';

    private const FIAT_EQUIVALENT = 'usd';

    private const SUPPORTED_CURRENCIES = [
        'usdttrc20',
        'trx',
    ];

    public function __construct(
        private readonly HttpClientInterface $httpClient,
                #[Autowire('%env(NOWPAYMENTS_API_KEY)%')]
                private readonly string $apiKey,
    ) {
    }

    /**
     * @return array{
     *     currency_from: string,
     *     currency_to: string,
     *     min_amount: string,
     *     fiat_equivalent: string|null,
     *     is_fixed_rate: bool,
     *     is_fee_paid_by_user: bool
     * }
     */
    public function getMinimumAmount(string $currencyFrom): array
    {
        $currencyFrom = strtolower(trim($currencyFrom));

        if (!in_array($currencyFrom, self::SUPPORTED_CURRENCIES, true)) {
            throw new RuntimeException(
                'Unsupported payment currency.'
            );
        }

        try {
            $response = $this->httpClient->request(
                'GET',
                self::API_URL,
                [
                    'headers' => [
                        'x-api-key' => $this->apiKey,
                        'Accept' => 'application/json',
                    ],
                    'query' => [
                        'currency_from' => $currencyFrom,
                        'currency_to' => self::CURRENCY_TO,
                        'fiat_equivalent' => self::FIAT_EQUIVALENT,
                        'is_fixed_rate' => 'false',
                        'is_fee_paid_by_user' => 'false',
                    ],
                    'timeout' => 20,
                ]
            );

            $statusCode = $response->getStatusCode();
            $content = $response->getContent(false);

            if ($statusCode < 200 || $statusCode >= 300) {
                throw new RuntimeException(
                    sprintf(
                        'NOWPayments returned HTTP %d: %s',
                        $statusCode,
                        substr($content, 0, 1000)
                    )
                );
            }

            $data = json_decode(
                $content,
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            if (!is_array($data)) {
                throw new RuntimeException(
                    'Invalid NOWPayments API response.'
                );
            }

            $returnedCurrencyFrom = $data['currency_from'] ?? null;
            $returnedCurrencyTo = $data['currency_to'] ?? null;
            $minAmount = $data['min_amount'] ?? null;
            $fiatEquivalent = $data['fiat_equivalent'] ?? null;

            if (
                $returnedCurrencyFrom !== $currencyFrom ||
                $returnedCurrencyTo !== self::CURRENCY_TO
            ) {
                throw new RuntimeException(
                    'NOWPayments returned an unexpected currency pair.'
                );
            }

            if (
                (!is_string($minAmount) && !is_int($minAmount) && !is_float($minAmount)) ||
                !is_numeric((string) $minAmount) ||
                !preg_match('/^\d{1,16}(?:\.\d{1,8})?$/D', (string) $minAmount) ||
                bccomp((string) $minAmount, '0', 8) <= 0
            ) {
                throw new RuntimeException(
                    'NOWPayments returned an invalid minimum amount.'
                );
            }

            if (
                $fiatEquivalent !== null &&
                (
                    (!is_string($fiatEquivalent) && !is_int($fiatEquivalent) && !is_float($fiatEquivalent)) ||
                    !is_numeric((string) $fiatEquivalent)
                )
            ) {
                throw new RuntimeException(
                    'NOWPayments returned an invalid fiat equivalent.'
                );
            }

            return [
                'currency_from' => $returnedCurrencyFrom,
                'currency_to' => $returnedCurrencyTo,
                'min_amount' => (string) $minAmount,
                'fiat_equivalent' => $fiatEquivalent !== null
                    ? (string) $fiatEquivalent
                    : null,
                'is_fixed_rate' => false,
                'is_fee_paid_by_user' => false,
            ];
        } catch (Throwable $exception) {
            throw new RuntimeException(
                sprintf(
                    'Could not retrieve the minimum amount for %s from NOWPayments.',
                    $currencyFrom
                ),
                0,
                $exception
            );
        }
    }

    /**
     * @return array<string, array{
     *     currency_from: string,
     *     currency_to: string,
     *     min_amount: string,
     *     fiat_equivalent: string|null,
     *     is_fixed_rate: bool,
     *     is_fee_paid_by_user: bool
     * }>
     */
    public function getAllMinimumAmounts(): array
    {
        return [
            'usdttrc20' => $this->getMinimumAmount('usdttrc20'),
            'trx' => $this->getMinimumAmount('trx'),
        ];
    }
}
