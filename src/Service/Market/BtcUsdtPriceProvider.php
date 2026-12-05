<?php

declare(strict_types=1);

namespace App\Service\Market;

use Symfony\Contracts\HttpClient\HttpClientInterface;

final class BtcUsdtPriceProvider
{
    private const API_URL =
        'https://data-api.binance.vision/api/v3/ticker/price';

    public function __construct(
        private readonly HttpClientInterface $httpClient
    ) {
    }

    public function getCurrentPrice(): string
    {
        try {
            $response = $this->httpClient->request('GET', self::API_URL, [
                'query' => [
                    'symbol' => 'BTCUSDT',
                ],
                'timeout' => 10,
            ]);

            $statusCode = $response->getStatusCode();

            if ($statusCode !== 200) {
                throw new \RuntimeException(
                    sprintf('Binance returned HTTP status %d.', $statusCode)
                );
            }

            $data = $response->toArray();

        } catch (\Throwable $e) {
            throw new \RuntimeException(
                'Unable to retrieve BTC/USDT price from Binance.',
                previous: $e
            );
        }

        if (($data['symbol'] ?? null) !== 'BTCUSDT') {
            throw new \RuntimeException(
                'Binance returned an unexpected trading symbol.'
            );
        }

        $price = $data['price'] ?? null;

        if (
            !is_string($price) &&
            !is_int($price) &&
            !is_float($price)
        ) {
            throw new \RuntimeException(
                'Binance returned an invalid BTC/USDT price.'
            );
        }

        $price = (string) $price;

        if (!preg_match('/^\d{1,12}(?:\.\d{1,8})?$/D', $price)) {
            throw new \RuntimeException(
                'BTC/USDT price has an invalid decimal format.'
            );
        }

        if (bccomp($price, '0', 8) <= 0) {
            throw new \RuntimeException(
                'BTC/USDT price must be greater than zero.'
            );
        }

        return bcadd($price, '0', 8);
    }
}
