<?php
namespace verbb\vizy\legacy;

use verbb\vizy\Vizy;
use verbb\vizy\document\DeterministicUidFactory;
use verbb\vizy\document\VizyDocument;

use Craft;
use craft\elements\Asset;
use craft\errors\FieldNotFoundException;
use craft\fields\Json as JsonField;
use craft\helpers\Db;
use craft\validators\HandleValidator;

/**
 * Strictly converts Vizy 3 storage only after schema promotion is known.
 */
final class Vizy3DocumentAdapter
{
    // Constants
    // =========================================================================

    private const LEGACY_NODE_TYPES = [
        'list_item' => 'listItem',
    ];

    private const UNRESOLVED_BLOCK_TYPE = 'vizy3Block';

    private const UNRESOLVED_IMAGE_TYPE = 'vizy3Image';

    private const UNSUPPORTED_IFRAME_TYPE = 'vizy3Iframe';

    /**
     * Services that deliver a site's own files from a host it doesn't own, matched with their subdomains.
     */
    private const ASSET_CDN_HOSTS = [
        'amazonaws.com',
        'azureedge.net',
        'b-cdn.net',
        'blob.core.windows.net',
        'cdn.craft.cloud',
        'cloudfront.net',
        'cloudinary.com',
        'digitaloceanspaces.com',
        'imagekit.io',
        'imgix.net',
        'kxcdn.com',
        'r2.dev',
        'storage.googleapis.com',
        'svdcdn.com',
    ];


    // Properties
    // =========================================================================

    private string $_location = '';


    // Public Methods
    // =========================================================================

    /**
     * `$location` names the field value being converted (such as its field, element and site)
     * in warnings, so content written as a bare node list can be traced back to its owner.
     */
    public function convert(array $legacyNodes, array $schemaMap, ?string $location = null): array
    {
        if (!array_is_list($legacyNodes)) {
            throw new LegacyDocumentConversionException('Legacy Vizy content must be a bare root node list.');
        }

        $seenBlockUids = [];
        $content = [];

        // Documents reuses one adapter, so the location only lives for this conversion.
        $this->_location = $location !== null && $location !== '' ? " in {$location}" : '';

        try {
            foreach ($legacyNodes as $index => $node) {
                $content[] = $this->_convertNode($node, $schemaMap, $seenBlockUids, "content.{$index}", null);
            }
        } finally {
            $this->_location = '';
        }

        return [
            'type' => 'doc',
            'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
            'content' => $content,
        ];
    }


    // Private Methods
    // =========================================================================

