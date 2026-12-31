<?php

namespace Bdb\Smoke;

/**
 * Fetches and summarizes pages for site.php.
 */
class Pages
{
    /**
     * Fetches several URLs at once.
     */
    public static function fetch(array $urls, bool $bodies = true): array
    {
        $results = [];
        foreach (array_chunk(array_unique($urls), 6) as $chunk) {
            $multi = curl_multi_init();
            $handles = [];
            foreach ($chunk as $url) {
                $handles[$url] = curl_init($url);
                curl_setopt_array($handles[$url], Browser::options());
                curl_multi_add_handle($multi, $handles[$url]);
            }
            do {
                curl_multi_exec($multi, $running);
                curl_multi_select($multi);
            } while ($running);
            foreach ($handles as $url => $handle) {
                $results[$url] = [
                    'status' => curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
                    'body' => $bodies ? (string) curl_multi_getcontent($handle) : '',
                ];
            }
        }
        return $results;
    }

    /**
     * The parts of a page that should survive an upgrade.
     */
    public static function summarize(string $html): array
    {
        $xpath = Browser::xpath($html);
        $list = fn(string $query) => array_map(
            fn($node) => trim(preg_replace('/\s+/u', ' ', $node->textContent)),
            iterator_to_array($xpath->query($query)),
        );
        return [
            'title' => implode($list('//title')),
            'headings' => implode(' / ', $list('//main//h1|//main//h2|//main//h3')),
            'menu' => implode(' / ', $list('//header//nav//a')),
            'text' => Browser::textOf($html, '//main'),
            'images' => (string) $xpath->query('//main//img')->length,
            'links' => (string) $xpath->query('//main//a')->length,
            'forms' => (string) $xpath->query('//main//form')->length,
        ];
    }

    /**
     * Same-site stylesheets, scripts and images used by a page.
     */
    public static function assets(string $html, string $base): array
    {
        $assets = [];
        $query = '//link[@rel="stylesheet"]/@href|//script/@src|//img/@src';
        foreach (Browser::xpath($html)->query($query) as $attribute) {
            $url = $attribute->value;
            if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
                $url = $base . $url;
            }
            if (str_starts_with($url, "$base/") || str_contains($url, 'digitaloceanspaces.com')) {
                $assets[] = $url;
            }
        }
        return $assets;
    }
}
