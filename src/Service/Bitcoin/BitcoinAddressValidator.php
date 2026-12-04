<?php

declare(strict_types=1);

namespace App\Service\Bitcoin;

final class BitcoinAddressValidator
{
    private const BASE58_ALPHABET =
        '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';

    private const BECH32_ALPHABET =
        'qpzry9x8gf2tvdw0s3jn54khce6mua7l';

    private const BECH32_CONSTANT = 1;
    private const BECH32M_CONSTANT = 0x2bc830a3;

    /**
     * Validates a Bitcoin Mainnet address.
     *
     * Supported formats:
     * - P2PKH (Base58Check)
     * - P2SH (Base58Check)
     * - SegWit v0 (Bech32)
     * - SegWit v1+ (Bech32m)
     */
    public function isValid(string $address): bool
    {
        $address = trim($address);

        if ($address === '' || strlen($address) > 90) {
            return false;
        }

        if ($this->isValidBase58Address($address)) {
            return true;
        }

        return $this->isValidBech32Address($address);
    }

    private function isValidBase58Address(string $address): bool
    {
        $decoded = $this->decodeBase58($address);

        if ($decoded === null || strlen($decoded) !== 25) {
            return false;
        }

        $version = ord($decoded[0]);

        // Bitcoin Mainnet:
        // 0x00 = P2PKH
        // 0x05 = P2SH
        if (!in_array($version, [0x00, 0x05], true)) {
            return false;
        }

        $payload = substr($decoded, 0, 21);
        $checksum = substr($decoded, 21, 4);

        $expectedChecksum = substr(
            hash('sha256', hash('sha256', $payload, true), true),
            0,
            4
        );

        return hash_equals($expectedChecksum, $checksum);
    }

    private function decodeBase58(string $address): ?string
    {
        if ($address === '') {
            return null;
        }

        $bytes = [0];

        $length = strlen($address);

        for ($i = 0; $i < $length; $i++) {
            $character = $address[$i];
            $digit = strpos(self::BASE58_ALPHABET, $character);

            if ($digit === false) {
                return null;
            }

            $carry = $digit;

            for ($j = 0, $byteCount = count($bytes); $j < $byteCount; $j++) {
                $value = ($bytes[$j] * 58) + $carry;

                $bytes[$j] = $value & 0xff;
                $carry = $value >> 8;
            }

            while ($carry > 0) {
                $bytes[] = $carry & 0xff;
                $carry >>= 8;
            }
        }

        $leadingZeros = 0;

        while (
            $leadingZeros < $length
            && $address[$leadingZeros] === '1'
        ) {
            $leadingZeros++;
        }

        $result = str_repeat("\x00", $leadingZeros);

        if (!(count($bytes) === 1 && $bytes[0] === 0)) {
            $bytes = array_reverse($bytes);

            foreach ($bytes as $byte) {
                $result .= chr($byte);
            }
        }

        return $result;
    }

    private function isValidBech32Address(string $address): bool
    {
        // Bech32 addresses cannot mix uppercase and lowercase.
        if ($address !== strtolower($address)
            && $address !== strtoupper($address)
        ) {
            return false;
        }

        $address = strtolower($address);

        if (strlen($address) < 8 || strlen($address) > 90) {
            return false;
        }

        // Bitcoin Mainnet SegWit HRP.
        if (!str_starts_with($address, 'bc1')) {
            return false;
        }

        $separatorPosition = strrpos($address, '1');

        if (
            $separatorPosition === false
            || $separatorPosition < 1
            || $separatorPosition + 7 > strlen($address)
        ) {
            return false;
        }

        $hrp = substr($address, 0, $separatorPosition);
        $dataPart = substr($address, $separatorPosition + 1);

        if ($hrp !== 'bc') {
            return false;
        }

        $data = [];

        for ($i = 0, $length = strlen($dataPart); $i < $length; $i++) {
            $value = strpos(self::BECH32_ALPHABET, $dataPart[$i]);

            if ($value === false) {
                return false;
            }

            $data[] = $value;
        }

        if (count($data) < 7) {
            return false;
        }

        $polymod = $this->bech32Polymod(
            array_merge(
                $this->expandHrp($hrp),
                $data
            )
        );

        $witnessVersion = $data[0];

        if ($witnessVersion < 0 || $witnessVersion > 16) {
            return false;
        }

        $checksumConstant = $witnessVersion === 0
            ? self::BECH32_CONSTANT
            : self::BECH32M_CONSTANT;

        if ($polymod !== $checksumConstant) {
            return false;
        }

        // Remove the six checksum values.
        $witnessProgramData = array_slice($data, 1, -6);

        $witnessProgram = $this->convertBits(
            $witnessProgramData,
            5,
            8,
            false
        );

        if ($witnessProgram === null) {
            return false;
        }

        $programLength = count($witnessProgram);

        if ($programLength < 2 || $programLength > 40) {
            return false;
        }

        // SegWit v0 only permits 20-byte and 32-byte programs.
        if ($witnessVersion === 0) {
            return in_array($programLength, [20, 32], true);
        }

        // Taproot (v1) requires a 32-byte witness program.
        if ($witnessVersion === 1 && $programLength !== 32) {
            return false;
        }

        return true;
    }

    private function expandHrp(string $hrp): array
    {
        $high = [];
        $low = [];

        for ($i = 0, $length = strlen($hrp); $i < $length; $i++) {
            $value = ord($hrp[$i]);

            $high[] = $value >> 5;
            $low[] = $value & 31;
        }

        return array_merge($high, [0], $low);
    }

    private function bech32Polymod(array $values): int
    {
        $generators = [
            0x3b6a57b2,
            0x26508e6d,
            0x1ea119fa,
            0x3d4233dd,
            0x2a1462b3,
        ];

        $checksum = 1;

        foreach ($values as $value) {
            $top = $checksum >> 25;

            $checksum = (($checksum & 0x1ffffff) << 5) ^ $value;

            for ($i = 0; $i < 5; $i++) {
                if (($top >> $i) & 1) {
                    $checksum ^= $generators[$i];
                }
            }
        }

        return $checksum;
    }

    private function convertBits(
        array $data,
        int $fromBits,
        int $toBits,
        bool $pad
    ): ?array {
        $accumulator = 0;
        $bits = 0;
        $result = [];

        $maxValue = (1 << $toBits) - 1;
        $maxAccumulator = (1 << ($fromBits + $toBits - 1)) - 1;

        foreach ($data as $value) {
            if ($value < 0 || ($value >> $fromBits) !== 0) {
                return null;
            }

            $accumulator = (
                    ($accumulator << $fromBits) | $value
                ) & $maxAccumulator;

            $bits += $fromBits;

            while ($bits >= $toBits) {
                $bits -= $toBits;

                $result[] = (
                        $accumulator >> $bits
                    ) & $maxValue;
            }
        }

        if ($pad) {
            if ($bits > 0) {
                $result[] = (
                        $accumulator << ($toBits - $bits)
                    ) & $maxValue;
            }
        } elseif (
            $bits >= $fromBits
            || (
                (($accumulator << ($toBits - $bits)) & $maxValue) !== 0
            )
        ) {
            return null;
        }

        return $result;
    }
}
