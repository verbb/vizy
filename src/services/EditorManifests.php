<?php
namespace verbb\vizy\services;

use verbb\vizy\Vizy;
use verbb\vizy\document\VizyDocument;
use verbb\vizy\events\ModifyEditorConfigEvent;
use verbb\vizy\fields\VizyField;
use verbb\vizy\helpers\EditorConfigPresentation;
use verbb\vizy\helpers\ToolbarIcons;
use verbb\vizy\marks\Link;
use verbb\vizy\models\BlockType;
use verbb\vizy\services\BlockSummaryProjection;

use Craft;
use craft\base\Component;
use craft\base\ElementInterface;

use RuntimeException;

/**
 * Builds the deterministic PHP-authoritative editor payload for the CP client.
 */
final class EditorManifests extends Component
{
    // Constants
    // =========================================================================

    public const EVENT_MODIFY_EDITOR_CONFIG = 'modifyEditorConfig';


    // Properties
    // =========================================================================

    private array $cache = [];


    // Public Methods
    // =========================================================================

    public function build(VizyField $field, ?ElementInterface $owner = null): array
    {
        $configId = $field->editorConfig !== '' ? $field->editorConfig : EditorConfigs::DEFAULT_ID;
        $editorConfigs = Vizy::$plugin->getEditorConfigs();
        $config = $editorConfigs->getConfig($configId);

        if ($config !== null && $this->hasEventHandlers(self::EVENT_MODIFY_EDITOR_CONFIG)) {
            // Runtime changes are authorable input, never mutations of Project Config or a
            // finished manifest. Resolve them here so dependencies, validation, revisions and
            // cache identity all describe the same effective editor schema.
            $storedDiagnostics = $config['diagnostics'] ?? [];
            $event = new ModifyEditorConfigEvent([
                'config' => $editorConfigs->authorablePayload($config),
                'field' => $field,
                'configId' => $configId,
            ]);
            $this->trigger(self::EVENT_MODIFY_EDITOR_CONFIG, $event);
            $config = $editorConfigs->normalizeRuntimeConfig($configId, $event->config);
            $config['diagnostics'] = [
                ...$storedDiagnostics,
                ...($config['diagnostics'] ?? []),
            ];
        }

        $enabled = $config
            ? [
                // The resolved schema, not the author's selection: the editor needs the
                // dependencies and always-on capabilities that selection implies.
                'nodes' => $config['schema']['nodes'],
                'marks' => $config['schema']['marks'],
                'extensions' => $config['schema']['extensions'] ?? [],
                'internalNodes' => $config['schema']['internalNodes'],
                'modules' => $config['modules'],
            ]
            : \verbb\vizy\Vizy::$plugin->getExtensions()->resolveEnabled([], []);

        // Each Block Type's own settings, without its icon SVG. They form the memo key below, so
        // the costly work (icon lookups, schema diagnostics, hashing the whole payload) only
        // happens on a miss. An icon name always resolves to the same SVG within a request.
        $blockTypes = [];
        $iconValues = [];

        foreach (\verbb\vizy\Vizy::$plugin->getBlockTypes()->getAllBlockTypes() as $type) {
            $layout = $type->getFieldLayout();
            $layoutConfig = $layout?->getConfig() ?? [];
            $layoutTabLabels = [];
            $fieldSlotKinds = [];

            if ($layout) {
                foreach ($layout->getCustomFieldElements() as $placement) {
                    $slotField = $placement->getField();

                    if ($slotField instanceof VizyField) {
                        $fieldSlotKinds[$placement->uid] = 'hosted';
                    } elseif ($slotField instanceof \craft\fields\Matrix) {
                        $fieldSlotKinds[$placement->uid] = 'matrix';
                    }
                }

                foreach ($layout->getTabs() as $tab) {
                    $layoutTabLabels[] = (string)$tab->name;
                }
            }

            $projection = new BlockSummaryProjection();
            $inference = $projection->inferenceFor($type);
            $blockTypes[(string)$type->uid] = [
                'uid' => (string)$type->uid,
                'name' => $type->name,
                'handle' => $type->handle,
                'fieldLayoutUid' => $layout?->uid,
                'fieldSlotKinds' => $fieldSlotKinds,
                'fieldLayoutHash' => hash('sha256', $this->_stableJson($layoutConfig)),
                'color' => $type->color,
                // Configured icon only — no fallback glyph in Block header (Matrix parity).
                // Resolved after the memo check.
                'iconSvg' => null,
                // Portable preview path resolved to a CP action URL (may be null).
                'previewImage' => $type->previewImage,
                'previewImageUrl' => Vizy::$plugin->getBlockPreviewImages()->resolveUrl($type->previewImage),
                'summary' => is_array($type->summary) ? [
                    'titlePlacementUid' => $type->summary['titlePlacementUid'] ?? null,
                    'subtitlePlacementUid' => $type->summary['subtitlePlacementUid'] ?? null,
                    'mediaPlacementUid' => $type->summary['mediaPlacementUid'] ?? null,
                ] : null,
                'summaryInference' => [
                    'titlePlacementUids' => $inference->titleCandidates,
                    'subtitlePlacementUids' => $inference->subtitleCandidates,
                    'mediaPlacementUids' => $inference->mediaCandidates,
                ],
                'layoutTabLabels' => $layoutTabLabels,
            ];
            $iconValues[(string)$type->uid] = is_string($type->icon) ? trim($type->icon) : '';
        }

        ksort($blockTypes);
        ksort($iconValues);

        $fieldPolicy = [
            'fieldUid' => (string)($field->uid ?? ''),
            'fieldHandle' => (string)($field->handle ?? ''),
            'rootContentType' => $field->rootContentType,
            'blockTypePickerGroups' => array_values(array_map(static fn(array $group): array => [
                'name' => (string)($group['name'] ?? ''),
                // Group membership stays complete so existing Blocks of a disabled
                // type still resolve their group for structure/Browse All ordering.
                'blockTypeUids' => array_values(array_map('strval', $group['blockTypeUids'] ?? [])),
                'disabledBlockTypeUids' => array_values(array_map('strval', $group['disabledBlockTypeUids'] ?? [])),
            ], $field->blockTypePickerGroups)),
            'allowedBlockTypeUids' => $field->getAllowedBlockTypeUids(),
            'insertableBlockTypeUids' => $field->getInsertableBlockTypeUids($owner),
            'blockPickerDisplay' => $field->blockPickerDisplay,
            'defaultBlockPickerView' => $field->defaultBlockPickerView,
            'showBlockSearch' => $field->showBlockSearch,
            'minBlocks' => $field->minBlocks,
            'maxBlocks' => $field->maxBlocks,
            'pasteAsPlainText' => $field->pasteAsPlainText,
            'initialRows' => $field->initialRows,
            'linkSettings' => $field->linkSettings,
            'linkAttributes' => Link::registeredAttributes(),
            // Opt-in: Delete is already explicit in the Block menu; prompt is not default.
            'confirmBlockDeletion' => (bool)$field->confirmBlockDeletion,
            // Project default for consecutive same-type nesting.
            'sameBlockTypeMaxDepth' => BlockTypes::SAME_BLOCK_TYPE_MAX_DEPTH,
        ];
        $configIdentity = [
            'id' => $configId,
            'revision' => $config['revision'] ?? 'missing',
            'hash' => $config['hash'] ?? null,
        ];
        // Everything the schema payload is built from: insertion items follow from the field,
        // the Block Types, their icons and the config's enabled nodes.
        $cacheKey = hash('sha256', $this->_stableJson([
            'registry' => \verbb\vizy\Vizy::$plugin->getExtensions()->getRevision(),
            'config' => $configIdentity,
            'field' => $fieldPolicy,
            'blockTypes' => $blockTypes,
            'icons' => $iconValues,
        ]));

        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }

