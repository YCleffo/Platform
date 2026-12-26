<?php

declare(strict_types=1);

namespace ControlPlane\Legal;

use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

final readonly class LegalPublications
{
    private const DOCUMENTS = ['offer', 'refunds', 'recurring', 'privacy', 'cookies', 'consent'];

    public function __construct(private Connection $db)
    {
    }

    public function publish(Seller $seller, string $author): string
    {
        $documents = ['ru' => $this->render('ru', $seller), 'en' => $this->render('en', $seller)];
        $profile = json_encode($seller->profile, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $text = json_encode($documents, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $hash = hash('sha256', $profile . "\n" . $text);
        $this->db->executeStatement('INSERT INTO commercial.legal_publications (seller, documents, sha256, published_by) VALUES (?::jsonb, ?::jsonb, ?, ?) ON CONFLICT (sha256) DO NOTHING', [$profile, $text, $hash, $author]);
        $id = $this->db->fetchOne('SELECT id FROM commercial.legal_publications WHERE sha256 = ?', [$hash]);

        return is_string($id) ? $id : throw new \LogicException('Merchant publication is unavailable.');
    }

    /** @return list<array<string, mixed>> */
    public function current(): array
    {
        $rows = $this->db->fetchAllAssociative(<<<'SQL'
SELECT p.id, p.seller, p.published_at FROM commercial.legal_publications p
WHERE EXISTS (SELECT 1 FROM commercial.payment_provider_accounts a WHERE a.legal_publication_id = p.id AND a.status = 'active')
   OR EXISTS (SELECT 1 FROM commercial.site_analytics_providers a WHERE a.publication_id = p.id AND a.enabled)
   OR (p.id = (SELECT id FROM commercial.legal_publications ORDER BY published_at DESC, id DESC LIMIT 1)
       AND NOT EXISTS (SELECT 1 FROM commercial.payment_provider_accounts WHERE status = 'active' AND legal_publication_id IS NOT NULL))
ORDER BY p.published_at DESC, p.id
SQL);
        foreach ($rows as &$row) {
            $row['seller'] = json_decode($row['seller'], true, 8, JSON_THROW_ON_ERROR);
            $row['published_at'] = (new \DateTimeImmutable($row['published_at']))->format(DATE_ATOM);
        }
        unset($row);

        return $rows;
    }

    /** @return array<string, mixed>|null */
    public function defaultPublication(): ?array
    {
        $current = null;
        foreach ($this->current() as $publication) {
            if ($current !== null && $current['seller'] !== $publication['seller']) {
                return null;
            }
            $current ??= $publication;
        }

        return $current;
    }

    /** @return array<string, mixed> */
    public function get(string $id, string $locale): array
    {
        if (!Uuid::isValid($id) || !in_array($locale, ['ru', 'en'], true)) {
            throw new \InvalidArgumentException('Invalid document version or language.');
        }
        $row = $this->db->fetchAssociative('SELECT id, published_at, seller, documents -> ?::text AS documents FROM commercial.legal_publications WHERE id = ?', [$locale, $id]);
        if ($row === false) {
            throw new \DomainException('Merchant publication is unavailable.');
        }
        $row['seller'] = json_decode($row['seller'], true, 8, JSON_THROW_ON_ERROR);
        $row['documents'] = json_decode($row['documents'], true, 16, JSON_THROW_ON_ERROR);
        $row['published_at'] = (new \DateTimeImmutable($row['published_at']))->format(DATE_ATOM);

        return $row;
    }

    /** @return array<string, array{title:string,sections:list<array{title:string,paragraphs:list<string>}>}> */
    private function render(string $locale, Seller $seller): array
    {
        $values = [];
        foreach ($seller->profile as $key => $value) {
            $values['{{' . $key . '}}'] = $value;
        }
        $documents = [];
        foreach (self::DOCUMENTS as $document) {
            $source = file_get_contents(__DIR__ . '/Documents/' . $locale . '/' . $document . '.md');
            if ($source === false || !str_starts_with($source, '# ')) {
                throw new \LogicException('Merchant template is unavailable.');
            }
            $parts = explode("\n## ", str_replace("\r\n", "\n", trim($source)));
            $title = substr(explode("\n", array_shift($parts), 2)[0], 2);
            $sections = [];
            foreach ($parts as $section) {
                $paragraphs = explode("\n\n", $section);
                $heading = array_shift($paragraphs);
                if ($heading === '' || $paragraphs === []) {
                    throw new \LogicException('Incomplete merchant template.');
                }
                $sections[] = ['title' => $heading, 'paragraphs' => array_map(static fn (string $text): string => strtr($text, $values), $paragraphs)];
            }
            if ($sections === [] || preg_match('/\{\{[^}]+\}\}/', strtr($source, $values))) {
                throw new \LogicException('Unresolved merchant template.');
            }
            $documents[$document] = ['title' => $title, 'sections' => $sections];
        }

        return $documents;
    }
}