    private function _convertNode(
        mixed $node,
        array $schemaMap,
        array &$seenBlockUids,
        string $path,
        ?string $parentType,
    ): array {
        // Root nodes stay strict; only malformed children are skipped by the caller.
        if (!$this->_isNode($node)) {
            throw new LegacyDocumentConversionException("Malformed legacy node at {$path}.");
        }

        if (
            in_array($parentType, ['bulletList', 'orderedList'], true)
            && isset(self::LEGACY_NODE_TYPES[$node['type']])
        ) {
            $node['type'] = self::LEGACY_NODE_TYPES[$node['type']];
        }

        if ($node['type'] === 'vizyBlock') {
            return $this->_convertBlock($node, $schemaMap, $seenBlockUids, $path);
        }

        if (isset($node['content'])) {
            // V3 array_filter() could leave numeric gaps, encoded as a JSON object.
            // Preserve iteration order, but do not reinterpret named object members.
            if (!is_array($node['content']) || array_filter(array_keys($node['content']), static fn($key) => !is_int($key) || $key < 0) !== []) {
                throw new LegacyDocumentConversionException("Malformed legacy child content at {$path}.");
            }

            $content = [];

            foreach ($node['content'] as $index => $child) {
                // Vizy 3's NodeCollection removed null children before normalizing.
                // Keep every real node and its original error path, then compact the list.
                if ($child === null) {
                    continue;
                }

                // The V3 base Node removed genuinely empty text, but retained spaces
                // between differently marked runs (and the meaningful string "0").
                if (is_array($child) && ($child['type'] ?? null) === 'text' && ($child['text'] ?? null) === '') {
                    continue;
                }

                // V3's NodeCollection skipped children without a usable type (with any
                // nested content), so they never rendered. Skip them the same way, but
                // log the path because the next save removes them from storage.
                if (!$this->_isNode($child)) {
                    Vizy::warning('Skipped malformed Vizy 3 node at {path}{location} ({shape}) while converting legacy content.', [
                        'path' => "{$path}.content.{$index}",
                        'location' => $this->_location,
                        'shape' => is_array($child) ? 'keys: ' . (implode(', ', array_keys($child)) ?: 'none') : get_debug_type($child),
                    ]);

                    continue;
                }

                $content[] = $this->_convertNode(
                    $child,
                    $schemaMap,
                    $seenBlockUids,
                    "{$path}.content.{$index}",
                    $node['type'],
                );
            }

            $node['content'] = $content;
        }

        if (isset($node['marks'])) {
            if (!is_array($node['marks']) || !array_is_list($node['marks'])) {
                throw new LegacyDocumentConversionException("Malformed legacy marks at {$path}.");
            }

            foreach ($node['marks'] as $index => $mark) {
                if (!is_array($mark)) {
                    throw new LegacyDocumentConversionException("Malformed legacy mark at {$path}.marks.{$index}.");
                }

                $node['marks'][$index] = $this->_convertMark($mark, "{$path}.marks.{$index}");
            }
        }

        if ($node['type'] === 'image') {
            return $this->_convertImage($node, $path);
        }

        if ($node['type'] === 'iframe') {
            return $this->_convertIframe($node, $path);
        }

        return $this->_sanitizeProseNode($node);
    }

    private function _isNode(mixed $node): bool
    {
        return is_array($node) && is_string($node['type'] ?? null) && $node['type'] !== '';
    }

    /**
     * Vizy 3 TipTap often stamps empty `text` onto non-text nodes (esp. listItem) and stores
     * list items as bare inline text. Vizy 4 opaque transport + TipTap listItem schema reject both.
     */
    private function _sanitizeProseNode(array $node): array
    {
        if (($node['type'] ?? null) !== 'text' && array_key_exists('text', $node)) {
            unset($node['text']);
        }

        // Vizy 3 restored a paragraph after filtering empty table cells/headers.
        // TipTap requires block+ content here, including when the saved cell was [null].
        // Blockquotes and lists share the same block+ / listItem+ requirement, and
        // can end up empty once null or malformed children have been skipped.
        if (in_array($node['type'] ?? null, ['tableCell', 'tableHeader', 'blockquote'], true) && ($node['content'] ?? []) === []) {
            $node['content'] = [['type' => 'paragraph']];
        }

        if (in_array($node['type'] ?? null, ['bulletList', 'orderedList'], true) && ($node['content'] ?? []) === []) {
            $node['content'] = [['type' => 'listItem', 'content' => [['type' => 'paragraph']]]];
        }

        if (($node['type'] ?? null) !== 'listItem') {
            return $node;
        }

        $content = $node['content'] ?? [];

        if (!is_array($content) || $content === []) {
            $node['content'] = [['type' => 'paragraph']];

            return $node;
        }

        $firstType = is_array($content[0] ?? null) ? ($content[0]['type'] ?? null) : null;

        if ($firstType !== 'paragraph') {
            // V3 frontend serialization could flatten the leading paragraph beside
            // a nested list. Wrap only inline runs, never block nodes inside a paragraph.
            $shaped = [];
            $inline = [];

            foreach ($content as $child) {
                if (in_array($child['type'] ?? null, ['text', 'hardBreak'], true)) {
                    $inline[] = $child;

                    continue;
                }

                if ($inline !== []) {
                    $shaped[] = ['type' => 'paragraph', 'content' => $inline];
                    $inline = [];
                }

                $shaped[] = $child;
            }

            if ($inline !== []) {
                $shaped[] = ['type' => 'paragraph', 'content' => $inline];
            }

            if (($shaped[0]['type'] ?? null) !== 'paragraph') {
                array_unshift($shaped, ['type' => 'paragraph']);
            }

            $node['content'] = $shaped;
        }

        return $node;
    }

