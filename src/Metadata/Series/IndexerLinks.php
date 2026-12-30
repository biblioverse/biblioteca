<?php

declare(strict_types=1);

namespace App\Metadata\Series;

use App\Config\ConfigValue;
use App\Entity\Book;
use App\Entity\MissingBook;

/**
 * Links searching a missing book in the user's own Prowlarr or Jackett. They are opened by the browser: Biblioteca
 * never calls these services, and needs no API key.
 */
final readonly class IndexerLinks
{
    /** Setting => name, and the search page under the address of the service */
    public const array SERVICES = [
        'PROWLARR_URL' => ['name' => 'Prowlarr', 'search' => '/search?query={query}'],
        'JACKETT_URL' => ['name' => 'Jackett', 'search' => '/UI/Dashboard#search={query}'],
    ];

    private const string PLACEHOLDER = '{query}';

    public function __construct(private ConfigValue $config)
    {
    }

    /**
     * @return array<string, string> setting => address, empty when it is not set
     */
    public function addresses(): array
    {
        $addresses = [];
        foreach (array_keys(self::SERVICES) as $setting) {
            $addresses[$setting] = trim((string) $this->config->resolve($setting));
        }

        return $addresses;
    }

    /**
     * @throws \InvalidArgumentException when it is not a web address
     */
    public function configure(string $setting, string $address): void
    {
        $address = trim($address);
        if (!isset(self::SERVICES[$setting]) || ($address !== '' && !self::isValid($address))) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a web address.', $address));
        }
        $this->config->update($setting, $address);
    }

    /**
     * @return array<string, string> name of the service => address of a search, with {query}
     */
    public function services(): array
    {
        $services = [];
        foreach ($this->addresses() as $setting => $address) {
            // The address may come from the environment: never link to something else than a web page
            if (!self::isValid($address)) {
                continue;
            }
            if (!str_contains($address, self::PLACEHOLDER)) {
                // Also when copied from the browser: http://host:9117/UI/Dashboard#search, http://host:9696/search
                $address = (string) preg_replace(['~[?#].*$~', '~/+$~', '~/(UI(/.*)?|search)$~i'], '', $address);
                $address .= self::SERVICES[$setting]['search'];
            }
            $services[self::SERVICES[$setting]['name']] = $address;
        }

        return $services;
    }

    /**
     * Searches by title and author, and by series and number: files are named either way. A standalone book only has the
     * first one.
     *
     * @param array<string, string> $services see services()
     *
     * @return array<string, array{title?: string, number?: string}> name of the service => links
     */
    public static function forBook(MissingBook $missing, array $services): array
    {
        $standalone = $missing->getSerie() === null;
        $queries = $standalone ? [] : ['number' => self::clean($missing->getSerie().' '.$missing->getSerieIndex())];
        // "T05" alone finds anything
        if ($standalone || !Book::isVolumeOnlyTitle($missing->getTitle())) {
            $queries = ['title' => self::clean($missing->getTitle().' '.($missing->getAuthors()[0] ?? ''))] + $queries;
        }

        $links = [];
        foreach ($services as $name => $address) {
            $links[$name] = array_map(static fn (string $query): string => str_replace(self::PLACEHOLDER, rawurlencode($query), $address), $queries);
        }

        return $links;
    }

    /**
     * Indexers look for every word: "mal…" or ":" would find nothing. The dot of a number (2.5) stays.
     */
    private static function clean(string $query): string
    {
        $query = str_replace('’', "'", $query);

        return trim((string) preg_replace('/(?:(?!(?<=\d)\.(?=\d))[^\p{L}\p{M}\p{N}\'\-])+/u', ' ', $query));
    }

    private static function isValid(string $address): bool
    {
        return preg_match('~^https?://[^\s/?#]+\S*$~i', $address) === 1;
    }
}
