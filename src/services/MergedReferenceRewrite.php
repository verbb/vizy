<?php
namespace verbb\vizy\services;

use verbb\vizy\content\RawJson;

use JsonException;
use stdClass;

/**
 * Rewrites one element's stored content so Vizy images, links and Block relation fields refer to the element that
 * prevailed in a merge, wherever a Vizy document is stored in it, including inside Blocks and JSON-encoded strings.
 *
 * @internal
 */
final class MergedReferenceRewrite
{
    /** Deepest nesting walked, as for `json_decode()`. */
    private const MAX_DEPTH = 512;

    /**
     * @param array<string, true> $relationPlacementUids
     * @param array<string, array<string, true>> $legacyRelationKeys Relation field keys by Vizy 3 Block Type.
     * @param array<string, true>|null $refHandles Element types' reference tag handles, lowercased. Null accepts any.
     */
    public function __construct(
        public readonly int $mergedId,
        public readonly int $prevailingId,
        public readonly string $mergedUid,
        public readonly string $prevailingUid,
        private readonly array $relationPlacementUids,
        private readonly array $legacyRelationKeys = [],
        private readonly ?array $refHandles = null,
    ) {
    }

    /** The rewritten content, or null when nothing in it refers to the merged element. */
    public function apply(array $content): ?array
    {
        return $this->_walk($content, 0) ? $content : null;
    }

    private function _walk(mixed &$value, int $depth): bool
    {
        if ($depth > self::MAX_DEPTH) {
            return false;
        }

        if (is_string($value)) {
            return $this->_walkEncoded($value, $depth);
        }

        if ($value instanceof stdClass) {
            $members = (array)$value;

            if (!$this->_walk($members, $depth)) {
                return false;
            }

            $value = (object)$members;

            return true;
        }

        if (!is_array($value)) {
            return false;
        }

        $changed = false;
        $type = $value['type'] ?? null;
        $attrs = $value['attrs'] ?? null;

        if (is_array($attrs)) {
            if ($type === 'image') {
                $changed = $this->_rewriteImage($value['attrs']);
            } elseif ($type === 'link') {
                $changed = $this->_rewriteLink($value['attrs']);
            } elseif ($type === 'vizyBlock') {
                $changed = $this->_rewriteSlots($value['attrs']);
                $changed = $this->_rewriteLegacyFields($value['attrs']) || $changed;
            }
        }

        foreach ($value as &$child) {
            if (is_array($child) || is_string($child) || $child instanceof stdClass) {
                $changed = $this->_walk($child, $depth + 1) || $changed;
            }
        }

        unset($child);

        return $changed;
    }

    private function _rewriteImage(array &$attrs): bool
    {
        $changed = false;

        if (($attrs['assetUid'] ?? null) === $this->mergedUid) {
            $attrs['assetUid'] = $this->prevailingUid;
            $changed = true;
        }

        // Vizy 3 images name their asset and link in reference tags.
        $changed = $this->_rewriteRefTagsIn($attrs, ['src', 'url']) || $changed;

        // An image's own link.
        if (is_array($attrs['link'] ?? null) && $this->_rewriteLink($attrs['link'])) {
            $changed = true;
        }

        // A Vizy 3 image not yet saved since the upgrade can name its asset by ID.
        if (!isset($attrs['assetUid']) && isset($attrs['id']) && $this->_isId($attrs['id'], $this->mergedId)) {
            $attrs['id'] = is_string($attrs['id']) ? (string)$this->prevailingId : $this->prevailingId;
            $changed = true;
        }

        return $changed;
    }

    private function _rewriteLink(array &$attrs): bool
    {
        if (($attrs['targetUid'] ?? null) === $this->mergedUid) {
            $attrs['targetUid'] = $this->prevailingUid;

            return true;
        }

        // Vizy 3 links, and links upgraded from them, can hold reference tags such as `#entry:12:url`.
        return $this->_rewriteRefTagsIn($attrs, ['href', 'url', 'value']);
    }