    /**
     * Vizy 3 TipTap links used href/target; Vizy 4 stores semantic Craft Link attrs.
     */
    private function _convertMark(array $mark, string $path): array
    {
        if (($mark['type'] ?? null) !== 'link') {
            return $mark;
        }

        $attrs = is_array($mark['attrs'] ?? null) ? $mark['attrs'] : [];

        // Already canonical (no href, has type).
        if (isset($attrs['type']) && !array_key_exists('href', $attrs)) {
            return $mark;
        }

        $href = $attrs['href'] ?? $attrs['url'] ?? '';

        if (!is_string($href)) {
            throw new LegacyDocumentConversionException("Legacy link at {$path} has a non-string href.");
        }

        $linkType = 'url';
        $value = $href;

        if (str_starts_with($href, 'mailto:')) {
            $linkType = 'email';
            $value = substr($href, strlen('mailto:'));
        } elseif (str_starts_with($href, 'tel:')) {
            $linkType = 'tel';
            $value = substr($href, strlen('tel:'));
        } elseif (str_starts_with($href, 'sms:')) {
            $linkType = 'sms';
            $value = substr($href, strlen('sms:'));
        }

        $newWindow = ($attrs['target'] ?? null) === '_blank'
            || ($attrs['newWindow'] ?? false) === true;

        $mark['attrs'] = [
            'type' => $linkType,
            'value' => $value,
            'siteMode' => 'current',
            'newWindow' => $newWindow,
        ];

        // These were authored attributes in V3's Link extension, not derived URLs.
        foreach (['class', 'title'] as $name) {
            if (is_string($attrs[$name] ?? null)) {
                $mark['attrs'][$name] = $attrs[$name];
            }
        }

        return $mark;
    }

    /**
     * Vizy 3 images stored src (often `#asset:{id}:…`); Vizy 4 requires assetUid.
     */
    private function _convertImage(array $node, string $path): array
    {
        $attrs = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];

        if (isset($attrs['assetUid']) && !isset($attrs['src'])) {
            return $node;
        }

        $src = is_string($attrs['src'] ?? null) ? $attrs['src'] : '';
        $assetUid = null;
        $assetId = null;
        $siteUid = null;
        $referenceTransform = '';

        // Match the reference spellings accepted by V3's Nodes::parseRefTags().
        if (preg_match('/(?:#|%23|\{)asset:(\d+)(?:@(\d+))?(?=[:}|]|$)(?::(?:transform:)?(' . HandleValidator::$handlePattern . '))?/', $src, $m)) {
            $assetId = (int)$m[1];
            $referenceTransform = isset($m[3]) && $m[3] !== 'url' ? $m[3] : '';

            if (!empty($m[2])) {
                $siteUid = Craft::$app->getSites()->getSiteById((int)$m[2])?->uid;

                if ($siteUid === null) {
                    throw new LegacyDocumentConversionException("Legacy image at {$path} references an unknown site.");
                }
            }
        } elseif (isset($attrs['id']) && is_numeric($attrs['id'])) {
            $assetId = (int)$attrs['id'];
        } elseif ($src !== '') {
            $assetId = $this->_assetIdFromUrl($src);
        }

        if ($assetId) {
            $uid = \craft\helpers\Db::uidById(\craft\db\Table::ELEMENTS, $assetId);

            if (is_string($uid) && $uid !== '') {
                $assetUid = $uid;
            }
        }

        if ($assetUid === null) {
            // Vizy 4 images must reference an Asset, but V3 still rendered this src. Keep the
            // original node under a type V4 doesn't register, so it's preserved as unknown
            // content (an editor placeholder, nothing on the front end) rather than lost.
            Vizy::warning('Preserved Vizy 3 image at {path}{location} as unsupported content, because no Asset matches its src “{src}”.', [
                'path' => $path,
                'location' => $this->_location,
                'src' => $src,
            ]);

            $node['type'] = self::UNRESOLVED_IMAGE_TYPE;

            return $this->_sanitizeProseNode($node);
        }

