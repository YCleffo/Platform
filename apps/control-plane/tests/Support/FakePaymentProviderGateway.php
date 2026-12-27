<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Support;

use ControlPlane\Payment\Provider\PaymentProviderException;
use ControlPlane\Payment\Provider\PaymentProviderGateway;
use ControlPlane\Payment\Provider\PaymentAttemptLookup;
use ControlPlane\Payment\Provider\ProviderAccount;
use ControlPlane\Payment\Provider\ProviderPayment;
use ControlPlane\Payment\Provider\ProviderPaymentRequest;
use ControlPlane\Payment\Provider\ProviderPaymentFailure;

final class FakePaymentProviderGateway implements PaymentProviderGateway, PaymentAttemptLookup
{
    /** @var array<string,array{ids:list<string>,cursor:?string}> */
    public array $lookupPages = [];

    public ?PaymentProviderException $lookupFailure = null;

    /** @var list<?string> Cursors of the requested pages. */
    public array $lookupCalls = [];

    public function lookupAttempts(ProviderAccount $account, string $attemptId, \DateTimeImmutable $createdAt, ?string $cursor): array
    {
        $this->lookupCalls[] = $cursor;
        if ($this->lookupFailure !== null) {
            throw $this->lookupFailure;
        }

        return $this->lookupPages[$cursor ?? ''] ?? ['ids' => [], 'cursor' => null];
    }

    /** @var list<array{ProviderAccount, ProviderPaymentRequest}> */
    public array $createCalls = [];

    /** @var list<array{ProviderAccount, string}> */
    public array $getCalls = [];

    public ?PaymentProviderException $createFailure = null;
    public ?ProviderPayment $createResponse = null;
    public ?ProviderPaymentFailure $createCancellation = null;

    /** @var ?\Closure(ProviderPaymentRequest): void Runs after the call is recorded; may throw to simulate a crash. */
    public ?\Closure $onCreate = null;

    /** @var ?array<string, bool> Overrides the methods offered by the shop. */
    public ?array $methods = null;

    /** @var array<string, ProviderPayment|PaymentProviderException> */
    public array $payments = [];

    public function codes(): array
    {
        return ['yookassa'];
    }

    public function checkoutMethods(ProviderAccount $account, string $currency): array
    {
        if ($this->methods !== null) {
            return $this->methods;
        }
        if ($account->providerCode === 'yookassa') {
            \ControlPlane\Payment\Provider\YooKassa\YooKassaFiscalPolicy::validate($account);
            return $currency === 'RUB' ? ['sbp' => false, 'bank_card' => true] : [];
        }

        return ['bank_card' => true];
    }

    public function createPayment(ProviderAccount $account, ProviderPaymentRequest $request): ProviderPayment
    {
        $this->createCalls[] = [$account, $request];
        if ($this->onCreate !== null) {
            ($this->onCreate)($request);
        }
        if ($this->createFailure !== null) {
            $failure = $this->createFailure;
            $this->createFailure = null;
            throw $failure;
        }
        if ($this->createResponse !== null) {
            return $this->createResponse;
        }
        if ($this->createCancellation !== null) {
            $failure = $this->createCancellation;
            $this->createCancellation = null;
            return new ProviderPayment(
                'yk-' . str_replace('-', '', $request->attemptId), 'canceled', false,
                $request->amountMinor, $request->currency,
                ['payment_id' => $request->paymentId, 'attempt_id' => $request->attemptId, 'invoice_id' => $request->invoiceId],
                null, null, null, $failure,
            );
        }
        $payment = new ProviderPayment(
            'yk-' . str_replace('-', '', $request->attemptId),
            'pending',
            false,
            $request->amountMinor,
            $request->currency,
            ['payment_id' => $request->paymentId, 'attempt_id' => $request->attemptId, 'invoice_id' => $request->invoiceId],
            'https://yookassa.test/confirmation/' . $request->attemptId,
            null,
        );
        $this->payments[$payment->id] = $payment;

        return $payment;
    }

    public function getPayment(ProviderAccount $account, string $providerPaymentId): ProviderPayment
    {
        $this->getCalls[] = [$account, $providerPaymentId];
        $result = $this->payments[$providerPaymentId] ?? null;
        if ($result instanceof PaymentProviderException) {
            throw $result;
        }
        if (!$result instanceof ProviderPayment) {
            throw PaymentProviderException::uncertain('provider_payment_unavailable');
        }

        return $result;
    }
}
