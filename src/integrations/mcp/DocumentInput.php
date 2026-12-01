<?php
namespace verbb\vizy\integrations\mcp;

use verbb\vizy\Vizy;
use verbb\vizy\fields\VizyField;
use verbb\vizy\models\BlockType;

use craft\errors\FieldNotFoundException;
use craft\fields\Matrix;

use Mcp\Exception\ToolCallException;

/**
 * Turns a Vizy document sent to Craft's MCP tools into the stored form (Craft 5.12+).
 *
 * A client can send a document back as `DocumentOutput` returned it. Blocks may give their
 * values in `fields`, keyed by field handle, which become `attrs.fieldSlots` keyed by
 * placement UID, and the read-only `blockType` and link `href`/`elementId` are dropped.
 * Blocks already keyed by placement UID are left as they are. Only MCP writes come through
 * here, so the stored document format doesn't change.
 *
 * @internal
 */
final class DocumentInput
{
    // Static Methods
    // =========================================================================

    public static function translate(array $document, VizyField $field): array
    {
        if (is_array($document['content'] ?? null)) {
            $document['content'] = self::_nodes($document['content'], $field);
        }

        return $document;
    }

    /**
     * The fields of a Block Type that a document can set, keyed by placement UID. Matrix
     * rows inside Blocks are stored separately, so they can't be set through a document.
     */
    public static function settablePlacements(BlockType $blockType): array
    {
        $placements = [];

        foreach ($blockType->getFieldLayout()?->getCustomFieldElements() ?? [] as $placement) {
            try {
                $field = $placement->getField();
            } catch (FieldNotFoundException) {
                continue;
            }

            if ($placement->uid && !$field instanceof Matrix && Vizy::$plugin->getFieldLifecycle()->canSerialize($field)) {
                $placements[$placement->uid] = $field;
            }
        }

        return $placements;
    }

    /**
     * Settable placement UIDs keyed by handle, or `null` for a handle more than one placement uses.
     */
    public static function handles(BlockType $blockType): array
    {
        $handles = [];

        foreach (self::settablePlacements($blockType) as $uid => $field) {
            $handles[$field->handle] = array_key_exists($field->handle, $handles) ? null : $uid;
        }

        return $handles;
    }

    /**
     * Handles of a Block Type's fields that are read but can't be set, such as Matrix fields.
     */
    public static function readOnlyHandles(BlockType $blockType): array
    {
        $settable = self::settablePlacements($blockType);
        $handles = [];

        foreach ($blockType->getFieldLayout()?->getCustomFieldElements() ?? [] as $placement) {
            try {
                $field = $placement->getField();
            } catch (FieldNotFoundException) {
                continue;
            }

            if (!isset($settable[$placement->uid])) {
                $handles[] = $field->handle;
            }
        }

        return $handles;
    }

    private static function _nodes(array $nodes, VizyField $field): array
    {
        foreach ($nodes as $index => $node) {
            if (!is_array($node)) {
                continue;
            }

            if (($node['type'] ?? null) === 'vizyBlock') {
                $nodes[$index] = self::_block($node, $field);

                continue;
            }

            if (is_array($node['marks'] ?? null)) {
                foreach ($node['marks'] as $markIndex => $mark) {
                    if (is_array($mark)) {
                        unset($nodes[$index]['marks'][$markIndex]['href'], $nodes[$index]['marks'][$markIndex]['elementId']);
                    }
                }
            }

            if (is_array($node['content'] ?? null)) {
                $nodes[$index]['content'] = self::_nodes($node['content'], $field);
            }
        }

        return $nodes;
    }

    private static function _block(array $node, VizyField $field): array
    {
        $attrs = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];
        $label = is_string($attrs['blockUid'] ?? null) ? "Block {$attrs['blockUid']}" : 'A block';
        $blockType = is_string($attrs['blockTypeUid'] ?? null) ? Vizy::$plugin->getBlockTypes()->getBlockTypeByUid($attrs['blockTypeUid']) : null;
        $handle = $node['blockType'] ?? null;
        unset($node['blockType']);

        // `blockType` is only there to read, but a different one means the client meant another type.
        if ($blockType && $handle !== null && $handle !== $blockType->handle) {
            throw new ToolCallException("{$label} has `blockType` “{$handle}”, but its `attrs.blockTypeUid` is for “{$blockType->handle}”. Change `blockTypeUid` to change a block’s type.");
        }

        if (array_key_exists('fields', $node)) {
            if (!empty($attrs['fieldSlots'])) {
                throw new ToolCallException("{$label} has both `fields` and `attrs.fieldSlots`. Send its values in one of them.");
            }

            if (!$blockType) {
                throw new ToolCallException("{$label} has an unknown `attrs.blockTypeUid`, so its `fields` can’t be read.");
            }

            $attrs['fieldSlots'] = self::_fieldSlots(is_array($node['fields']) ? $node['fields'] : [], $blockType, $field, $label);
            unset($node['fields']);
        } elseif ($blockType && is_array($attrs['fieldSlots'] ?? null)) {
            $attrs['fieldSlots'] = self::_hostedValues($attrs['fieldSlots'], self::settablePlacements($blockType));
        }

        $node['attrs'] = $attrs;

        return $node;
    }

    private static function _fieldSlots(array $values, BlockType $blockType, VizyField $field, string $label): array
    {
        $handles = self::handles($blockType);
        $readOnly = self::readOnlyHandles($blockType);
        $slots = [];

        foreach ($values as $handle => $value) {
            $handle = (string)$handle;

            // Matrix rows come back with the Block they belong to, and stay as they are.
            if (!array_key_exists($handle, $handles) && in_array($handle, $readOnly, true)) {
                continue;
            }

            if (!array_key_exists($handle, $handles)) {
                $known = implode(', ', array_map(static fn(string $handle) => "`{$handle}`", array_keys(array_filter($handles))));

                throw new ToolCallException("{$label} (“{$blockType->handle}”) has no field with the handle `{$handle}` that can be set. Its fields are {$known}.");
            }

            if ($handles[$handle] === null) {
                throw new ToolCallException("{$label} (“{$blockType->handle}”) has more than one field with the handle `{$handle}`. Send its values in `attrs.fieldSlots`, keyed by placement UID.");
            }

            $slots[$handles[$handle]] = $value;
        }

        return self::_hostedValues($slots, self::settablePlacements($blockType));
    }

    /**
     * Vizy fields inside a Block hold documents of their own, which can use handles too.
     */
    private static function _hostedValues(array $slots, array $placements): array
    {
        foreach ($slots as $uid => $value) {
            $hosted = $placements[$uid] ?? null;

            if ($hosted instanceof VizyField && is_array($value) && !array_is_list($value)) {
                $slots[$uid] = self::translate($value, $hosted);
            }
        }

        return $slots;
    }
}