        // One pass over the icon catalogue for every Block Type, rather than a full scan per
        // icon. A name the catalogue doesn't list falls back to the single lookup, as before.
        $icons = Vizy::$plugin->getIcons();
        $wantedIcons = array_values(array_unique(array_filter($iconValues, static fn(string $value): bool => $value !== '')));
        $iconSvgs = $wantedIcons !== [] ? $icons->getSvgsForValues($wantedIcons) : [];

        foreach ($iconValues as $uid => $value) {
            if (isset($blockTypes[$uid]) && $value !== '') {
                $blockTypes[$uid]['iconSvg'] = $iconSvgs[$value] ?? $icons->getSvgForValue($value);
            }
        }

        $diagnostics = [
            ...$editorConfigs->getFieldDiagnostics($field),
            ...\verbb\vizy\Vizy::$plugin->getBlockTypes()->getSchemaDiagnostics(),
            ...($config['diagnostics'] ?? []),
        ];
        $insertionItems = $this->_buildInsertionItems($field, $blockTypes, $enabled['nodes'], $enabled['internalNodes'], $iconSvgs);
        $schemaPayload = ['field' => $fieldPolicy, 'blockTypes' => $blockTypes, 'insertionItems' => $insertionItems];
        $schemaRevision = hash('sha256', $this->_stableJson($schemaPayload));

