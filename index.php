<?php

declare(strict_types=1);

const REWRITE_PREFIX = 'https://removepaywall.co/search?url=';
const REQUEST_TIMEOUT_SECONDS = 15;
const CONNECT_TIMEOUT_SECONDS = 10;
const MAX_REDIRECTS = 5;
const USER_AGENT = 'Mozilla/5.0 (compatible; RemovePaywallFeedProxy/1.0)';
const ACCEPT_HEADER = 'application/rss+xml, application/atom+xml, application/xml, text/xml;q=0.9, */*;q=0.8';
const ALLOWED_MEDIA_TYPES = [
    'application/rss+xml',
    'application/atom+xml',
    'application/rdf+xml',
    'application/xml',
    'text/xml',
];

/**
 * Sends a plain-text HTTP error response and terminates execution.
 */
function sendErrorResponse(int $statusCode, string $message, array $extraHeaders = []): void
{
    http_response_code($statusCode);
    header('Content-Type: text/plain; charset=UTF-8');

    foreach ($extraHeaders as $headerLine) {
        header($headerLine);
    }

    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'HEAD') {
        echo $message;
    }

    exit;
}

/**
 * Reads and validates the target feed URL from the ?feed= query parameter.
 */
function resolveFeedUrl(): ?string
{
    $feedUrl = isset($_GET['feed']) ? trim((string) $_GET['feed']) : '';
    if ($feedUrl === '') {
        return null;
    }

    // Handle callers that accidentally double-encode the query parameter.
    if (preg_match('#^https?%3A%2F%2F#i', $feedUrl) === 1) {
        $feedUrl = rawurldecode($feedUrl);
    }

    if (filter_var($feedUrl, FILTER_VALIDATE_URL) === false) {
        return null;
    }

    $scheme = strtolower((string) parse_url($feedUrl, PHP_URL_SCHEME));
    $host = parse_url($feedUrl, PHP_URL_HOST);

    if (!in_array($scheme, ['http', 'https'], true) || !is_string($host) || $host === '') {
        return null;
    }

    return $feedUrl;
}

/**
 * Fetches an upstream feed via cURL or stream fallback.
 *
 * @return array{body: string, contentType: string}
 * @throws RuntimeException When the upstream request fails or returns an error status.
 */
function fetchFeed(string $url): array
{
    if (function_exists('curl_init')) {
        return fetchFeedWithCurl($url);
    }

    return fetchFeedWithStreams($url);
}

/**
 * Fetches an upstream feed using ext-curl.
 *
 * @return array{body: string, contentType: string}
 */
function fetchFeedWithCurl(string $url): array
{
    $ch = curl_init($url);
    if ($ch === false) {
        throw new RuntimeException('cURL konnte nicht initialisiert werden.');
    }

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => MAX_REDIRECTS,
        CURLOPT_TIMEOUT => REQUEST_TIMEOUT_SECONDS,
        CURLOPT_CONNECTTIMEOUT => CONNECT_TIMEOUT_SECONDS,
        CURLOPT_ENCODING => '',
        CURLOPT_USERAGENT => USER_AGENT,
        CURLOPT_HTTPHEADER => ['Accept: ' . ACCEPT_HEADER],
    ]);

    if (defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
        curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
        curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
    }

    $body = curl_exec($ch);
    $statusCode = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $contentType = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    $errorMessage = curl_error($ch);

    if (PHP_VERSION_ID < 80000) {
        curl_close($ch);
    }

    if (!is_string($body) || $body === '') {
        $reason = $errorMessage !== '' ? $errorMessage : 'Leere Antwort vom Feed-Server.';
        throw new RuntimeException($reason);
    }

    if ($statusCode < 200 || $statusCode >= 400) {
        throw new RuntimeException('Upstream HTTP-Status ' . $statusCode . '.');
    }

    return [
        'body' => $body,
        'contentType' => $contentType,
    ];
}

