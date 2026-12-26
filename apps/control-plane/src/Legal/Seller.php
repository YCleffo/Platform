<?php

declare(strict_types=1);

namespace ControlPlane\Legal;

use ControlPlane\Identity\Domain\EmailPolicy;

final readonly class Seller
{
    /** @param array{name:string,inn:string,ogrn:string,address:string,email:string,phone:string,website:string} $profile */
    private function __construct(public array $profile)
    {
    }

    /** @param array<string, mixed> $data */
    public static function from(array $data): self
    {
        $limits = ['name' => 255, 'inn' => 12, 'ogrn' => 15, 'address' => 500, 'email' => 320, 'phone' => 25, 'website' => 253];
        if (array_diff_key($data, $limits) !== []) {
            throw new \InvalidArgumentException('Unknown merchant field.');
        }
        foreach ($limits as $field => $limit) {
            $value = $data[$field] ?? null;
            if (!is_string($value) || trim($value) === '' || mb_strlen($value) > $limit || preg_match('/[\p{C}<>]/u', $value)) {
                throw new \InvalidArgumentException('Invalid merchant profile.');
            }
            $data[$field] = trim($value);
        }
        $inn = $data['inn'];
        $ogrn = $data['ogrn'];
        $company = strlen($inn) === 10;
        if (!preg_match('/\A(?:[0-9]{10}|[0-9]{12})\z/D', $inn) || !preg_match('/\A(?:[0-9]{13}|[0-9]{15})\z/D', $ogrn)
            || strlen($ogrn) !== ($company ? 13 : 15) || !self::validInn($inn)
            || (int) substr($ogrn, -1) !== (int) substr($ogrn, 0, -1) % ($company ? 11 : 13) % 10
            || !preg_match('/\A\+[0-9]{7,15}\z/D', $data['phone'])
            || !preg_match('/\Ahttps:\/\/[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?\.[a-z]{2,63}\z/D', $data['website'])
            || !filter_var(substr($data['website'], 8), FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            throw new \InvalidArgumentException('Invalid merchant identifiers or contacts.');
        }

        return new self([
            'name' => $data['name'], 'inn' => $inn, 'ogrn' => $ogrn, 'address' => $data['address'],
            'email' => EmailPolicy::normalize($data['email'])['email'], 'phone' => $data['phone'], 'website' => $data['website'],
        ]);
    }

    private static function validInn(string $inn): bool
    {
        $weights = strlen($inn) === 10 ? [[2, 4, 10, 3, 5, 9, 4, 6, 8]] : [
            [7, 2, 4, 10, 3, 5, 9, 4, 6, 8], [3, 7, 2, 4, 10, 3, 5, 9, 4, 6, 8],
        ];
        foreach ($weights as $row) {
            $sum = 0;
            foreach ($row as $index => $factor) {
                $sum += (int) $inn[$index] * $factor;
            }
            if ($sum % 11 % 10 !== (int) $inn[count($row)]) {
                return false;
            }
        }

        return trim($inn, '0') !== '';
    }
}