        $payload = [
            'manifestVersion' => 1,
            'registryRevision' => \verbb\vizy\Vizy::$plugin->getExtensions()->getRevision(),
            'editorConfig' => $configIdentity,
            'schemaRevision' => $schemaRevision,
            'enabledNodes' => $enabled['nodes'],
            'enabledMarks' => $enabled['marks'],
            'enabledExtensions' => $enabled['extensions'],
            'internalNodes' => $enabled['internalNodes'],
            'modules' => $enabled['modules'],
            'extensionOptions' => $config['extensionOptions'] ?? [],
            'headingLevels' => $this->_headingLevels($config, $enabled['nodes']),
            'field' => $fieldPolicy,
            'blockTypes' => $blockTypes,
            'insertionItems' => $insertionItems,
            'toolbar' => $this->_buildToolbar($config),
            'bubble' => $this->_buildBubble($config),
            // Insertion chrome toggles (Editor Config). Missing → enabled.
            'gutterInsert' => (bool)($config['gutterInsert'] ?? true),
            'slashInsert' => (bool)($config['slashInsert'] ?? true),
            'diagnostics' => $diagnostics,
        ];
        // Request UID is an instance correlation token, so it is intentionally
        // excluded from the content hash and deterministic revision.
        $hash = hash('sha256', $this->_stableJson($payload));