/**
 * Fetches an upstream feed using PHP HTTP stream wrappers when cURL is unavailable.
 *
 * @return array{body: string, contentType: string}
 */
function fetchFeedWithStreams(string $url): array
{
    if (!filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
        throw new RuntimeException('Weder cURL noch allow_url_fopen sind aktiviert.');
    }

    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => REQUEST_TIMEOUT_SECONDS,
            'follow_location' => 1,
            'max_redirects' => MAX_REDIRECTS,
            'ignore_errors' => true,
            'user_agent' => USER_AGENT,
            'header' => 'Accept: ' . ACCEPT_HEADER . "\r\n",
        ],
    ]);

    $http_response_header = [];
    $body = @file_get_contents($url, false, $context);
    $responseHeaders = $http_response_header;

    if ($responseHeaders === [] && function_exists('http_get_last_response_headers')) {
        $lastHeaders = http_get_last_response_headers();
        if (is_array($lastHeaders)) {
            $responseHeaders = $lastHeaders;
        }
    }

    $statusCode = 0;
    $contentType = '';

    foreach ($responseHeaders as $headerLine) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#i', $headerLine, $statusMatch) === 1) {
            $statusCode = (int) $statusMatch[1];
            continue;
        }
        if (stripos($headerLine, 'Content-Type:') === 0) {
            $contentType = trim(substr($headerLine, strlen('Content-Type:')));
        }
    }

    if (!is_string($body) || $body === '') {
        throw new RuntimeException('Leere Antwort oder Netzwerkfehler beim Abrufen des Feeds.');
    }

    if ($statusCode < 200 || $statusCode >= 400) {
        throw new RuntimeException('Upstream HTTP-Status ' . $statusCode . '.');
    }

    return [
        'body' => $body,
        'contentType' => $contentType,
    ];
}

/**
 * Determines the feed character encoding from HTTP headers or the XML declaration.
 */
function detectCharset(string $contentType, string $xml): string
{
    if (preg_match('/charset\s*=\s*"?([A-Za-z0-9._-]+)"?/i', $contentType, $matches) === 1) {
        return $matches[1];
    }

    $head = substr($xml, 0, 512);
    if (preg_match('/<\?xml[^>]+encoding\s*=\s*["\']([A-Za-z0-9._-]+)["\']/i', $head, $matches) === 1) {
        return $matches[1];
    }

    return 'UTF-8';
}

/**
 * Selects a safe XML/feed media type for the HTTP response.
 */
function detectMediaType(string $contentType): string
{
    $mediaType = strtolower(trim(explode(';', $contentType, 2)[0]));

    if (in_array($mediaType, ALLOWED_MEDIA_TYPES, true)) {
        return $mediaType;
    }

    return 'application/rss+xml';
}

/**
 * Prepends the RemovePaywall search prefix and URL-encodes the article URL.
 */
function rewriteArticleUrl(string $articleUrl, string $feedUrl): string
{
    $articleUrl = trim($articleUrl);
    if ($articleUrl === '' || strpos($articleUrl, REWRITE_PREFIX) === 0) {
        return $articleUrl;
    }

    $feedParts = parse_url($feedUrl);
    $scheme = is_array($feedParts) && isset($feedParts['scheme']) ? (string) $feedParts['scheme'] : '';
    $host = is_array($feedParts) && isset($feedParts['host']) ? (string) $feedParts['host'] : '';
    $port = is_array($feedParts) && isset($feedParts['port']) ? ':' . (string) $feedParts['port'] : '';

    if (strpos($articleUrl, '//') === 0 && $scheme !== '') {
        $articleUrl = $scheme . ':' . $articleUrl;
    } elseif ($articleUrl[0] === '/' && $scheme !== '' && $host !== '') {
        $articleUrl = $scheme . '://' . $host . $port . $articleUrl;
    }

    if (preg_match('#^https?://#i', $articleUrl) !== 1) {
        return $articleUrl;
    }

    return REWRITE_PREFIX . rawurlencode($articleUrl);
}

