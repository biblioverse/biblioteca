<?php

declare(strict_types=1);

namespace App\Kobo\DeviceConfig;

/**
 * Edits "Kobo eReader.conf" (a Qt settings file) so that the device talks to Biblioteca, or back to the Kobo store.
 *
 * Only the keys of [OneStoreServices] that matter are touched: every other line is kept as it is, since the file also
 * holds binary Qt values (@Variant, @DateTime…) that must not be re-encoded.
 */
final class KoboConfigPatcher
{
    public const string SECTION = 'OneStoreServices';
    public const string KOBO_STORE_API = 'https://storeapi.kobo.com';

    /**
     * What the Kobo store uses, to restore the device.
     */
    public const array KOBO_VALUES = [
        'api_endpoint' => self::KOBO_STORE_API,
        'image_host' => '//cdn.kobo.com/book-images/',
        'image_url_template' => 'https://cdn.kobo.com/book-images/{ImageId}/{Width}/{Height}/false/image.jpg',
        'image_url_quality_template' => 'https://cdn.kobo.com/book-images/{ImageId}/{Width}/{Height}/{Quality}/{IsGreyscale}/image.jpg',
        'reading_services_host' => 'https://readingservices.kobo.com',
    ];

    /**
     * The values pointing a device to Biblioteca. Also sent by the initialization endpoint, so that the device keeps them.
     *
     * @param string $apiBase the device's Kobo API URL, "https://host/kobo/<access key>"
     * @param string $host the instance URL, "https://host"
     *
     * @return array<string, string>
     */
    public static function bibliotecaValues(string $apiBase, string $host): array
    {
        $apiBase = rtrim($apiBase, '/');
        $host = rtrim($host, '/');

        return [
            'api_endpoint' => $apiBase,
            'image_host' => $host,
            'image_url_template' => $apiBase.'/image/{ImageId}/{width}/{height}/{Quality}/isGreyscale/image.jpg',
            'image_url_quality_template' => $apiBase.'/{ImageId}/{width}/{height}/false/image.jpg',
            'reading_services_host' => $host,
        ];
    }

    public static function looksLikeKoboConfig(string $content): bool
    {
        return preg_match('/^\[(ApplicationPreferences|OneStoreServices|PowerOptions|Reading)\]\s*$/m', $content) === 1;
    }

    public function connectToBiblioteca(string $content, string $apiBase, string $host): string
    {
        // The other store URLs ("book=https://storeapi.kobo.com/v1/products/…") go through Biblioteca as well
        return $this->patch($content, self::bibliotecaValues($apiBase, $host), self::KOBO_STORE_API, rtrim($apiBase, '/'));
    }

    public function restoreKoboStore(string $content, string $apiBase): string
    {
        return $this->patch($content, self::KOBO_VALUES, rtrim($apiBase, '/'), self::KOBO_STORE_API);
    }

    /**
     * Sets $values in [OneStoreServices] (adding the keys or the section when missing), and replaces the
     * $fromUrl prefix with $toUrl in the other values of the section.
     *
     * @param array<string, string> $values
     */
    public function patch(string $content, array $values, string $fromUrl, string $toUrl): string
    {
        $eol = str_contains($content, "\r\n") ? "\r\n" : "\n";
        $lines = preg_split("/\r?\n/", $content);
        $lines = is_array($lines) ? $lines : [];

        $start = null;
        $end = count($lines);
        foreach ($lines as $i => $line) {
            if (preg_match('/^\[(.+)\]\s*$/', $line, $m) !== 1) {
                continue;
            }
            if ($start !== null) {
                $end = $i;
                break;
            }
            if ($m[1] === self::SECTION) {
                $start = $i;
            }
        }

        if ($start === null) {
            // No section: add it at the end
            while ($lines !== [] && trim(end($lines)) === '') {
                array_pop($lines);
            }
            $lines[] = '';
            $lines[] = '['.self::SECTION.']';
            foreach ($values as $key => $value) {
                $lines[] = $key.'='.$value;
            }
            $lines[] = '';

            return implode($eol, $lines).$eol;
        }

        $missing = $values;
        for ($i = $start + 1; $i < $end; ++$i) {
            if (preg_match('/^([^=]+)=(.*)$/', $lines[$i], $m) !== 1) {
                continue;
            }
            $key = trim($m[1]);
            if (array_key_exists($key, $values)) {
                $lines[$i] = $key.'='.$values[$key];
                unset($missing[$key]);
            } elseif (str_contains($m[2], $fromUrl)) {
                $lines[$i] = $m[1].'='.str_replace($fromUrl, $toUrl, $m[2]);
            }
        }

        // New keys go after the last line of the section, before its trailing blank lines
        $insertAt = $end;
        while ($insertAt > $start + 1 && trim($lines[$insertAt - 1]) === '') {
            --$insertAt;
        }
        $added = [];
        foreach ($missing as $key => $value) {
            $added[] = $key.'='.$value;
        }
        array_splice($lines, $insertAt, 0, $added);

        return implode($eol, $lines);
    }
}