        return $this->cache[$cacheKey] = [
            'uid' => \craft\helpers\StringHelper::UUID(),
            'revision' => '1:' . $hash,
            'hash' => $hash,
            ...$payload,
        ];
    }

    /**
     * Validate raw canonical arrays against this field's effective capabilities.
     */
    public function validateCapabilities(VizyDocument $candidate, VizyField $field, ?VizyDocument $baseline): array
    {
        $manifest = $this->build($field);
        $allowedNodes = array_fill_keys([...$manifest['enabledNodes'], ...$manifest['internalNodes']], true);
        $allowedMarks = array_fill_keys($manifest['enabledMarks'], true);
        $allowedLevels = $manifest['headingLevels'];
        $trusted = $baseline
            ? $this->_unsupportedInventory($baseline->toArray(), $allowedNodes, $allowedMarks, $allowedLevels)
            : [];
        $used = [];
        $violations = [];

        $walk = function(array $nodes, string $blockUid = 'root') use (&$walk, &$used, &$violations, $allowedNodes, $allowedMarks, $allowedLevels, $trusted): void {
            foreach ($nodes as $node) {
                if (!is_array($node) || !is_string($node['type'] ?? null)) {
                    continue;
                }

                $nodeBlockUid = ($node['type'] === 'vizyBlock' && is_string($node['attrs']['blockUid'] ?? null))
                    ? $node['attrs']['blockUid']
                    : $blockUid;
                $identity = $this->_stableNodeIdentity($node);
                $nodePath = "block:{$nodeBlockUid}/node:{$identity}";
                $type = $node['type'];

                if (!isset($allowedNodes[$type])) {
                    $key = "node:{$type}:{$nodeBlockUid}:{$identity}";

                    if (($used[$key] ?? 0) >= ($trusted[$key] ?? 0)) {
                        $violations[] = ['code' => 'disallowedNode', 'path' => $nodePath, 'kind' => 'node', 'name' => $type];
                    }

                    $used[$key] = ($used[$key] ?? 0) + 1;

                    continue;
                }

                // A heading at a level this config does not allow. The trusted baseline allows
                // as many headings at that level as it had, keyed on the level rather than the
                // whole node, so tightening the levels never invalidates a document that already
                // contained one and editing its text keeps it at its level. A further heading at
                // the level is new and refused. It is still a heading, so the walk carries on
                // into its content either way.
                $level = $this->_headingLevel($node);

                if ($level !== null && !in_array($level, $allowedLevels, true)) {
                    $key = "level:{$level}:{$nodeBlockUid}";

                    if (($used[$key] ?? 0) >= ($trusted[$key] ?? 0)) {
                        $violations[] = [
                            'code' => 'disallowedHeadingLevel',
                            'path' => $nodePath,
                            'kind' => 'node',
                            'name' => "heading{$level}",
                        ];
                    }

                    $used[$key] = ($used[$key] ?? 0) + 1;
                }

                foreach ($node['marks'] ?? [] as $mark) {
                    if (!is_array($mark) || !is_string($mark['type'] ?? null) || isset($allowedMarks[$mark['type']])) {
                        continue;
                    }

                    $key = "mark:{$mark['type']}:{$nodeBlockUid}:{$identity}";

                    if (($used[$key] ?? 0) >= ($trusted[$key] ?? 0)) {
                        $violations[] = ['code' => 'disallowedMark', 'path' => $nodePath, 'kind' => 'mark', 'name' => $mark['type']];
                    }

                    $used[$key] = ($used[$key] ?? 0) + 1;
                }

                // vizyBlock is a TipTap leaf — nesting is Hosted fieldSlots.
                if (($node['type'] ?? null) !== 'vizyBlock' && is_array($node['content'] ?? null)) {
                    $walk($node['content'], $nodeBlockUid);
                }
            }
        };
        $walk($candidate->toArray()['content'] ?? []);

        return $violations;
    }

    public function invalidate(): void
    {
        $this->cache = [];
    }


    // Private Methods
    // =========================================================================

    /**
     * The heading levels this config allows, and an empty list when it allows no headings.
     *
     * A level is part of the schema rather than a menu preference: "no H1 in body content" is a
     * statement about what a document may contain, and it was being enforced nowhere — the
     * client loaded TipTap's Heading with its stock six levels and validation only ever
     * compared node *names*, so unticking H1 removed the button and let a pasted `<h1>` through.
     *
     * Empty when Heading is not in the resolved schema, so the manifest cannot say a level is
     * allowed while the node carrying it is not.
     */
    private function _headingLevels(?array $config, array $enabledNodes): array
    {
        if (!$config || !in_array('heading', $enabledNodes, true)) {
            return [];
        }

        return array_values(array_map('intval', $config['headings']['levels'] ?? []));
    }

    private function _buildToolbar(?array $config): array
    {
        if (!$config) {
            return ['controls' => []];
        }

        // Resolved, so a Paragraph or list-item button is not dropped for being implied
        // rather than ticked.
        $enabledNodes = $config['schema']['nodes'] ?? [];
        $enabledMarks = $config['schema']['marks'] ?? [];
        $enabledExtensions = $config['schema']['extensions'] ?? [];
        $headingLevels = $config['headings']['levels'] ?? [];
        // Per-config dropdown membership. Absent for a dropdown the config has never edited,
        // which is how `dropdownControl` knows to use the registration's roster instead.
        $dropdownMembers = $config['dropdowns'] ?? [];

        $controls = [];

        foreach ($config['toolbar'] ?? [] as $item) {
            if (!is_string($item)) {
                continue;
            }

            // Presentation rather than a command, so it resolves to nothing actionable. Checked
            // first because `controlFor` would find no capability behind it.
            if (EditorConfigPresentation::isPresentationItem($item)) {
                $controls[] = $this->_applyIconOverrides([
                    'id' => $item,
                    'kind' => 'presentation',
                    'label' => EditorConfigPresentation::toolbarItemLabel($item),
                    'icon' => ToolbarIcons::svgFor($item),
                    'presentation' => $item,
                ], $config['icons'] ?? []);

                continue;
            }

            // Buttons and dropdowns are both plain IDs, with a dropdown's members resolved from
            // its registration on the way through, so the client never has to know which it got.
            $control = EditorConfigPresentation::controlFor(
                $item,
                $enabledMarks,
                $enabledNodes,
                $headingLevels,
                $dropdownMembers,
                $enabledExtensions,
            );

            if ($control !== null) {
                $controls[] = $this->_applyIconOverrides($control, $config['icons'] ?? []);
            }
        }

        return ['controls' => $controls];
    }

    private function _buildBubble(?array $config): array
    {
        if (!$config) {
            return ['enabled' => false, 'controls' => []];
        }

        $bubble = $config['bubble'] ?? EditorConfigPresentation::defaultBubble();
        $enabled = (bool)($bubble['enabled'] ?? true);
        $marks = $config['schema']['marks'] ?? [];
        $nodes = $config['schema']['nodes'] ?? [];
        $extensions = $config['schema']['extensions'] ?? [];
        $controls = [];

        foreach ($bubble['items'] ?? [] as $item) {
            if (!is_string($item)) {
                continue;
            }

            // Marks-first by convention, but any control advertised on the bubble surface
            // may resolve when its capability is enabled (partner nodes / extensions).
            $control = EditorConfigPresentation::controlFor($item, $marks, $nodes, [], [], $extensions);

            if ($control === null) {
                continue;
            }

            $control = $this->_applyIconOverrides($control, $config['icons'] ?? []);
            // Namespaced so the two surfaces cannot collide on a control ID.
            $control['id'] = "bubble:{$item}";
            $controls[] = $control;
        }

        return ['enabled' => $enabled, 'controls' => $controls];
    }

    /**
     * Apply one Editor Config's catalogue-backed icon map to a resolved control tree.
     *
     * Dropdown members are ordinary controls nested under `items`, so walking them here keeps a
     * control's appearance identical as a toolbar button, Bubble Menu button, or menu row. The
     * config has already resolved every value through `ToolbarIcons::glyph()` during normalize;
     * the null guard is defensive for runtime event mutations between normalization and build.
     */
    private function _applyIconOverrides(array $control, array $icons): array
    {
        $controlId = (string)($control['id'] ?? '');
        $iconName = $icons[$controlId] ?? null;

        if (is_string($iconName)) {
            $svg = ToolbarIcons::glyph($iconName);

            if ($svg !== null) {
                $control['icon'] = $svg;
            }
        }

        if (is_array($control['items'] ?? null)) {
            $control['items'] = array_map(
                fn(array $item): array => $this->_applyIconOverrides($item, $icons),
                $control['items'],
            );
        }

        return $control;
    }

    /**
     * Deterministic insertion manifest consumed by the client insertion registry.
     */
    private function _buildInsertionItems(
        VizyField $field,
        array $blockTypes,
        array $enabledNodes,
        array $internalNodes,
        array $iconSvgs,
    ): array {
        $surfaces = ['browse', 'empty', 'inline', 'keyboard', 'slash'];
        $internal = array_fill_keys($internalNodes, true);
        $enabled = array_fill_keys($enabledNodes, true);
        $items = [];

        $blockOrder = [];
        $blockGroups = [];
        $order = 0;

        foreach ($field->blockTypePickerGroups as $group) {
            $groupName = (string)($group['name'] ?? 'Blocks');

            foreach ($group['blockTypeUids'] ?? [] as $uid) {
                $uid = (string)$uid;

                if (!isset($blockTypes[$uid]) || isset($blockOrder[$uid])) {
                    continue;
                }

                $blockOrder[$uid] = $order++;
                $blockGroups[$uid] = $groupName !== '' ? $groupName : 'Blocks';
            }
        }

        foreach ($field->getAllowedBlockTypeUids() as $uid) {
            $uid = (string)$uid;

            if (!isset($blockTypes[$uid]) || isset($blockOrder[$uid])) {
                continue;
            }

            $blockOrder[$uid] = $order++;
            $blockGroups[$uid] = 'Blocks';
        }

        foreach ($blockOrder as $uid => $itemOrder) {
            $type = $blockTypes[$uid];
            $label = (string)($type['name'] ?? $type['handle'] ?? $uid);
            $handle = (string)($type['handle'] ?? '');
            $items[] = [
                'id' => "block:{$uid}",
                'kind' => 'block',
                'blockTypeUid' => $uid,
                'label' => $label,
                'description' => null,
                'icon' => $this->_insertionIconForBlockUid((string)$uid, $iconSvgs),
                'previewImageUrl' => is_string($type['previewImageUrl'] ?? null)
                    ? $type['previewImageUrl']
                    : null,
                'group' => $blockGroups[$uid],
                'keywords' => $handle !== '' && $handle !== $label ? [$handle] : [],
                'aliases' => [],
                'order' => $itemOrder,
                'surfaces' => $surfaces,
                'requiresInput' => false,
            ];
        }

        $nodeLabels = [
            'blockquote' => 'Quote',
            'bulletList' => 'Bullet list',
            'codeBlock' => 'Code block',
            'hardBreak' => 'Line break',
            'heading' => 'Heading',
            'horizontalRule' => 'Divider',
            'image' => 'Image',
            'orderedList' => 'Numbered list',
            'paragraph' => 'Paragraph',
            'table' => 'Table',
        ];
        $nodeGroups = [
            'blockquote' => 'Text',
            'bulletList' => 'Lists',
            'codeBlock' => 'Text',
            'hardBreak' => 'Text',
            'heading' => 'Text',
            'horizontalRule' => 'Text',
            'image' => 'Media',
            'orderedList' => 'Lists',
            'paragraph' => 'Text',
            'table' => 'Layout',
        ];
        $nodeOrder = 0;
        $extensions = Vizy::$plugin->getExtensions();

        foreach ($enabledNodes as $nodeName) {
            if (!is_string($nodeName) || isset($internal[$nodeName]) || !isset($enabled[$nodeName])) {
                continue;
            }

            // Emoji needs a picker value, so it is exposed through its dedicated
            // toolbar control instead of the generic zero-input insertion flow.
            if ($nodeName === 'emoji') {
                continue;
            }

            // Core prose nodes have fixed labels/groups; partner nodes come from
            // Extensions once installed + enabled on the Editor Config.
            $label = $nodeLabels[$nodeName] ?? null;
            $group = $nodeGroups[$nodeName] ?? null;

            if ($label === null) {
                $definition = $extensions->getDefinition('node', $nodeName);

                if ($definition === null || !($definition['installed'] ?? false)) {
                    continue;
                }

                $label = (string)($definition['label'] ?? $nodeName);
                $group = 'Extensions';
            }

            $items[] = [
                'id' => "node:vizy:{$nodeName}",
                'kind' => 'node',
                'nodeName' => $nodeName,
                'label' => $label,
                'description' => null,
                'icon' => $this->_insertionIconForNode($nodeName),
                'group' => $group ?? 'Text',
                'keywords' => [$nodeName],
                'aliases' => [],
                'order' => $nodeOrder++,
                'surfaces' => $surfaces,
                'requiresInput' => false,
            ];
        }

        // Block groups keep the order set in the field's settings, ranked by
        // their first Block Type. Prose node groups have no configured order,
        // so they follow alphabetically. A node group sharing a block group's
        // name joins that block group.
        $groupRanks = [];

        foreach ($blockOrder as $uid => $itemOrder) {
            $groupRanks[$blockGroups[$uid]] ??= $itemOrder;
        }

        usort($items, static function(array $a, array $b) use ($groupRanks): int {
            $rank = ($groupRanks[$a['group']] ?? PHP_INT_MAX) <=> ($groupRanks[$b['group']] ?? PHP_INT_MAX);

            if ($rank !== 0) {
                return $rank;
            }

            $group = strcmp((string)$a['group'], (string)$b['group']);

            if ($group !== 0) {
                return $group;
            }

            $order = ((int)$a['order']) <=> ((int)$b['order']);

            if ($order !== 0) {
                return $order;
            }

            return strcmp((string)$a['id'], (string)$b['id']);
        });

        return array_values($items);
    }

    private function _insertionIconForBlockUid(string $uid, array $iconSvgs): array
    {
        $type = Vizy::$plugin->getBlockTypes()->getBlockTypeByUid($uid);
        $value = is_string($type?->icon) ? trim($type->icon) : '';

        // Already resolved with the Block Types' icons. Same shape as `blockTypeInsertionIcon()`,
        // which still handles a name the catalogue doesn't list.
        if ($value !== '' && isset($iconSvgs[$value])) {
            return [
                'name' => $value,
                'svg' => $iconSvgs[$value],
                'color' => $type->color,
            ];
        }

        return Vizy::$plugin->getIcons()->blockTypeInsertionIcon($type?->icon, $type?->color);
    }

    /**
     * Toolbar/FA glyph for a prose insertion node.
     */
    private function _insertionIconForNode(string $nodeName): ?array
    {
        $svg = ToolbarIcons::svgFor($nodeName);

        if ($svg === null) {
            return null;
        }

        return [
            'name' => $nodeName,
            'svg' => $svg,
        ];
    }

    /**
     * A heading's level, or null for anything that is not a heading.
     *
     * Read as an int because the attribute has arrived as a numeric string from ingress paths
     * more than once, and `'2' !== 2` would have quietly made every such heading a violation.
     */
    private function _headingLevel(array $node): ?int
    {
        if (($node['type'] ?? null) !== 'heading') {
            return null;
        }

        $level = $node['attrs']['level'] ?? null;

        return is_numeric($level) ? (int)$level : null;
    }

    private function _unsupportedInventory(array $document, array $allowedNodes, array $allowedMarks, array $allowedLevels = []): array
    {
        $inventory = [];
        $walk = function(array $nodes, string $blockUid = 'root') use (&$walk, &$inventory, $allowedNodes, $allowedMarks, $allowedLevels): void {
            foreach ($nodes as $node) {
                if (!is_array($node) || !is_string($node['type'] ?? null)) {
                    continue;
                }

                $nodeBlockUid = ($node['type'] === 'vizyBlock' && is_string($node['attrs']['blockUid'] ?? null))
                    ? $node['attrs']['blockUid']
                    : $blockUid;
                $identity = $this->_stableNodeIdentity($node);

                if (!isset($allowedNodes[$node['type']])) {
                    $key = "node:{$node['type']}:{$nodeBlockUid}:{$identity}";
                    $inventory[$key] = ($inventory[$key] ?? 0) + 1;

                    continue;
                }

                // Counted on the same key the validating walk looks up, so a heading already in
                // the trusted baseline is spent against itself rather than reported.
                $level = $this->_headingLevel($node);

                if ($level !== null && !in_array($level, $allowedLevels, true)) {
                    $key = "level:{$level}:{$nodeBlockUid}";
                    $inventory[$key] = ($inventory[$key] ?? 0) + 1;
                }

                foreach ($node['marks'] ?? [] as $mark) {
                    if (is_array($mark) && is_string($mark['type'] ?? null) && !isset($allowedMarks[$mark['type']])) {
                        $key = "mark:{$mark['type']}:{$nodeBlockUid}:{$identity}";
                        $inventory[$key] = ($inventory[$key] ?? 0) + 1;
                    }
                }

                if (($node['type'] ?? null) !== 'vizyBlock' && is_array($node['content'] ?? null)) {
                    $walk($node['content'], $nodeBlockUid);
                }
            }
        };
        $walk($document['content'] ?? []);

        return $inventory;
    }

    private function _stableNodeIdentity(array $node): string
    {
        foreach (['blockUid', 'layoutUid', 'columnUid', 'nodeUid'] as $key) {
            if (is_string($node['attrs'][$key] ?? null) && $node['attrs'][$key] !== '') {
                return "{$key}:{$node['attrs'][$key]}";
            }
        }

        return 'shape:' . hash('sha256', $this->_stableJson($this->_withoutNullAttrs($node)));
    }

    /**
     * A node as the editor saves it, which is without its null attributes.
     *
     * Vizy 3 stored every attribute a node declared, so comparing those as stored would report
     * unchanged content as new. See `dropNullAttrs()` in the editor's `transport/opaque.ts`.
     */
    private function _withoutNullAttrs(array $node): array
    {
        if (is_array($node['attrs'] ?? null)) {
            $node['attrs'] = array_filter($node['attrs'], static fn(mixed $value): bool => $value !== null);

            if (!$node['attrs']) {
                unset($node['attrs']);
            }
        }

        foreach (['content', 'marks'] as $key) {
            if (is_array($node[$key] ?? null)) {
                $node[$key] = array_map(fn(mixed $child): mixed => is_array($child) ? $this->_withoutNullAttrs($child) : $child, $node[$key]);
            }
        }

        return $node;
    }

    private function _stableJson(array $value): string
    {
        $normalize = function(array $item) use (&$normalize): array {
            if (array_is_list($item)) {
                return array_map(static fn(mixed $value) => is_array($value) ? $normalize($value) : $value, $item);
            }

            ksort($item);

            foreach ($item as &$value) {
                if (is_array($value)) {
                    $value = $normalize($value);
                }
            }

            unset($value);

            return $item;
        };

        return json_encode($normalize($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
