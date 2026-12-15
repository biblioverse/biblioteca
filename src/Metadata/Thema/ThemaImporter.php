<?php

namespace App\Metadata\Thema;

use App\Entity\ThemaCode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Loads the Thema code list from EDItEUR's files (one per language, merged by code). The list is not shipped with
 * Biblioteca: EDItEUR's terms do not allow republishing it, each instance downloads it.
 */
final readonly class ThemaImporter
{
    public const string VERSION = '1.7';
    public const string URL_EN = 'https://www.editeur.org/files/Thema/1.7/en/20261020_Thema_v1.7_en.json';
    public const string URL_FR = 'https://www.editeur.org/files/Thema/1.7/fr/20261020_Thema_v1.7_fr.json';

    public function __construct(private HttpClientInterface $httpClient, private EntityManagerInterface $entityManager, private ThemaScheme $scheme)
    {
    }

    /**
     * @param string $english a URL or a local file
     * @param string $french a URL or a local file
     *
     * @return array{created: int, updated: int, total: int}
     */
    public function import(string $english = self::URL_EN, string $french = self::URL_FR): array
    {
        $en = $this->codes($this->read($english));
        $fr = $this->codes($this->read($french));

        $repository = $this->entityManager->getRepository(ThemaCode::class);
        $existing = [];
        foreach ($repository->findAll() as $code) {
            $existing[$code->getCode()] = $code;
        }

        $created = 0;
        $updated = 0;
        foreach ($en as $value => $entry) {
            $labelFr = $fr[$value]['label'] ?? $entry['label'];
            if (isset($existing[$value])) {
                $existing[$value]->update($entry['parent'], $entry['label'], $labelFr, $entry['notes']);
                ++$updated;
            } else {
                $this->entityManager->persist(new ThemaCode($value, $entry['parent'], $entry['label'], $labelFr, $entry['notes']));
                ++$created;
            }
        }
        $this->entityManager->flush();
        $this->scheme->reset();

        return ['created' => $created, 'updated' => $updated, 'total' => count($en)];
    }

    private function read(string $source): string
    {
        if (preg_match('#^https?://#', $source) === 1) {
            return $this->httpClient->request('GET', $source, ['timeout' => 120])->getContent();
        }
        $content = file_get_contents($source);
        if ($content === false) {
            throw new \RuntimeException('Cannot read '.$source);
        }

        return $content;
    }

    /**
     * @return array<string, array{label: string, parent: ?string, notes: string}>
     */
    private function codes(string $json): array
    {
        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $list = is_array($data) && is_array($data['CodeList'] ?? null) ? $data['CodeList'] : [];
        $codes = is_array($list['ThemaCodes'] ?? null) ? $list['ThemaCodes'] : [];
        $entries = $codes['Code'] ?? null;
        if (!is_array($entries)) {
            throw new \RuntimeException('Not a Thema code list (CodeList.ThemaCodes.Code is missing)');
        }

        $codes = [];
        foreach ($entries as $entry) {
            if (!is_array($entry) || !is_scalar($entry['CodeValue'] ?? null)) {
                continue;
            }
            $value = trim((string) $entry['CodeValue']);
            $parent = is_scalar($entry['CodeParent'] ?? null) ? trim((string) $entry['CodeParent']) : '';
            $codes[$value] = [
                'label' => trim(is_scalar($entry['CodeDescription'] ?? null) ? (string) $entry['CodeDescription'] : $value),
                'parent' => $parent === '' ? null : $parent,
                'notes' => trim(is_scalar($entry['CodeNotes'] ?? null) ? (string) $entry['CodeNotes'] : ''),
            ];
        }

        return $codes;
    }
}
