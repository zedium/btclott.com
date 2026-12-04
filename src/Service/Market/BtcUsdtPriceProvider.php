<?php

declare(strict_types=1);

namespace App\Service\Market;

final class BtcUsdtPriceProvider
{
    private const API_URL =
        'https://pro-api.coinmarketcap.com/public-api/v3/cryptocurrency/quotes/latest';

    public function getCurrentPrice(): string
    {
        return $this->getPrice();
    }

    public function getPrice(): string
    {
        $url = self::API_URL . '?' . http_build_query([
                'symbol' => 'BTC',
                'convert' => 'USDT',
            ]);

        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => 10,
                'ignore_errors' => true,
                'header' => implode("\r\n", [
                    'Accept: application/json',
                    'User-Agent: BTCLott/1.0',
                ]),
            ],
        ]);

        $response = @file_get_contents($url, false, $context);

        if ($response === false) {
            throw new \RuntimeException(
                'ارتباط با سرویس قیمت CoinMarketCap برقرار نشد.'
            );
        }

        $httpStatus = $this->getHttpStatus($http_response_header ?? []);

        if ($httpStatus !== 200) {
            throw new \RuntimeException(
                sprintf(
                    'CoinMarketCap پاسخ نامعتبر برگرداند. HTTP Status: %d',
                    $httpStatus
                )
            );
        }

        try {
            $data = json_decode(
                $response,
                true,
                512,
                JSON_THROW_ON_ERROR
            );
        } catch (\JsonException $e) {
            throw new \RuntimeException(
                'پاسخ CoinMarketCap معتبر نیست.',
                previous: $e
            );
        }

        if (!is_array($data)) {
            throw new \RuntimeException(
                'ساختار پاسخ CoinMarketCap نامعتبر است.'
            );
        }

        $errorCode = $data['status']['error_code'] ?? 0;

        if ((int) $errorCode !== 0) {
            $message = $data['status']['error_message']
                ?? 'خطای نامشخص از CoinMarketCap';

            throw new \RuntimeException(
                'CoinMarketCap: ' . $message
            );
        }

        $coins = $data['data'] ?? null;

        if (!is_array($coins) || $coins === []) {
            throw new \RuntimeException(
                'اطلاعات Bitcoin در پاسخ CoinMarketCap پیدا نشد.'
            );
        }

        $bitcoin = reset($coins);

        if (!is_array($bitcoin)) {
            throw new \RuntimeException(
                'اطلاعات Bitcoin نامعتبر است.'
            );
        }

        $quotes = $bitcoin['quote'] ?? null;

        if (!is_array($quotes)) {
            throw new \RuntimeException(
                'اطلاعات قیمت Bitcoin در پاسخ وجود ندارد.'
            );
        }

        $price = null;

        if (isset($quotes['USDT']['price'])) {
            $price = $quotes['USDT']['price'];
        } else {
            foreach ($quotes as $quote) {
                if (
                    is_array($quote) &&
                    ($quote['symbol'] ?? null) === 'USDT'
                ) {
                    $price = $quote['price'] ?? null;
                    break;
                }
            }
        }

        if (!is_numeric($price)) {
            throw new \RuntimeException(
                'قیمت BTC/USDT در پاسخ CoinMarketCap معتبر نیست.'
            );
        }

        $normalizedPrice = number_format(
            (float) $price,
            8,
            '.',
            ''
        );

        if (
            !function_exists('bccomp') ||
            bccomp($normalizedPrice, '0', 8) <= 0
        ) {
            throw new \RuntimeException(
                'قیمت دریافتی Bitcoin معتبر نیست.'
            );
        }

        return $normalizedPrice;
    }

    private function getHttpStatus(array $headers): int
    {
        foreach ($headers as $header) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $matches)) {
                return (int) $matches[1];
            }
        }

        return 0;
    }
}