        $node['attrs'] = [
            'assetUid' => $assetUid,
            'siteMode' => $siteUid !== null ? 'fixed' : 'current',
            'altMode' => isset($attrs['alt']) && is_string($attrs['alt']) && $attrs['alt'] !== '' ? 'custom' : 'asset',
            'alt' => is_string($attrs['alt'] ?? null) ? $attrs['alt'] : '',
            'title' => is_string($attrs['title'] ?? null) ? $attrs['title'] : '',
            'size' => 'default',
            'transform' => is_string($attrs['transform'] ?? null) && $attrs['transform'] !== '' ? $attrs['transform'] : $referenceTransform,
        ];

        if ($siteUid !== null) {
            $node['attrs']['siteUid'] = $siteUid;
        }

        // V3 stores the image's enclosing link separately from ordinary text marks.
        if (is_string($attrs['url'] ?? null) && $attrs['url'] !== '') {
            $link = $this->_convertMark(['type' => 'link', 'attrs' => [
                'href' => $attrs['url'],
                'target' => $attrs['target'] ?? null,
            ]], $path . '.link')['attrs'];

            if (is_string($attrs['linkClass'] ?? null) && $attrs['linkClass'] !== '') {
                $link['class'] = $attrs['linkClass'];
            }

            $node['attrs']['link'] = $link;
        }

