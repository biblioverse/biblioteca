<?php

declare(strict_types=1);

namespace App\Tests\Library;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * An S3 server in memory, with one bucket: just what S3Storage asks.
 */
final class FakeS3
{
    public const string ENDPOINT = 'https://s3.test';
    public const string BUCKET = 'bucket';

    /** @var array<string, string> contents by key */
    public array $objects = [];

    /** @var list<string> "METHOD key" */
    public array $requests = [];

    /** @var array<string, int> status to answer, by "METHOD" or "METHOD key" */
    public array $failures = [];

    /** @var list<string> the headers of all the requests */
    public array $headers = [];

    /** Whether copies are cut: a server that says it copied, but did not */
    public bool $brokenCopies = false;

    public int $pageSize = 1000;

    public function client(): MockHttpClient
    {
        return new MockHttpClient($this->respond(...));
    }

    private function respond(string $method, string $url, array $options): MockResponse
    {
        $parts = parse_url($url);
        \assert(is_array($parts));
        $path = rawurldecode($parts['path'] ?? '');
        $key = ltrim(substr($path, strlen('/'.self::BUCKET)), '/');
        $this->requests[] = trim($method.' '.$key);
        $source = null;
        /** @var string $header */
        foreach (is_array($options['headers'] ?? null) ? $options['headers'] : [] as $header) {
            $this->headers[] = strtolower($header);
            if (str_starts_with(strtolower($header), 'x-amz-copy-source:')) {
                $source = substr(rawurldecode(trim(explode(':', $header, 2)[1])), strlen(self::BUCKET.'/'));
            }
        }
        $failure = $this->failures[trim($method.' '.$key)] ?? $this->failures[$method] ?? null;
        if ($failure !== null) {
            return $this->error($failure, 'AccessDenied');
        }

        if ($method === 'GET' && $key === '') {
            parse_str($parts['query'] ?? '', $query);

            if (isset($query['delimiter'])) {
                return $this->listFolders(is_string($query['prefix'] ?? null) ? $query['prefix'] : '');
            }

            return $this->list(is_string($query['prefix'] ?? null) ? $query['prefix'] : '', is_string($query['continuation-token'] ?? null) ? $query['continuation-token'] : '');
        }
        if ($method === 'PUT') {
            if ($source !== null) {
                $this->objects[$key] = $this->brokenCopies ? 'cut' : $this->objects[$source];

                return new MockResponse('<CopyObjectResult><ETag>"x"</ETag></CopyObjectResult>', ['response_headers' => ['Content-Type' => 'application/xml']]);
            }
            $this->objects[$key] = self::body($options['body'] ?? '');

            return new MockResponse('');
        }
        if ($method === 'DELETE') {
            unset($this->objects[$key]);

            return new MockResponse('', ['http_code' => 204]);
        }
        if (!isset($this->objects[$key])) {
            return $this->error(404, 'NoSuchKey');
        }

        return new MockResponse($method === 'HEAD' ? '' : $this->objects[$key], ['response_headers' => ['Content-Length' => (string) strlen($this->objects[$key])]]);
    }

    private function list(string $prefix, string $after): MockResponse
    {
        $keys = array_values(array_filter(array_keys($this->objects), static fn (string $key): bool => str_starts_with($key, $prefix) && $key > $after));
        sort($keys);
        $page = array_slice($keys, 0, $this->pageSize);
        $contents = implode('', array_map(fn (string $key): string => sprintf('<Contents><Key>%s</Key><Size>%d</Size></Contents>', htmlspecialchars($key, ENT_XML1), strlen($this->objects[$key])), $page));
        $more = count($keys) > count($page) ? sprintf('<IsTruncated>true</IsTruncated><NextContinuationToken>%s</NextContinuationToken>', htmlspecialchars((string) end($page), ENT_XML1)) : '<IsTruncated>false</IsTruncated>';

        return new MockResponse('<?xml version="1.0" encoding="UTF-8"?><ListBucketResult>'.$more.$contents.'</ListBucketResult>', ['response_headers' => ['Content-Type' => 'application/xml']]);
    }

    private function listFolders(string $prefix): MockResponse
    {
        $folders = [];
        foreach (array_keys($this->objects) as $key) {
            if (preg_match('#^'.preg_quote($prefix, '#').'([^/]+/)#', $key, $match) === 1) {
                $folders[$prefix.$match[1]] = true;
            }
        }
        $common = implode('', array_map(static fn (string $folder): string => sprintf('<CommonPrefixes><Prefix>%s</Prefix></CommonPrefixes>', htmlspecialchars($folder, ENT_XML1)), array_keys($folders)));

        return new MockResponse('<?xml version="1.0" encoding="UTF-8"?><ListBucketResult><IsTruncated>false</IsTruncated>'.$common.'</ListBucketResult>', ['response_headers' => ['Content-Type' => 'application/xml']]);
    }

    private function error(int $status, string $code): MockResponse
    {
        return new MockResponse(sprintf('<?xml version="1.0" encoding="UTF-8"?><Error><Code>%s</Code><Message>Refused</Message></Error>', $code), ['http_code' => $status, 'response_headers' => ['Content-Type' => 'application/xml']]);
    }

    private static function body(mixed $body): string
    {
        if (is_resource($body)) {
            return (string) stream_get_contents($body);
        }
        if ($body instanceof \Closure) {
            $content = '';
            while (is_string($chunk = $body(16372)) && $chunk !== '') {
                $content .= $chunk;
            }

            return $content;
        }

        return is_string($body) ? $body : '';
    }
}
