<?php

declare(strict_types=1);

namespace ControlPlane\Analytics\Site;

use Symfony\Component\HttpKernel\Exception\HttpException;

final readonly class YandexMetrica implements SiteMetricProvider
{
    public function __construct(private ReportTransport $transport)
    {
    }

    public function code(): string
    {
        return 'yandex_metrica';
    }

    public function validate(string $counter, ?string $property): void
    {
        if (!preg_match('/\A[1-9][0-9]{0,11}\z/D', $counter) || $property !== null) {
            throw new \InvalidArgumentException('Invalid Yandex Metrica counter.');
        }
    }

    public function report(string $counter, ?string $property, #[\SensitiveParameter] string $credential, string $from, string $until): array
    {
        $this->validate($counter, $property);
        if (!preg_match('/\A[a-zA-Z0-9._~-]{12,2048}\z/D', $credential)) {
            throw new \InvalidArgumentException('Invalid Yandex OAuth token.');
        }
        $result = ['totals' => [], 'timeline' => [], 'sources' => [], 'pages' => []];
        foreach (['timeline' => 'date', 'sources' => 'lastSignTrafficSource', 'pages' => 'startURLPath'] as $group => $dimension) {
            $data = $this->transport->request('GET', 'https://api-metrika.yandex.net/stat/v1/data', [
                'headers' => ['Authorization' => 'OAuth ' . $credential],
                'query' => [
                    'ids' => $counter, 'date1' => $from, 'date2' => $until, 'accuracy' => 'full',
                    'metrics' => 'ym:s:visits,ym:s:users,ym:s:pageviews', 'dimensions' => 'ym:s:' . $dimension,
                    'sort' => $group === 'timeline' ? 'ym:s:date' : '-ym:s:visits',
                    'limit' => $group === 'timeline' ? 366 : 10,
                ],
            ]);
            try {
                if (!is_array($data['data'] ?? null) || !array_is_list($data['data'])) {
                    throw new \UnexpectedValueException('Invalid Metrica data.');
                }
                if ($group === 'timeline') {
                    $result['totals'] = ReportTransport::totals($data['totals'] ?? null);
                }
                foreach ($data['data'] as $row) {
                    $name = $row['dimensions'][0]['name'] ?? null;
                    if (!is_string($name)) {
                        continue;
                    }
                    $item = ReportTransport::row($group, $name, $row['metrics'] ?? null);
                    if ($item !== null) $result[$group][] = $item;
                }
            } catch (\Throwable) {
                throw new HttpException(503, 'Invalid Metrica data.');
            }
        }

        return $result;
    }
}
