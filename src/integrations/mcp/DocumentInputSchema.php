<?php
namespace verbb\vizy\integrations\mcp;

use verbb\vizy\Vizy;
use verbb\vizy\document\VizyDocument;
use verbb\vizy\fields\VizyField;
use verbb\vizy\models\BlockType;

use craft\base\FieldInterface;
use craft\base\InputSchemaFieldInterface;
use craft\errors\FieldNotFoundException;
use craft\fields\Json as JsonField;
use craft\fields\Matrix;
use craft\gql\GqlInputSchema;

use Throwable;

/**
 * Describes the Vizy documents Craft's MCP tools can save (Craft 5.12+).
 *
 * This is the canonical document `VizyField::normalizeValue()` accepts, so a value saves
 * as if it were set from PHP. Each Block Type the field allows gets its own schema, naming
 * the placement UIDs its `fieldSlots` are keyed by along with each field's handle and the
 * values it accepts.
 *
 * @internal
 */
final class DocumentInputSchema
{
    // Static Methods
    // =========================================================================

    public static function forField(VizyField $field): array
    {
        // Block fields can host Vizy fields that allow the same Block Types again. Past this
        // depth, nested documents are described without their Block Types.
        $blockTypes = self::$_depth < self::MAX_BLOCK_DEPTH ? $field->getAllowedBlockTypes() : [];
        $disabled = $field->getDisabledBlockTypeUids();
        $variants = [];

        self::$_depth++;

        try {
            foreach ($blockTypes as $blockType) {
                $variants[] = self::_blockSchema($blockType, $field->richTextOnly || in_array($blockType->uid, $disabled, true));
            }
        } finally {
            self::$_depth--;
        }

        $items = self::_nodeSchema(1);

        if ($variants) {
            $items['anyOf'] = [
                ['properties' => ['type' => ['not' => ['const' => 'vizyBlock']]]],
                ...$variants,
            ];
        }

        return [
            'type' => 'object',
            'description' => 'A complete Vizy document. Saving replaces the whole field, so send every node, including the blocks you want to keep. Prose nodes from `elements_get` can be sent back as they are, without the read-only `href` and `elementId` on links. Blocks are read with `blockType` and `fields` keyed by handle, but saved with their values in `attrs.fieldSlots`, keyed by the placement UIDs this schema lists for each block type.',
            'properties' => [
                'type' => ['type' => 'string', 'const' => 'doc'],
                'attrs' => [
                    'type' => 'object',
                    'properties' => [
                        'schemaVersion' => ['type' => 'integer', 'const' => VizyDocument::CURRENT_SCHEMA_VERSION],
                    ],
                    'required' => ['schemaVersion'],
                    'additionalProperties' => false,
                ],
                'content' => [
                    'type' => 'array',
                    'description' => 'The document’s top-level nodes, such as paragraphs, headings, lists, tables, layouts and blocks.',
                    'items' => $items,
                ],
            ],
            'required' => ['type', 'attrs', 'content'],
            'additionalProperties' => false,
        ];
    }

    private static function _nodeSchema(int $depth): array
    {
        // Craft only turns an empty `{}` back into an object when the schema's `properties`
        // and `items` lead to it, so every level spells out its node properties.
        return [
            'type' => 'object',
            'properties' => [
                'type' => ['type' => 'string', 'description' => 'Node type, such as `paragraph`, `heading`, `text`, `bulletList`, `listItem`, `table`, `layout` or `vizyBlock`.'],
                'attrs' => [
                    'type' => 'object',
                    'properties' => [
                        'fieldSlots' => ['type' => 'object'],
                    ],
                ],
                'content' => [
                    'type' => 'array',
                    'description' => 'Child nodes.',
                    'items' => $depth < self::MAX_NODE_DEPTH ? self::_nodeSchema($depth + 1) : ['type' => 'object'],
                ],
                'text' => ['type' => 'string', 'description' => 'The text of a `text` node.'],
                'marks' => [
                    'type' => 'array',
                    'description' => 'Formatting on a `text` node, such as `bold`, `italic` or `link`.',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'type' => ['type' => 'string'],
                            'attrs' => [
                                'type' => 'object',
                                'description' => 'For a link, its destination, such as `{"type": "url", "value": "https://example.com"}`, or `{"type": "entry", "targetUid": "…"}` to link to an entry by its UID.',
                            ],
                        ],
                        'required' => ['type'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['type'],
            'additionalProperties' => false,
        ];
    }

    private static function _blockSchema(BlockType $blockType, bool $existingOnly): array
    {
        $slots = [];

        foreach ($blockType->getFieldLayout()?->getCustomFieldElements() ?? [] as $placement) {
            try {
                $field = $placement->getField();
            } catch (FieldNotFoundException) {
                continue;
            }

            $schema = self::_slotSchema($field);

            if ($schema !== null && $placement->uid) {
                $slots[$placement->uid] = $schema;
            }
        }

        $fieldSlots = ['type' => 'object', 'additionalProperties' => false];

        // An empty `properties` would encode as a JSON list, which isn't a valid schema.
        if ($slots) {
            $fieldSlots['properties'] = $slots;
        }

        $description = "A “{$blockType->name}” block (`{$blockType->handle}`). Keep `blockUid` for an existing block, or use a new UUID for a new one. A field left out of `fieldSlots` is saved empty.";

        if ($existingOnly) {
            $description .= ' Existing blocks of this type can be kept, but new ones can’t be added.';
        }

        return [
            'title' => $blockType->name,
            'description' => $description,
            'properties' => [
                'type' => ['const' => 'vizyBlock'],
                'attrs' => [
                    'properties' => [
                        'blockUid' => ['type' => 'string', 'minLength' => 1],
                        'blockTypeUid' => ['const' => $blockType->uid],
                        'enabled' => ['type' => 'boolean'],
                        'fieldSlots' => $fieldSlots,
                    ],
                    'required' => ['blockUid', 'blockTypeUid', 'enabled', 'fieldSlots'],
                ],
            ],
            'required' => ['type', 'attrs'],
        ];
    }

    private static function _slotSchema(FieldInterface $field): ?array
    {
        // Matrix rows inside Blocks are stored separately and kept as they are.
        if ($field instanceof Matrix || !Vizy::$plugin->getFieldLifecycle()->canSerialize($field)) {
            return null;
        }

        // Like Craft, a field whose schema can't be built accepts anything.
        try {
            $schema = match (true) {
                $field instanceof InputSchemaFieldInterface => $field->getInputSchema(),
                $field instanceof JsonField => [],
                default => GqlInputSchema::fromType($field->getContentGqlMutationArgumentType()),
            };
        } catch (Throwable) {
            $schema = [];
        }

        $schema = GqlInputSchema::withNull($schema);
        $schema['title'] = $field->name;
        $description = array_filter([
            "Field handle `{$field->handle}`.",
            $schema['description'] ?? null,
            $field->instructions,
        ]);
        $schema['description'] = implode("\n\n", $description);

        return $schema;
    }


    // Constants
    // =========================================================================

    private const MAX_BLOCK_DEPTH = 2;
    private const MAX_NODE_DEPTH = 8;


    // Properties
    // =========================================================================

    private static int $_depth = 0;
}
