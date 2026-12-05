<?php

declare(strict_types=1);

namespace App\Service\Payment;

use JsonException;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class NowPaymentsIpnSignatureValidator
{
    public function __construct(
        #[Autowire('%env(NOWPAYMENTS_IPN_SECRET)%')]
        private readonly string $ipnSecret,
    ) {
        if (trim($this->ipnSecret) === '') {
            throw new RuntimeException(
                'NOWPayments IPN secret is not configured.'
            );
        }
    }

    /**
     * Verify a NOWPayments IPN signature.
     *
     * @param array<string, mixed> $payload
     */
    public function isValid(
        array $payload,
        string $receivedSignature
    ): bool {
        $receivedSignature = strtolower(trim($receivedSignature));

        if (
            $receivedSignature === '' ||
            !preg_match('/^[a-f0-9]{128}$/D', $receivedSignature)
        ) {
            return false;
        }

        try {
            $sortedPayload = $this->sortRecursively($payload);

            $canonicalPayload = json_encode(
                $sortedPayload,
                JSON_UNESCAPED_SLASHES
                | JSON_UNESCAPED_UNICODE
                | JSON_THROW_ON_ERROR
            );
        } catch (JsonException) {
            return false;
        }

        $expectedSignature = hash_hmac(
            'sha512',
            $canonicalPayload,
            trim($this->ipnSecret)
        );

        return hash_equals(
            $expectedSignature,
            $receivedSignature
        );
    }

    /**
     * Recursively sort associative array keys.
     *
     * Numeric list indexes retain their original order.
     *
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private function sortRecursively(array $data): array
    {
        if (!array_is_list($data)) {
            ksort($data, SORT_STRING);
        }

        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->sortRecursively($value);
            }
        }

        return $data;
    }
}
