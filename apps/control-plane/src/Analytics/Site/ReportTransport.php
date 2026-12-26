<?php

declare(strict_types=1);

namespace ControlPlane\Analytics\Site;

use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Component\HttpKernel\Exception\HttpException;

final readonly class ReportTransport
{
    public function __construct(private HttpClientInterface $http)
    {
    }

    /** @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    public function request(string $method, string $url, #[\SensitiveParameter] array $options): array
    {
        try {
            $response = $this->http->request($method, $url, $options + [
                'max_redirects' => 0, 'timeout' => 8.0, 'max_duration' => 10.0, 'extra' => ['trace_content' => false],
            ]);
            $status = $response->getStatusCode();
            if ($status === 401 || $status === 403) {
                throw new HttpException(403, 'Statistics access denied.');
            }
            if ($status !== 200) {
                throw new HttpException(503, 'Statistics provider unavailable.');
            }
            $content = $response->getContent(false);
            if (strlen($content) > 2000000) {
                throw new \UnexpectedValueException('Statistics response is too large.');
            }
            $data = json_decode($content, true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($data) || array_is_list($data)) {
                throw new \UnexpectedValueException('Invalid statistics response.');
            }

            return $data;
        } catch (HttpException $error) {
            throw $error;
        } catch (\Throwable) {
            throw new HttpException(503, 'Statistics provider unavailable.');
        }
    }

    /** @return array<string, int> */
    public static function totals(mixed $values): array
    {
        if (!is_array($values) || !array_is_list($values) || count($values) !== 3) {
            throw new \UnexpectedValueException('Invalid statistics metrics.');
        }
        $normalized = [];
        foreach (['visits', 'users', 'pageviews'] as $index => $key) {
            $value = $values[$index];
            if ((!is_int($value) && !is_float($value) && !(is_string($value) && preg_match('/\A[0-9]{1,15}\z/D', $value)))
                || $value < 0 || $value > 9007199254740991 || (float) $value !== floor((float) $value)) {
                throw new \UnexpectedValueException('Invalid statistics count.');
            }
            $normalized[$key] = (int) $value;
        }

        return $normalized;
    }

    /** @return array<string, mixed>|null */
    public static function row(string $group, string $name, mixed $values): ?array
    {
        if ($group === 'pages') {
            $name = explode('?', explode('#', $name, 2)[0], 2)[0];
            if (!preg_match('~\A/(?:plans(?:/[a-zA-Z0-9._-]{1,120})?)?\z~D', $name)) {
                return null;
            }
        }
        if ($group === 'timeline' && !preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/D', $name)) {
            throw new \UnexpectedValueException('Invalid statistics date.');
        }
        if ($name === '' || mb_strlen($name) > 160 || preg_match('/[\p{C}<>]/u', $name)) {
            return null;
        }

        return ['label' => $name, ...self::totals($values)];
    }
}
