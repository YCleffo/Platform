<?php

declare(strict_types=1);

namespace ControlPlane\Payment\Provider;

final readonly class FiscalRegistration
{
    public function __construct(
        public ?\DateTimeImmutable $registeredAt,
        public ?string $storageNumber,
        public ?string $documentNumber,
        public ?string $attribute,
        public ?string $cashboxReceiptId,
        public ?int $taxSystemCode,
    ) {
        if (($storageNumber !== null && !preg_match('/\A[0-9]{16}\z/D', $storageNumber))
            || ($documentNumber !== null && !preg_match('/\A[0-9]{1,10}\z/D', $documentNumber))
            || ($attribute !== null && !preg_match('/\A[0-9]{1,10}\z/D', $attribute))
            || ($taxSystemCode !== null && ($taxSystemCode < 1 || $taxSystemCode > 6))
            || ($registeredAt !== null && abs($registeredAt->getOffset()) > 50400)) {
            throw new \UnexpectedValueException('Invalid fiscal registration.');
        }
    }
}