/**
 * Checks whether an Atom link relation targets the article itself.
 */
function isAlternateLinkRel(string $rel): bool
{
    $normalized = strtolower(trim($rel));

    return $normalized === ''
        || $normalized === 'alternate'
        || $normalized === 'http://www.iana.org/assignments/relation/alternate';
}

/**
 * Rewrites article URLs inside an RSS or Atom feed while keeping all other content intact.
 */
function transformFeedXml(string $xml, string $feedUrl, string $charset): string
{
    if (strncmp($xml, "\xEF\xBB\xBF", 3) === 0) {
        $xml = substr($xml, 3);
    }
    $xml = ltrim($xml);

    if (class_exists('DOMDocument') && class_exists('DOMXPath')) {
        $domResult = transformFeedWithDom($xml, $feedUrl, $charset);
        if ($domResult !== null) {
            return $domResult;
        }
    }

    return rewriteFeedWithRegex($xml, $feedUrl);
}

/**
 * Transforms the feed using DOMDocument/DOMXPath; returns null if XML parsing fails.
 */
function transformFeedWithDom(string $xml, string $feedUrl, string $charset): ?string
{
    $previousLibxmlErrors = libxml_use_internal_errors(true);

    $dom = new DOMDocument();
    $dom->preserveWhiteSpace = true;
    $dom->formatOutput = false;

    $loaded = $dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT);
    libxml_clear_errors();
    libxml_use_internal_errors($previousLibxmlErrors);

    if (!$loaded) {
        return null;
    }

    // Ensure libxml serializes UTF-8 characters directly instead of escaping umlauts as hex entities.
    if (empty($dom->encoding)) {
        $dom->encoding = $charset !== '' ? $charset : 'UTF-8';
    }

    $xpath = new DOMXPath($dom);

    $itemUrlNodes = $xpath->query('//*[local-name()="item"]/*[local-name()="link" or local-name()="guid"]');
    if ($itemUrlNodes instanceof DOMNodeList) {
        foreach ($itemUrlNodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }

            if ($node->namespaceURI === 'http://www.w3.org/2005/Atom' && $node->hasAttribute('href')) {
                rewriteAtomElementHref($node, $feedUrl);
                continue;
            }

            $originalUrl = trim($node->textContent);
            $rewrittenUrl = rewriteArticleUrl($originalUrl, $feedUrl);
            if ($rewrittenUrl === $originalUrl) {
                continue;
            }

            while ($node->firstChild !== null) {
                $node->removeChild($node->firstChild);
            }
            $node->appendChild($dom->createTextNode($rewrittenUrl));
        }
    }

    $entryLinks = $xpath->query('//*[local-name()="entry"]/*[local-name()="link"]');
    if ($entryLinks instanceof DOMNodeList) {
        foreach ($entryLinks as $node) {
            if ($node instanceof DOMElement && $node->hasAttribute('href')) {
                rewriteAtomElementHref($node, $feedUrl);
            }
        }
    }

    $output = $dom->saveXML();

    return is_string($output) && $output !== '' ? $output : null;
}

/**
 * Rewrites the href attribute of an Atom link element when its rel is empty or alternate.
 */
function rewriteAtomElementHref(DOMElement $element, string $feedUrl): void
{
    if (!isAlternateLinkRel($element->getAttribute('rel'))) {
        return;
    }

    $originalUrl = $element->getAttribute('href');
    $rewrittenUrl = rewriteArticleUrl($originalUrl, $feedUrl);
    if ($rewrittenUrl !== $originalUrl) {
        $element->setAttribute('href', $rewrittenUrl);
    }
}

/**
 * Fallback transformer for feeds with minor XML issues or environments without ext-dom.
 */
