<?php

declare(strict_types=1);

namespace ControlPlane\Analytics\Site;

use Symfony\Component\HttpKernel\Exception\HttpException;

final readonly class GoogleAnalytics implements SiteMetricProvider
{
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    public function __construct(private ReportTransport $transport)
    {
    }

    public function code(): string
    {
        return 'google_analytics';
    }

    public function validate(string $counter, ?string $property): void
    {
        if (!preg_match('/\AG-[A-Z0-9]{6,24}\z/D', $counter)
            || ($property !== null && !preg_match('/\A[1-9][0-9]{0,15}\z/D', $property))) {
            throw new \InvalidArgumentException('Invalid GA4 measurement or property identifier.');
        }
    }

    public function report(string $counter, ?string $property, #[\SensitiveParameter] string $credential, string $from, string $until): array
    {
        $this->validate($counter, $property);
        if ($property === null) {
            throw new \InvalidArgumentException('A GA4 property is required for reports.');
        }
        $token = $this->accessToken($credential);
        $result = ['totals' => [], 'timeline' => [], 'sources' => [], 'pages' => []];
        foreach (['timeline' => 'date', 'sources' => 'sessionDefaultChannelGroup', 'pages' => 'pagePath'] as $group => $dimension) {
            $data = $this->transport->request('POST', 'https://analyticsdata.googleapis.com/v1beta/properties/' . $property . ':runReport', [
                'auth_bearer' => $token,
                'json' => [
                    'dateRanges' => [['startDate' => $from, 'endDate' => $until]],
                    'metrics' => [['name' => 'sessions'], ['name' => 'totalUsers'], ['name' => 'screenPageViews']],
                    'dimensions' => [['name' => $dimension]], 'metricAggregations' => ['TOTAL'],
                    'orderBys' => [$group === 'timeline' ? ['dimension' => ['dimensionName' => 'date']] : ['metric' => ['metricName' => 'sessions'], 'desc' => true]],
                    'limit' => $group === 'timeline' ? 366 : 10,
                ],
            ]);
            try {
                $rows = $data['rows'] ?? [];
                if (!is_array($rows) || !array_is_list($rows)) {
                    throw new \UnexpectedValueException('Invalid GA4 rows.');
                }
                if ($group === 'timeline') {
                    $totals = $data['totals'][0]['metricValues'] ?? ($rows === [] ? [['value' => '0'], ['value' => '0'], ['value' => '0']] : null);
                    $result['totals'] = ReportTransport::totals(array_column($totals, 'value'));
                }
                foreach ($rows as $row) {
                    $name = $row['dimensionValues'][0]['value'] ?? null;
                    if (!is_string($name)) {
                        throw new \UnexpectedValueException('Invalid GA4 dimension.');
                    }
                    if ($group === 'timeline') {
                        $name = substr($name, 0, 4) . '-' . substr($name, 4, 2) . '-' . substr($name, 6, 2);
                    }
                    $item = ReportTransport::row($group, $name, array_column($row['metricValues'], 'value'));
                    if ($item !== null) $result[$group][] = $item;
                }
            } catch (\Throwable) {
                throw new HttpException(503, 'Invalid GA4 response.');
            }
        }

        return $result;
    }

    private function accessToken(#[\SensitiveParameter] string $credential): string
    {
        if (!str_starts_with($credential, '{')) {
            if (!preg_match('/\A[a-zA-Z0-9._~-]{12,2048}\z/D', $credential)) {
                throw new \InvalidArgumentException('Invalid Google OAuth token.');
            }
            return $credential;
        }
        $account = json_decode($credential, true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($account) || ($account['type'] ?? null) !== 'service_account'
            || !is_string($account['client_email'] ?? null) || !str_ends_with($account['client_email'], '.iam.gserviceaccount.com')
            || !is_string($account['private_key'] ?? null)) {
            throw new \InvalidArgumentException('Invalid Google service account.');
        }
        $now = time();
        $header = self::base64Url(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $claims = self::base64Url(json_encode([
            'iss' => $account['client_email'], 'aud' => self::TOKEN_URL,
            'scope' => 'https://www.googleapis.com/auth/analytics.readonly', 'iat' => $now, 'exp' => $now + 300,
        ], JSON_THROW_ON_ERROR));
        $payload = $header . '.' . $claims;
        $key = openssl_pkey_get_private($account['private_key']);
        if ($key === false || !openssl_sign($payload, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new \InvalidArgumentException('Invalid Google service account signing key.');
        }
        $response = $this->transport->request('POST', self::TOKEN_URL, ['body' => [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $payload . '.' . self::base64Url($signature),
        ]]);
        if (!is_string($response['access_token'] ?? null) || ($response['token_type'] ?? null) !== 'Bearer') {
            throw new HttpException(503, 'Google token exchange failed.');
        }

        return $response['access_token'];
    }

    private static function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
