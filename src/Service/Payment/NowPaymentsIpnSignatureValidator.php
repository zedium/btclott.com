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
    public function isValid(array $payload, string $receivedSignature): bool
    {
        $receivedSignature = trim($receivedSignature);

        if (
            $receivedSignature === '' ||
            !preg_match('/^[a-fA-F0-9]{128}$/D', $receivedSignature)
        ) {
            return false;
        }

        // NOWPayments requires the top-level payload keys to be sorted.
        ksort($payload, SORT_STRING);

        try {
            $canonicalPayload = json_encode(
                $payload,
                JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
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
            strtolower($receivedSignature)
        );
    }
}
