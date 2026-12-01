<?php
namespace verbb\vizy\integrations\mcp;

use verbb\vizy\document\VizyDocument;
use verbb\vizy\fields\VizyField;
use verbb\vizy\models\BlockType;

use craft\base\FieldInterface;
use craft\base\InputSchemaFieldInterface;
use craft\fields\Json as JsonField;
use craft\gql\GqlInputSchema;

use Throwable;

/**
 * Describes the Vizy documents Craft's MCP tools can save (Craft 5.12+).
 *
 * This is the document `DocumentOutput` returns, which `DocumentInput` turns into the
 * canonical form `VizyField::normalizeValue()` accepts. Each Block Type the field allows
 * gets its own schema, describing its `fields` by handle and the placement UIDs its
 * stored `attrs.fieldSlots` are keyed by.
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
            'description' => 'A complete Vizy document. Saving replaces the whole field, so send every node, including the blocks you want to keep. A document from `elements_get` can be changed and sent back as it is. Its read-only `blockType` and link `href` and `elementId` are ignored.',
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
                'blockType' => ['type' => 'string', 'description' => 'A block’s Block Type handle. Read-only, and ignored when it matches `attrs.blockTypeUid`.'],
                'fields' => ['type' => 'object', 'description' => 'A block’s field values, keyed by field handle.'],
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
                            'href' => ['type' => 'string', 'description' => 'A link’s resolved URL. Read-only, and ignored.'],
                            'elementId' => ['type' => 'integer', 'description' => 'The ID of the element a link points to. Read-only, and ignored.'],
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
        $fields = [];
        $slots = [];
        $ambiguous = [];

        $placements = DocumentInput::settablePlacements($blockType);

        foreach ($placements as $uid => $field) {
            $slots[$uid] = [
                'title' => $field->name,
                'description' => "The `{$field->handle}` field, keyed by its placement UID.",
            ];
        }

        foreach (DocumentInput::handles($blockType) as $handle => $uid) {
            if ($uid === null) {
                $ambiguous[] = "`{$handle}`";
            } else {
                $fields[$handle] = self::_slotSchema($placements[$uid]);
            }
        }

        $description = "A “{$blockType->name}” block (`{$blockType->handle}`). Keep `blockUid` for an existing block, or use a new UUID for a new one. Give its values in `fields`, keyed by field handle, as `elements_get` returns them, or in `attrs.fieldSlots`, keyed by placement UID. A field left out is saved empty.";

        if ($ambiguous) {
            $description .= ' More than one field uses the handle ' . implode(', ', $ambiguous) . ', so send those in `attrs.fieldSlots`.';
        }

        if ($existingOnly) {
            $description .= ' Existing blocks of this type can be kept, but new ones can’t be added.';
        }

        // An empty `properties` would encode as a JSON list, which isn't a valid schema. Unknown
        // handles in `fields` are left to Vizy, which names the fields the block has.
        $fieldsSchema = ['type' => 'object'];
        $slotsSchema = ['type' => 'object', 'additionalProperties' => false];

        if ($fields) {
            $fieldsSchema['properties'] = $fields;
        }

        if ($slots) {
            $slotsSchema['properties'] = $slots;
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
                        'fieldSlots' => $slotsSchema,
                    ],
                    'required' => ['blockUid', 'blockTypeUid', 'enabled'],
                ],
                'fields' => $fieldsSchema,
            ],
            'required' => ['type', 'attrs'],
        ];
    }

    private static function _slotSchema(FieldInterface $field): array
    {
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
            $schema['description'] ?? null,
            $field->instructions,
        ]);

        if ($description) {
            $schema['description'] = implode("\n\n", $description);
        }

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
