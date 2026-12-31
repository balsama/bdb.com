<?php

namespace Bdb\Smoke;

/**
 * A tiny cookie-keeping HTTP client with form support.
 *
 * It deliberately uses no Drupal, Drush or Composer code, so the same tests can
 * run before and after a major upgrade.
 */
class Browser
{
    public int $status = 0;
    public string $body = '';
    public string $url = '';
    private \CurlHandle $curl;

    public function __construct(private readonly string $base)
    {
        $this->curl = curl_init();
        // The cookie makes Drupal's BigPipe send complete pages without JavaScript.
        curl_setopt_array($this->curl, self::options() + [
            CURLOPT_COOKIEFILE => '',
            CURLOPT_COOKIE => 'big_pipe_nojs=1',
        ]);
    }

    public static function options(): array
    {
        return [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_TIMEOUT => 45,
            CURLOPT_USERAGENT => 'bdb-smoke-test',
        ];
    }

    public function get(string $path): self
    {
        return $this->send($path, [CURLOPT_HTTPGET => true]);
    }

    /**
     * Fills in and submits the form whose id starts with $formId.
     */
    public function submit(string $formId, array $values, ?string $button = null): self
    {
        $xpath = self::xpath($this->body);
        $form = $xpath->query("//form[starts-with(@id, '$formId')]")->item(0);
        if (!$form) {
            throw new \RuntimeException("No form '$formId' at $this->url (HTTP $this->status)");
        }
        $data = [];
        foreach ($xpath->query('.//input[@name]|.//textarea[@name]|.//select[@name]', $form) as $field) {
            $name = $field->getAttribute('name');
            $type = strtolower($field->getAttribute('type'));
            if ($field->nodeName === 'select') {
                $option = $xpath->query('.//option[@selected]', $field)->item(0)
                    ?? $xpath->query('.//option', $field)->item(0);
                $data[$name] = $option?->getAttribute('value') ?? '';
            } elseif ($field->nodeName === 'textarea') {
                $data[$name] = $field->textContent;
            } elseif (in_array($type, ['checkbox', 'radio'])) {
                if ($field->hasAttribute('checked')) {
                    $data[$name] = $field->getAttribute('value') ?: 'on';
                }
            } elseif (!in_array($type, ['submit', 'button', 'image', 'file', 'reset'])) {
                $data[$name] = $field->getAttribute('value');
            }
        }
        foreach ($values as $name => $value) {
            if (!$xpath->query(".//*[@name='$name']", $form)->length) {
                throw new \RuntimeException("Form '$formId' has no field '$name'");
            }
            $data[$name] = $value;
        }
        $match = $button ? "[@value='$button']" : '';
        // Drupal names a form's main buttons "op"; others are for file uploads etc.
        $submit = $xpath->query(".//*[@type='submit'][@name='op']$match", $form)->item(0);
        if ($submit) {
            $data[$submit->getAttribute('name')] = $submit->getAttribute('value');
        }
        return $this->send(
            $form->getAttribute('action') ?: $this->url,
            [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($data)],
        );
    }

    public function text(): string
    {
        return self::textOf($this->body);
    }

    public static function xpath(string $html): \DOMXPath
    {
        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8"?>' . ($html ?: '<html></html>'));
        return new \DOMXPath($document);
    }

    /**
     * Visible text of the page, or of the part matching $query.
     */
    public static function textOf(string $html, string $query = '//body'): string
    {
        $xpath = self::xpath($html);
        foreach (iterator_to_array($xpath->query('//script|//style|//noscript|//template')) as $node) {
            $node->parentNode->removeChild($node);
        }
        $text = '';
        foreach ($xpath->query("$query//text()") as $node) {
            $text .= ' ' . $node->textContent;
        }
        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    private function send(string $url, array $options): self
    {
        if (!preg_match('#^https?://#', $url)) {
            $url = $this->base . '/' . ltrim($url, '/');
        }
        curl_setopt_array($this->curl, $options + [CURLOPT_URL => $url]);
        $this->body = (string) curl_exec($this->curl);
        $this->status = curl_getinfo($this->curl, CURLINFO_RESPONSE_CODE);
        $this->url = curl_getinfo($this->curl, CURLINFO_EFFECTIVE_URL);
        if (curl_errno($this->curl)) {
            throw new \RuntimeException("$url: " . curl_error($this->curl));
        }
        return $this;
    }
}
