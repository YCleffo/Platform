<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Unit;

use ControlPlane\Tests\Support\ControlOpenApi;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Attribute\Route;

final class OpenApiRouteParityTest extends TestCase
{
    public function testFinancialMutationContractsUseTypedBodiesAndResults(): void
    {
        $contract = ControlOpenApi::read();

        $create = $contract['paths']['/api/control/accounts/{accountId}/subscriptions']['post'];
        self::assertSame('#/components/requestBodies/CreateSubscription', $create['requestBody']['$ref']);
        self::assertSame('#/components/responses/SubscriptionCreated', $create['responses'][201]['$ref']);
        self::assertSame(['plan_price_id', 'quantity'], $contract['components']['requestBodies']['CreateSubscription']['content']['application/json']['schema']['required']);
        self::assertSame(['id', 'status'], $contract['components']['schemas']['SubscriptionCreated']['required']);
        $billing = $contract['paths']['/api/control/accounts/{accountId}/billing-profile']['put'];
        self::assertSame('#/components/requestBodies/BillingProfile', $billing['requestBody']['$ref']);
        $billingSchema = $contract['components']['requestBodies']['BillingProfile']['content']['application/json']['schema'];
        self::assertSame(['legal_name', 'country_code'], $billingSchema['required']);
        self::assertSame('object', $billingSchema['properties']['address']['type']);
        self::assertArrayHasKey(200, $contract['paths']['/api/control/accounts/{accountId}/onboarding/catalog-reviewed']['post']['responses']);

        $checkout = $contract['paths']['/api/control/accounts/{accountId}/payments/{paymentId}/checkout']['post'];
        self::assertSame('#/components/responses/CheckoutResult', $checkout['responses'][200]['$ref']);
        self::assertSame(['payment_id', 'attempt_id', 'provider', 'method', 'status', 'confirmation'], $contract['components']['schemas']['CheckoutResult']['required']);

        $resume = $contract['paths']['/api/control/accounts/{accountId}/payments/{paymentId}/attempts/{attemptId}/resume']['post'];
        self::assertSame('#/components/requestBodies/EmptyObject', $resume['requestBody']['$ref']);
        self::assertSame('#/components/responses/CheckoutResult', $resume['responses'][200]['$ref']);
        $attempt = $contract['components']['schemas']['PaymentAttempt']['properties'];
        self::assertSame(['string', 'null'], $attempt['resume_until']['type']);
        self::assertSame('date-time', $attempt['resume_until']['format']);
        self::assertArrayNotHasKey('provider_request_key', $attempt);

        $methods = $contract['paths']['/api/control/accounts/{accountId}/payment-methods']['get'];
        self::assertSame('#/components/responses/SavedPaymentMethods', $methods['responses'][200]['$ref']);
        $setDefault = $contract['paths']['/api/control/accounts/{accountId}/payment-methods/{methodId}/default']['post'];
        self::assertSame('#/components/requestBodies/EmptyObject', $setDefault['requestBody']['$ref']);
        self::assertSame('#/components/responses/SavedPaymentMethod', $setDefault['responses'][200]['$ref']);
        $savedMethod = $contract['components']['schemas']['SavedPaymentMethod'];
        self::assertContains('is_default', $savedMethod['required']);
        self::assertArrayNotHasKey('provider_method_reference', $savedMethod['properties']);

        $entitlements = $contract['paths']['/api/control/accounts/{accountId}/entitlements']['get'];
        self::assertSame('#/components/responses/EffectiveEntitlements', $entitlements['responses'][200]['$ref']);
        self::assertSame(['commercial_account_id', 'subscription', 'features'], $contract['components']['schemas']['EffectiveEntitlements']['required']);

        $external = $contract['paths']['/api/control/finance/plan-change-compensations/{changeId}']['post'];
        self::assertSame('#/components/requestBodies/ExternalCompensationEvidence', $external['requestBody']['$ref']);
        self::assertSame('#/components/responses/ExternalCompensation', $external['responses'][201]['$ref']);
        self::assertSame(['externalTransactionReference', 'documentReference', 'documentSha256'],
            $contract['components']['requestBodies']['ExternalCompensationEvidence']['content']['application/json']['schema']['required']);
        $approve = $contract['paths']['/api/control/finance/plan-change-compensations/attestations/{attestationId}/approve']['post'];
        self::assertSame('#/components/requestBodies/ExternalCompensationEvidence', $approve['requestBody']['$ref']);
        self::assertSame('#/components/responses/ExternalCompensation', $approve['responses'][200]['$ref']);
        self::assertContains('document_sha256', $contract['components']['schemas']['ExternalCompensation']['required']);
        self::assertContains('compensation_origin', $contract['components']['schemas']['PlanChange']['required']);

        $event = $contract['components']['schemas']['AuditEvent'];
        self::assertSame('refund', $event['if']['properties']['resource_type']['const'] ?? null);
        $publication = $event['then']['properties'];
        self::assertSame('null', $publication['actor_id']['type']);
        self::assertSame('null', $publication['correlation_id']['type']);
        self::assertEqualsCanonicalizing(
            ['refund.requested', 'refund.approved', 'refund.rejected', 'refund.succeeded', 'refund.canceled'],
            $publication['action']['enum'],
        );
        self::assertFalse($publication['metadata']['additionalProperties']);
        self::assertEqualsCanonicalizing(['amount_minor', 'currency', 'customer_rejection_reason'], array_keys($publication['metadata']['properties']));

        $late = $contract['paths']['/api/control/finance/refund-requests/{refundId}/resolve-late']['post'] ?? null;
        self::assertIsArray($late);
        self::assertSame([['bearerAuth' => []]], $late['security']);
        self::assertFalse($late['requestBody']['content']['application/json']['schema']['additionalProperties']);
        self::assertSame(['succeeded'], $late['responses'][200]['content']['application/json']['schema']['properties']['status']['enum']);
        foreach ([401, 403, 404, 409, 422, 503] as $status) {
            self::assertSame('#/components/responses/Error', $late['responses'][$status]['$ref']);
        }
        $base = '/api/control/finance/refund-requests/{refundId}/';
        $reconcile = $contract['paths'][$base . 'reconcile']['post'];
        $close = $contract['paths'][$base . 'close-missing']['post'];
        foreach ([$external, $approve, $reconcile, $close, $late] as $operation) {
            foreach ([502, 503] as $status) {
                self::assertSame('#/components/responses/Error', $operation['responses'][$status]['$ref'] ?? null);
            }
        }
        $review = $contract['components']['schemas']['FinanceReviewPage']['properties']['items']['items']['properties'];
        self::assertSame('uuid', $review['plan_change_id']['format']);
        foreach (['can_close_missing', 'late_provider_conflict', 'can_resolve_late'] as $flag) {
            self::assertSame('boolean', $review[$flag]['type']);
        }
    }