        return $node;
    }

    /**
     * Vizy 3 stored iframe URLs as typed, and browsers load them with surrounding whitespace or
     * without a protocol (`//player.vimeo.com/…`). Vizy 4 requires an http(s) URL, so those are
     * normalised, and any other URL is kept as unsupported content rather than failing the field.
     */
    private function _convertIframe(array $node, string $path): array
    {
        // An iframe with no or null attrs has no URL, so it's kept as unsupported content below.
        // Attrs that are another non-object are left for the canonical validator to report.
        if (isset($node['attrs']) && !is_array($node['attrs'])) {
            return $this->_sanitizeProseNode($node);
        }

        // Read the URL from the same attribute the canonical validator checks.
        $key = isset($node['attrs']['url']) ? 'url' : 'src';
        $url = $node['attrs'][$key] ?? null;
        $url = is_string($url) ? trim($url) : '';

        if (str_starts_with($url, '//')) {
            $url = 'https:' . $url;
        }

        if (!preg_match('#^https?://#i', $url)) {
            Vizy::warning('Preserved Vizy 3 iframe at {path}{location} as unsupported content, because its URL “{url}” isn’t an http(s) URL.', [
                'path' => $path,
                'location' => $this->_location,
                'url' => is_string($node['attrs'][$key] ?? null) ? $node['attrs'][$key] : '',
            ]);

            // Like an unmatched image, this keeps the original node under a type Vizy 4 doesn't
            // register, so it shows as a placeholder in the editor and renders nothing.
            $node['type'] = self::UNSUPPORTED_IFRAME_TYPE;

            return $this->_sanitizeProseNode($node);
        }

        $node['attrs'][$key] = $url;

        return $this->_sanitizeProseNode($node);
    }

    /**
     * V3 accepted pasted `<img>` HTML, so markup copied from a rendered page could store a
     * bare Asset URL (often a CDN transform URL) with no reference or ID. Match the URL path
     * against Asset paths, and only accept a single unambiguous match. An image on another website
     * can share its file name with an Asset, so the URL also has to be one the Asset could have had.
     */
    private function _assetIdFromUrl(string $src): ?int
    {
        $path = parse_url($src, PHP_URL_PATH);

        if (!is_string($path) || $path === '') {
            return null;
        }

        $path = rawurldecode($path);
        $filename = basename($path);

        if ($filename === '') {
            return null;
        }

        $matches = [];

        $assets = Asset::find()
            ->filename(Db::escapeParam($filename))
            ->site('*')
            ->unique()
            ->status(null)
            ->all();

        foreach ($assets as $asset) {
            if (str_ends_with($path, '/' . $asset->getPath())) {
                $matches[] = $asset;
            }
        }

        if (count($matches) !== 1 || !$this->_isOwnAssetUrl($src, $path, $matches[0])) {
            return null;
        }

        return $matches[0]->id;
    }

    private function _isOwnAssetUrl(string $src, string $path, Asset $asset): bool
    {
        $host = $this->_urlHost($src);

        // Root-relative and relative URLs are on this website.
        if ($host === null) {
            return true;
        }

        foreach (self::ASSET_CDN_HOSTS as $cdn) {
            if ($host === $cdn || str_ends_with($host, ".{$cdn}")) {
                return true;
            }
        }

        $rootUrls = [
            ...array_map(static fn($site) => $site->getBaseUrl(), Craft::$app->getSites()->getAllSites()),
            ...array_map(static fn($fs) => $fs->getRootUrl(), Craft::$app->getFs()->getAllFilesystems()),
        ];

        foreach ($rootUrls as $rootUrl) {
            if (is_string($rootUrl) && $this->_urlHost($rootUrl) === $host) {
                return true;
            }
        }

        // The website may have had another domain when the image was pasted, or have another one in this
        // environment. Its files keep the same path, which has to include a folder to mean anything.
        $rootPath = parse_url((string)$asset->getVolume()->getRootUrl(), PHP_URL_PATH);
        $assetPath = '/' . ltrim((is_string($rootPath) ? rawurldecode($rootPath) : '') . $asset->getPath(), '/');

        return $path === $assetPath && substr_count($path, '/') > 1;
    }

    private function _urlHost(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? preg_replace('/^www\./', '', strtolower($host)) : null;
    }

    private function _convertBlock(array $node, array $schemaMap, array &$seenBlockUids, string $path): array
    {
        $attrs = $node['attrs'] ?? [];
        $values = $attrs['values'] ?? [];
        $blockUid = $attrs['id'] ?? null;
        $legacyTypeId = $values['type'] ?? null;

        // A Vizy 4 Block in a bare node list has no Vizy 3 ID, so this also refuses those.
        if (!is_string($blockUid) || $blockUid === '') {
            throw new LegacyDocumentConversionException("Legacy Block at {$path} has a missing instance ID.");
        }

        if (!is_string($legacyTypeId) || !isset($schemaMap[$legacyTypeId])) {
            return $this->_preserveBlock($node, $path, 'its Block Type “' . (is_scalar($legacyTypeId) ? $legacyTypeId : '') . '” was removed before the upgrade');
        }

        $mapping = $schemaMap[$legacyTypeId];

        if (!is_string($mapping['blockTypeUid'] ?? null) || $mapping['blockTypeUid'] === '') {
            throw new LegacyDocumentConversionException("Block Type mapping '{$legacyTypeId}' is incomplete.");
        }

        // Live Vizy 3 stores the anchor beside `values.type`. Older top-level /
        // values.content forms are accepted into canonical attrs.matrixAnchorUid.
        $matrixAnchorUid = $values['matrixAnchorUid']
            ?? $values['content']['matrixAnchorUid']
            ?? $attrs['matrixAnchorUid']
            ?? null;

        if ($matrixAnchorUid !== null && (!is_string($matrixAnchorUid) || $matrixAnchorUid === '')) {
            throw new LegacyDocumentConversionException("Malformed MatrixAnchor identity at {$path}.");
        }

        // Vizy 3 could store a pasted Block under the ID of the Block it was copied from.
        if (isset($seenBlockUids[$blockUid])) {
            // Both Blocks showed the same Matrix rows, which only the first can own.
            if ($matrixAnchorUid !== null) {
                return $this->_preserveBlock($node, $path, "it shares its ID “{$blockUid}” and Matrix rows with an earlier block");
            }

            // Content is converted on every read until it's saved, so the new ID has to be the same each time.
            $blockUid = (new DeterministicUidFactory("vizy3-duplicate-block:{$blockUid}"))->uid((string)$seenBlockUids[$blockUid]++);
        } else {
            $seenBlockUids[$blockUid] = 1;
        }

        $legacyFields = $values['content']['fields'] ?? [];

        if (!is_array($legacyFields)) {
            throw new LegacyDocumentConversionException("Legacy Block fields at {$path} are malformed.");
        }

        $fieldSlots = [];
        $unmatched = [];
        $jsonFields = $this->_jsonFields($mapping['blockTypeUid']);

        foreach ($legacyFields as $legacyPlacement => $value) {
            $canonicalPlacement = $mapping['placementUids'][$legacyPlacement] ?? null;

            // Vizy 3 ignored values for fields that were no longer in the Block Type. Keep them under their own
            // key, as Vizy 4 does when a field is removed, so the Block still works and nothing is discarded.
            if (!is_string($canonicalPlacement) || $canonicalPlacement === '') {
                if (is_string($legacyPlacement) && $legacyPlacement !== '' && $value !== null && $value !== '' && $value !== []) {
                    $unmatched[$legacyPlacement] = $value;
                    Vizy::warning('Kept the value of Vizy 3 block field “{key}” at {path}{location} without a field, because its Block Type “{type}” had no such field when it was upgraded.', [
                        'key' => $legacyPlacement,
                        'path' => $path,
                        'location' => $this->_location,
                        'type' => $legacyTypeId,
                    ]);
                }

                continue;
            }

            if (array_key_exists($canonicalPlacement, $fieldSlots)) {
                throw new LegacyDocumentConversionException(
                    "Multiple legacy placement keys claim canonical placement '{$canonicalPlacement}' on legacy Block Type '{$legacyTypeId}'."
                );
            }

            // Vizy 3 stored a JSON field's text, but Vizy 4 stores its decoded value, as
            // Craft does. Decode it the way Craft reads a submitted JSON field, which keeps
            // invalid text as Craft's error value.
            if (isset($jsonFields[$canonicalPlacement]) && is_string($value) && $value !== '') {
                $jsonField = $jsonFields[$canonicalPlacement];
                $value = $jsonField->serializeValue($jsonField->normalizeValueFromRequest($value, null), null);
            }

            // Nested Vizy bare lists / JSON strings pass through for runtime convert via the
            // nested field's Documents::normalizeValue + provenance (no bulk entry rewrite).
            // Matrix blobs are omitted from fieldSlots once an anchor exists (Entries live
            // on MatrixAnchor); stale JSON Matrix content may still appear here and is
            // stripped on serialize after saveMatrixField.
            $fieldSlots[$canonicalPlacement] = $value;
        }

        $converted = [
            'type' => 'vizyBlock',
            'attrs' => [
                'blockUid' => $blockUid,
                'blockTypeUid' => $mapping['blockTypeUid'],
                'enabled' => is_bool($attrs['enabled'] ?? null) ? $attrs['enabled'] : true,
                'fieldSlots' => $fieldSlots + $unmatched,
            ],
        ];

        if (is_string($matrixAnchorUid)) {
            $converted['attrs']['matrixAnchorUid'] = $matrixAnchorUid;
        }

        // Vizy 3 Blocks had no nested TipTap children under vizyBlock. Nested
        // payloads live in fieldSlots and convert at runtime via Hosted normalize.
        if (!empty($node['content'])) {
            throw new LegacyDocumentConversionException("Nested legacy Block content at {$path} requires a focused migration mapping.");
        }

        return $converted;
    }

    /**
     * Keep a Block that can't be converted under a type Vizy 4 doesn't register, like an unmatched image,
     * so it shows as a placeholder in the editor and renders nothing.
     */
    private function _preserveBlock(array $node, string $path, string $reason): array
    {
        Vizy::warning('Preserved Vizy 3 block at {path}{location} as unsupported content, because {reason}.', [
            'path' => $path,
            'location' => $this->_location,
            'reason' => $reason,
        ]);

        $node['type'] = self::UNRESOLVED_BLOCK_TYPE;

        return $this->_sanitizeProseNode($node);
    }

    /**
     * The JSON fields in a Block Type's field layout, keyed by placement UID.
     */
    private function _jsonFields(string $blockTypeUid): array
    {
        $fields = [];
        $layout = Vizy::$plugin->getBlockTypes()->getBlockTypeByUid($blockTypeUid)?->getFieldLayout();

        foreach ($layout?->getCustomFieldElements() ?? [] as $placement) {
            try {
                $field = $placement->getField();
            } catch (FieldNotFoundException) {
                continue;
            }

            if ($field instanceof JsonField) {
                $fields[$placement->uid] = $field;
            }
        }

        return $fields;
    }
}
