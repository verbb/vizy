<?php
namespace verbb\vizy\helpers;

/**
 * Build trusted Media Embed markup from a source URL (YouTube / Vimeo).
 *
 * Mirrors the client `media-providers.ts` helpers so CP preview and front
 * render stay aligned without storing arbitrary oEmbed HTML for new inserts.
 */
final class MediaEmbedHtml
{
    // Static Methods
    // =========================================================================

    public static function resolve(string $rawUrl): ?array
    {
        $url = self::normalizeHttpsUrl($rawUrl);

        if ($url === null) {
            return null;
        }

        if (preg_match('#(?:youtube\.com/(?:watch\?v=|embed/|shorts/)|youtu\.be/)([A-Za-z0-9_-]{6,})#i', $url, $m)) {
            $id = $m[1];

            return [
                'provider' => 'youtube',
                'resourceId' => $id,
                'html' => self::_iframeHtml(
                    'https://www.youtube.com/embed/' . rawurlencode($id) . self::_youtubeQuery($url),
                    'YouTube video',
                ),
            ];
        }

        if (preg_match('#(?:vimeo\.com/(?:video/)?)(\d+)(?:/([0-9a-f]{6,32})(?![0-9a-z]))?#i', $url, $m)) {
            $id = $m[1];

            // Unlisted videos need their privacy hash, from the `/{id}/{hash}` share URL or `?h=`.
            $queryHash = self::_queryParams($url)['h'] ?? null;
            $hash = ($m[2] ?? '') !== ''
                ? $m[2]
                : (is_string($queryHash) && preg_match(self::VIMEO_HASH_PATTERN, $queryHash) === 1 ? $queryHash : null);

            return [
                'provider' => 'vimeo',
                'resourceId' => $id,
                'html' => self::_iframeHtml(
                    'https://player.vimeo.com/video/' . rawurlencode($id) . ($hash !== null ? '?h=' . $hash : ''),
                    'Vimeo video',
                ),
            ];
        }

        return [
            'provider' => 'unknown',
            'resourceId' => null,
            'html' => null,
        ];
    }

    public static function normalizeHttpsUrl(string $raw): ?string
    {
        $trimmed = trim($raw);

        if ($trimmed === '') {
            return null;
        }

        if (!preg_match('#^https?://#i', $trimmed)) {
            $trimmed = 'https://' . $trimmed;
        }

        $parts = parse_url($trimmed);

        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }

        if (!in_array(strtolower((string)$parts['scheme']), ['http', 'https'], true)) {
            return null;
        }

        $parts['scheme'] = 'https';

        return self::_buildUrl($parts);
    }

    /**
     * Keep a YouTube start time (`start`, or the watch URL's `t` such as `1m30s`) and playlist.
     */
    private static function _youtubeQuery(string $url): string
    {
        $params = self::_queryParams($url);
        $start = $params['start'] ?? null;
        $time = is_string($start) && preg_match('/^\d{1,6}$/', $start) === 1 ? $start : ($params['t'] ?? null);
        $seconds = 0;

        if (is_string($time) && preg_match(self::YOUTUBE_TIME_PATTERN, $time, $m) === 1) {
            $seconds = (int)($m[1] ?? 0) * 3600 + (int)($m[2] ?? 0) * 60 + (int)($m[3] ?? 0);
        }

        $list = $params['list'] ?? null;
        $query = array_filter([
            'start' => $seconds > 0 ? $seconds : null,
            'list' => is_string($list) && preg_match(self::YOUTUBE_LIST_PATTERN, $list) === 1 ? $list : null,
        ], static fn(mixed $value): bool => $value !== null);

        return $query !== [] ? '?' . http_build_query($query) : '';
    }

    private static function _queryParams(string $url): array
    {
        $params = [];
        parse_str((string)parse_url($url, PHP_URL_QUERY), $params);

        return $params;
    }

    private static function _iframeHtml(string $src, string $title): string
    {
        $src = htmlspecialchars($src, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $title = htmlspecialchars($title, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return '<div class="vizy-media-embed__frame" style="position:relative;padding-bottom:56.25%;height:0;overflow:hidden;">'
            . '<iframe src="' . $src . '" title="' . $title . '" '
            . 'style="position:absolute;inset:0;width:100%;height:100%;border:0;" '
            . 'allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share" '
            . 'allowfullscreen loading="lazy" referrerpolicy="strict-origin-when-cross-origin"></iframe>'
            . '</div>';
    }

    private static function _buildUrl(array $parts): string
    {
        $url = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '');

        if (!empty($parts['port'])) {
            $url .= ':' . $parts['port'];
        }

        $url .= $parts['path'] ?? '';

        if (!empty($parts['query'])) {
            $url .= '?' . $parts['query'];
        }

        if (!empty($parts['fragment'])) {
            $url .= '#' . $parts['fragment'];
        }

        return $url;
    }


    // Constants
    // =========================================================================

    // Player parameters copied from the source URL, each validated as a plain token so the
    // rebuilt player stays on the trusted host. Mirrors `media-providers.ts`.
    private const VIMEO_HASH_PATTERN = '/^[0-9a-f]{6,32}$/i';
    private const YOUTUBE_LIST_PATTERN = '/^[A-Za-z0-9_-]{2,64}$/';
    private const YOUTUBE_TIME_PATTERN = '/^(?:(\d{1,6})h)?(?:(\d{1,6})m)?(?:(\d{1,6})s?)?$/i';
}