    public function testDeploymentReportsAndUsageMatchMachineEndpoints(): void
    {
        $contract = ControlOpenApi::read();
        $bodies = $contract['components']['requestBodies'];
        [$ready, $failed] = $bodies['DeploymentStatus']['content']['application/json']['schema']['oneOf'];
        self::assertFalse($ready['additionalProperties']);
        self::assertSame(['status', 'entitlementSequence'], $ready['required']);
        self::assertSame(1, $ready['properties']['entitlementSequence']['minimum']);
        self::assertFalse($failed['additionalProperties']);
        self::assertSame(['status', 'errorCode'], $failed['required']);
        self::assertSame(120, $failed['properties']['errorCode']['maxLength']);
        $usage = $bodies['UsageIngest']['content']['application/json']['schema'];
        self::assertFalse($usage['additionalProperties']);
        self::assertSame(0, $usage['properties']['delta']['not']['const']);
        self::assertSame(160, $usage['properties']['featureCode']['maxLength']);

        $paths = $contract['paths'];
        $status = $paths['/api/m2m/deployment/status']['post']['responses'][200]['content']['application/json']['schema'];
        self::assertSame(['ready', 'already_ready', 'failed'], $status['properties']['status']['enum']);
        $quota = $paths['/api/m2m/usage']['post']['responses'][200]['content']['application/json']['schema'];
        self::assertSame(['featureCode', 'mode', 'used', 'limit', 'remaining', 'exhausted'], $quota['required']);
        self::assertSame(['counter', 'gauge'], $quota['properties']['mode']['enum']);
        self::assertSame(['code', 'message'], $contract['components']['schemas']['Error']['properties']['error']['required']);
    }

    public function testSubscriptionSchemaIncludesBillingHealthContract(): void
    {
        $contract = ControlOpenApi::read();
        $schema = $contract['components']['schemas']['Subscription'] ?? null;
        self::assertIsArray($schema);
        self::assertContains('billing_status', $schema['required']);
        self::assertSame(['current', 'past_due'], $schema['properties']['billing_status']['enum']);
        self::assertSame(['string', 'null'], $schema['properties']['past_due_since']['type']);
        self::assertSame(['string', 'null'], $schema['properties']['grace_until']['type']);
        self::assertContains('auto_renew_enabled', $schema['required']);
        self::assertSame('boolean', $schema['properties']['auto_renew_enabled']['type']);
        $cancel = $contract['paths']['/api/control/accounts/{accountId}/subscriptions/{subscriptionId}/auto-renew/cancel']['post'];
        self::assertSame('#/components/responses/AutoRenewalDisabled', $cancel['responses'][200]['$ref']);
    }

    public function testEveryApplicationHttpRouteAndContractOperationRemainInParity(): void
    {
        $contract = ControlOpenApi::read();
        $documented = [];
        foreach (($contract['paths'] ?? []) as $path => $operations) {
            if (!is_array($operations)) continue;
            foreach ($operations as $method => $_operation) {
                $method = strtoupper((string) $method);
                if (in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) $documented[$method . ' ' . $path] = true;
            }
        }
        $routes = [];
        foreach (glob(dirname(__DIR__, 2) . '/src/Infrastructure/Http/*Controller.php') ?: [] as $file) {
            $class = 'ControlPlane\\Infrastructure\\Http\\' . basename($file, '.php');
            self::assertTrue(class_exists($class), "Controller {$class} must be autoloadable.");
            $reflection = new \ReflectionClass($class);
            $prefix = '';
            foreach ($reflection->getAttributes(Route::class) as $attribute) $prefix .= $attribute->newInstance()->getPath();
            foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                foreach ($method->getAttributes(Route::class) as $attribute) {
                    $route = $attribute->newInstance();
                    foreach ($route->getMethods() as $httpMethod) $routes[strtoupper($httpMethod) . ' ' . $prefix . $route->getPath()] = true;
                }
            }
        }
        ksort($routes); ksort($documented);
        self::assertSame(array_keys($routes), array_keys($documented), 'Symfony HTTP routes and OpenAPI operations must match exactly.');
    }
}