function rewriteFeedWithRegex(string $xml, string $feedUrl): string
{
    $xml = (string) preg_replace_callback(
        '#<item\b[^>]*>.*?</item>#is',
        static function (array $itemMatch) use ($feedUrl): string {
            return (string) preg_replace_callback(
                '#(<(link|guid)(?:\s[^>]*)?(?<!/)>)(.*?)(</\2>)#is',
                static function (array $linkMatch) use ($feedUrl): string {
                    $inner = $linkMatch[3];
                    if (preg_match('/^\s*<!\[CDATA\[(.*?)\]\]>\s*$/s', $inner, $cdataMatch) === 1) {
                        $rawUrl = trim($cdataMatch[1]);
                    } else {
                        $rawUrl = trim(html_entity_decode($inner, ENT_XML1 | ENT_QUOTES, 'UTF-8'));
                    }

                    $rewrittenUrl = rewriteArticleUrl($rawUrl, $feedUrl);
                    if ($rewrittenUrl === $rawUrl) {
                        return $linkMatch[0];
                    }

                    return $linkMatch[1]
                        . htmlspecialchars($rewrittenUrl, ENT_XML1 | ENT_COMPAT, 'UTF-8')
                        . $linkMatch[4];
                },
                $itemMatch[0]
            );
        },
        $xml
    );

    $xml = (string) preg_replace_callback(
        '#<entry\b[^>]*>.*?</entry>#is',
        static function (array $entryMatch) use ($feedUrl): string {
            return (string) preg_replace_callback(
                '#<link\b([^>]*)>#is',
                static function (array $linkMatch) use ($feedUrl): string {
                    $attrs = $linkMatch[1];
                    if (preg_match('/\brel\s*=\s*(["\'])(.*?)\1/i', $attrs, $relMatch) === 1
                        && !isAlternateLinkRel($relMatch[2])) {
                        return $linkMatch[0];
                    }

                    $updatedAttrs = (string) preg_replace_callback(
                        '/\bhref\s*=\s*(["\'])(.*?)\1/i',
                        static function (array $hrefMatch) use ($feedUrl): string {
                            $rawUrl = html_entity_decode($hrefMatch[2], ENT_XML1 | ENT_QUOTES, 'UTF-8');
                            $rewrittenUrl = rewriteArticleUrl($rawUrl, $feedUrl);
                            if ($rewrittenUrl === $rawUrl) {
                                return $hrefMatch[0];
                            }

                            return 'href=' . $hrefMatch[1]
                                . htmlspecialchars($rewrittenUrl, ENT_XML1 | ENT_QUOTES, 'UTF-8')
                                . $hrefMatch[1];
                        },
                        $attrs,
                        1
                    );

                    return '<link' . $updatedAttrs . '>';
                },
                $entryMatch[0]
            );
        },
        $xml
    );

    return $xml;
}

/**
 * Handles the incoming HTTP request.
 */
function handleRequest(): void
{
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (!in_array($method, ['GET', 'HEAD'], true)) {
        sendErrorResponse(405, 'Methode nicht erlaubt. Erlaubt sind nur GET und HEAD.', ['Allow: GET, HEAD']);
    }

    $feedUrl = resolveFeedUrl();
    if ($feedUrl === null) {
        sendErrorResponse(
            400,
            'Ungueltiger oder fehlender Parameter "feed". Beispiel: ?feed=https%3A%2F%2Fwww.diepresse.com%2Frss%2F'
        );
    }

    try {
        $feed = fetchFeed($feedUrl);
    } catch (RuntimeException $exception) {
        sendErrorResponse(502, 'Feed konnte nicht abgerufen werden: ' . $exception->getMessage());
    }

    $charset = detectCharset($feed['contentType'], $feed['body']);
    $mediaType = detectMediaType($feed['contentType']);
    $transformedFeed = transformFeedXml($feed['body'], $feedUrl, $charset);

    header('Content-Type: ' . $mediaType . '; charset=' . $charset);

    if ($method !== 'HEAD') {
        echo $transformedFeed;
    }
}

handleRequest();
