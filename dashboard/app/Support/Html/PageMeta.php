<?php

declare(strict_types=1);

namespace App\Support\Html;

use Dom\Element;
use Dom\HTMLDocument;
use Throwable;

/**
 * A page's title and share image (`og:image`, then `twitter:image`) for
 * site previews (D166), as plain text and an absolute https URL. Parsed
 * with the HTML5 parser; nothing in the page is executed or fetched.
 */
final readonly class PageMeta
{
    private const int MAX_TITLE = 200;

    public function __construct(
        public ?string $title,
        public ?string $image,
    ) {}

    public static function parse(string $html, string $pageUrl): self
    {
        try {
            $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        } catch (Throwable) {
            return new self(null, null);
        }

        $title = null;
        $image = null;
        $ogTitle = null;

        foreach ($document->querySelectorAll('meta[content]') as $index => $meta) {
            if ($index > 300) {
                break;
            }

            $key = strtolower(trim($meta->getAttribute('property') ?? $meta->getAttribute('name') ?? ''));
            $content = trim($meta->getAttribute('content') ?? '');

            if ($content === '') {
                continue;
            }

            if ($image === null && in_array($key, ['og:image', 'og:image:secure_url', 'og:image:url', 'twitter:image'], true)) {
                $url = Urls::resolve($pageUrl, $content);
                $image = $url !== null && str_starts_with($url, 'https://') ? $url : null;
            } elseif ($ogTitle === null && $key === 'og:title') {
                $ogTitle = $content;
            }
        }

        $element = $document->querySelector('title');

        if ($element instanceof Element) {
            $title = $element->textContent;
        }

        return new self(self::text($title) ?? self::text($ogTitle), $image);
    }

    private static function text(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        $text = trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $text));

        return $text === '' ? null : mb_substr($text, 0, self::MAX_TITLE);
    }
}