    /**
     * Rewrites reference tags to the merged element, such as `#asset:12:url` or `{entry:12@2:url}`, in the named
     * attributes. Element IDs are unique across element types, so any element type's handle can name it.
     */
    private function _rewriteRefTagsIn(array &$attrs, array $names): bool
    {
        $changed = false;
        $pattern = '/((?:#|%23|\\{)([A-Za-z][\\w\\\\]*):)' . $this->mergedId . '(?=[:@}|]|$)/';
        // Leave fragments such as `#section:12` that aren't reference tags.
        $replace = fn(array $m): string => $this->refHandles === null || isset($this->refHandles[strtolower($m[2])]) ? $m[1] . $this->prevailingId : $m[0];

        foreach ($names as $name) {
            if (!is_string($attrs[$name] ?? null) || !str_contains($attrs[$name], (string)$this->mergedId)) {
                continue;
            }

            $rewritten = preg_replace_callback($pattern, $replace, $attrs[$name]);

            if (is_string($rewritten) && $rewritten !== $attrs[$name]) {
                $attrs[$name] = $rewritten;
                $changed = true;
            }
        }

        return $changed;
    }

    /** Rewrites relation field values in a Vizy 3 Block not yet saved since the upgrade. */
    private function _rewriteLegacyFields(array &$attrs): bool
    {
        $legacyTypeId = $attrs['values']['type'] ?? null;
        $fields = $attrs['values']['content']['fields'] ?? null;
        $keys = is_string($legacyTypeId) ? $this->legacyRelationKeys[$legacyTypeId] ?? [] : [];

        if ($keys === [] || !is_array($fields)) {
            return false;
        }

        $changed = false;

        foreach ($fields as $key => $ids) {
            if (isset($keys[(string)$key]) && is_array($ids) && array_is_list($ids) && ($rewritten = $this->_rewriteIds($ids)) !== null) {
                $attrs['values']['content']['fields'][$key] = $rewritten;
                $changed = true;
            }
        }

        return $changed;
    }

    /**
     * A list of element IDs pointed at the prevailing element, or null when the merged one isn't in it.
     */
    private function _rewriteIds(array $ids): ?array
    {
        if (array_filter($ids, fn(mixed $id): bool => $this->_isId($id, $this->mergedId)) === []) {
            return null;
        }

        // As Craft does for relation fields, drop the merged element if the prevailing one is already selected.
        return array_filter($ids, fn(mixed $id): bool => $this->_isId($id, $this->prevailingId)) !== []
            ? array_values(array_filter($ids, fn(mixed $id): bool => !$this->_isId($id, $this->mergedId)))
            : array_map(fn(mixed $id): mixed => $this->_isId($id, $this->mergedId) ? (is_string($id) ? (string)$this->prevailingId : $this->prevailingId) : $id, $ids);
    }

    /** Rewrites a Block's relation field values, which hold element IDs. */
    private function _rewriteSlots(array &$attrs): bool
    {
        $slots = $attrs['fieldSlots'] ?? null;
        $object = $slots instanceof stdClass;
        $slots = $object ? (array)$slots : $slots;

        if (!is_array($slots)) {
            return false;
        }

        $changed = false;

        foreach ($slots as $placementUid => $ids) {
            if (!isset($this->relationPlacementUids[$placementUid]) || !is_array($ids) || !array_is_list($ids)) {
                continue;
            }

            $rewritten = $this->_rewriteIds($ids);

            if ($rewritten === null) {
                continue;
            }

            $slots[$placementUid] = $rewritten;
            $changed = true;
        }

        if ($changed) {
            $attrs['fieldSlots'] = $object ? (object)$slots : $slots;
        }

        return $changed;
    }

    private function _isId(mixed $value, int $id): bool
    {
        return (is_int($value) && $value === $id) || (is_string($value) && $value === (string)$id);
    }

    /** Rewrites a Vizy document stored as a JSON string, as some containers do. */
    private function _walkEncoded(string &$value, int $depth): bool
    {
        $trimmed = ltrim($value);

        if ($trimmed === '' || ($trimmed[0] !== '{' && $trimmed[0] !== '[')) {
            return false;
        }

        if (!str_contains($value, $this->mergedUid) && !str_contains($value, (string)$this->mergedId)) {
            return false;
        }

        try {
            $decoded = RawJson::decode($value);
        } catch (JsonException) {
            return false;
        }

        if (!is_array($decoded) || !$this->_walk($decoded, $depth + 1)) {
            return false;
        }

        $value = RawJson::encode(RawJson::preserve($value, $decoded));

        return true;
    }
}
