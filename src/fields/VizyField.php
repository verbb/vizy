<?php
namespace verbb\vizy\fields;

use verbb\vizy\Vizy;
use verbb\vizy\deprecations\VizyFieldConfigDeprecations;
use verbb\vizy\deprecations\VizyFieldLegacySettingsDeprecations;
use verbb\vizy\deprecations\VizyFieldPluginDeprecations;
use verbb\vizy\deprecations\VizyFieldPurifierDeprecations;
use verbb\vizy\document\DeterministicUidFactory;
use verbb\vizy\document\DocumentWalk;
use verbb\vizy\document\InternalDocumentBuilder;
use verbb\vizy\document\InvalidDocumentException;
use verbb\vizy\document\VizyDocument as CanonicalVizyDocument;
use verbb\vizy\elements\Block;
use verbb\vizy\gql\types\VizyDocumentType;
use verbb\vizy\helpers\BlockFieldEditability;
use verbb\vizy\helpers\FieldImageOptions;
use verbb\vizy\helpers\FieldImagePreviews;
use verbb\vizy\helpers\FieldLinkOptions;
use verbb\vizy\helpers\FieldPlacements;
use verbb\vizy\helpers\Matrix as MatrixHelper;
use verbb\vizy\integrations\mcp\DocumentInput;
use verbb\vizy\integrations\mcp\DocumentInputSchema;
use verbb\vizy\integrations\mcp\DocumentOutput;
use verbb\vizy\integrations\mcp\InputSchemaField;
use verbb\vizy\integrations\mcp\McpOutputField;
use verbb\vizy\models\BlockType;
use verbb\vizy\services\BlockTypes;
use verbb\vizy\services\HostedVizy;
use verbb\vizy\web\assets\field\VizyAsset;
use verbb\vizy\web\assets\fieldsettings\FieldSettingsAsset;

use Craft;
use craft\base\Element;
use craft\base\ElementContainerFieldInterface;
use craft\base\ElementInterface;
use craft\base\Field;
use craft\base\NestedElementInterface;
use craft\base\PreviewableFieldInterface;
use craft\console\controllers\McpController as ConsoleMcpController;
use craft\controllers\McpController;
use craft\elements\Asset;
use craft\elements\ElementCollection;
use craft\elements\Entry;
use craft\elements\User;
use craft\elements\conditions\ElementConditionInterface;
use craft\elements\db\ElementQueryInterface;
use craft\fields\Matrix;
use craft\fields\conditions\EmptyFieldConditionRule;
use craft\helpers\Cp;
use craft\helpers\ElementHelper;
use craft\helpers\Html;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\mcp\McpOutputContext;
use craft\models\FieldLayout;
use craft\validators\ArrayValidator;

use yii\base\InvalidConfigException;

use GraphQL\Type\Definition\Type;
use Mcp\Exception\ToolCallException;
use LogicException;
use Throwable;
use WeakMap;

class VizyField extends Field implements PreviewableFieldInterface, McpOutputField, InputSchemaField
{
    // Static Methods
    // =========================================================================

    public static function displayName(): string
    {
        return Craft::t('vizy', 'Vizy');
    }

    public static function icon(): string
    {
        return '@verbb/vizy/icon-mask.svg';
    }

    public static function phpType(): string
    {
        return CanonicalVizyDocument::class;
    }

    private static function _recursiveImplode(array $array, string $glue = ',', bool $include_keys = false, bool $trim_all = false): string
    {
        $glued_string = '';

        // Recursively iterates array and adds key/value to glued string
        array_walk_recursive($array, function($value, $key) use ($glue, $include_keys, &$glued_string) {
            $include_keys && $glued_string .= $key . $glue;
            $glued_string .= $value . $glue;
        });

        // Removes last $glue from string
        $glue !== '' && $glued_string = substr($glued_string, 0, -strlen($glue));

        // Trim ALL whitespace
        $trim_all && $glued_string = preg_replace("/(\s)/ixsm", '', $glued_string);

        return (string)$glued_string;
    }


    // Constants
    // =========================================================================

    public const EVENT_REGISTER_LINK_OPTIONS = 'registerLinkOptions';

    public const MODE_COMBINED = 'combined';
    public const MODE_BLOCKS = 'blocks';
    public const MODE_RICH_TEXT = 'richText';
    public const ROOT_CONTENT_RICH = 'rich';
    public const ROOT_CONTENT_BLOCKS = 'blocks';
    public const BLOCK_PICKER_DISPLAY_BOTH = 'both';
    public const BLOCK_PICKER_DISPLAY_LIST = 'list';
    public const BLOCK_PICKER_DISPLAY_GRID = 'grid';

    private const CARD_PREVIEW_LIMIT = 256;


    // Traits
    // =========================================================================

    use VizyFieldConfigDeprecations;
    use VizyFieldLegacySettingsDeprecations;
    use VizyFieldPluginDeprecations;
    use VizyFieldPurifierDeprecations;


    // Properties
    // =========================================================================

    /**
     * How many promoted Matrix rows are being checked, so their own Vizy fields
     * are judged as promoted draft content too.
     */
    private static int $_promotedRowDepth = 0;

    /**
     * The source site for each Block projection validated within a copy of a
     * field in another site, so its Hosted Vizy fields get the same source.
     */
    private static ?WeakMap $_blockSourceSiteIds = null;

    public string|array|null $availableVolumes = '*';
    public string|array|null $availableTransforms = '*';
    public bool $showUnpermittedVolumes = false;
    public bool $showUnpermittedFiles = false;
    public string $defaultTransform = '';
    public ?string $defaultUploadLocationSource = null;
    public bool $trimEmptyParagraphs = true;
    public bool $pasteAsPlainText = false;
    public int $initialRows = 7;
    public ?int $minBlocks = null;
    public ?int $maxBlocks = null;
    /**
     * When true, Block ⋯ → Delete asks for confirmation. Off by default —
     * Delete is already an explicit menu action; a second prompt is opt-in.
     */
    public bool $confirmBlockDeletion = false;
    /**
     * Suppresses root Block insertion without discarding allowances, so the
     * "Rich Text Only" editor mode round-trips losslessly. See getEditorMode().
     */
    public bool $richTextOnly = false;
    public array $linkSettings = ['text', 'newWindow', 'site', 'title', 'classes'];
    /**
     * Ordered field-local presentation groups referencing global Block Type UIDs.
     *
     * `blockTypeUids` is the full ordered membership. `disabledBlockTypeUids` is a
     * subset that authors may not insert; membership is kept separate from
     * availability so toggling a Block Type off never loses its group placement or
     * ordering, and never invalidates existing authored content of that type.
     */
    public array $blockTypePickerGroups = [];
    /**
     * Field-local insertion conditions keyed by global Block Type UID.
     *
     * Existing Blocks remain allowed when these conditions stop matching; the
     * conditions govern only creation of a new instance in this field.
     */
    public array $blockTypeAvailabilityConditions = [];
    public string $blockPickerDisplay = self::BLOCK_PICKER_DISPLAY_BOTH;
    public string $defaultBlockPickerView = self::BLOCK_PICKER_DISPLAY_LIST;
    public bool $showBlockSearch = true;
    public string $editorConfig = 'standard';
    public string $rootContentType = self::ROOT_CONTENT_RICH;


    // Public Methods
    // =========================================================================

    /**
     * Presentation projection over the stored root policy.
     *
     * `rootContentType` is locked to `rich` or `blocks`, so "Rich Text
     * Only" is not a third stored policy — it is `rich` plus `richTextOnly`,
     * which suppresses root Block insertion while leaving the configured
     * allowances untouched so switching modes is lossless.
     */
    public function getEditorMode(): string
    {
        if ($this->rootContentType === self::ROOT_CONTENT_BLOCKS) {
            return self::MODE_BLOCKS;
        }

        return $this->richTextOnly ? self::MODE_RICH_TEXT : self::MODE_COMBINED;
    }

    public function setEditorMode(string $value): void
    {
        // Also the Vizy 3 promotion path: a legacy `editorMode` setting maps
        // straight onto the canonical pair.
        match ($value) {
            self::MODE_BLOCKS => [$this->rootContentType, $this->richTextOnly] = [self::ROOT_CONTENT_BLOCKS, false],
            self::MODE_RICH_TEXT => [$this->rootContentType, $this->richTextOnly] = [self::ROOT_CONTENT_RICH, true],
            default => [$this->rootContentType, $this->richTextOnly] = [self::ROOT_CONTENT_RICH, false],
        };
    }

    public function __construct($config = [])
    {
        foreach (['linkSettings', 'availableVolumes', 'availableTransforms'] as $setting) {
            if (($config[$setting] ?? null) === '') {
                $config[$setting] = [];
            }
        }

        // Remove unused settings
        unset($config['columnType']);
        // Transient field-settings POST payload for global Block Types; not a field attribute.
        unset($config['vizyBlockTypes']);
        // Vizy 3 Block picker hover/click behaviour — unused in Vizy 4 UI.
        unset($config['blockTypeBehaviour']);

        // Craft hydrates Vizy 3 settings before promotion can replace them. This
        // supported upgrade path must not report direct use of a deprecated API.
        $this->_loadingLegacySettings = true;

        try {
            parent::__construct($config);
        } finally {
            $this->_loadingLegacySettings = false;
        }
    }

    public function getSettings(): array
    {
        $settings = parent::getSettings();

        // Project Config removes empty arrays. Preserve an explicit selection
        // of none instead of reloading the property's default selection.
        foreach (['linkSettings', 'availableVolumes', 'availableTransforms'] as $setting) {
            if ($settings[$setting] === []) {
                $settings[$setting] = '';
            }
        }

        return $settings;
    }

    public function isValueEmpty(mixed $value, ElementInterface $element): bool
    {
        $isValueEmpty = parent::isValueEmpty($value, $element);

        // Empty / blank-paragraph documents count as empty for Craft’s isValueEmpty.
        if ($value instanceof CanonicalVizyDocument) {
            $isValueEmpty = $isValueEmpty || $value->isEmpty();
        }

        return $isValueEmpty;
    }

    public function getSettingsHtml(): ?string
    {
        $view = Craft::$app->getView();
        $view->registerAssetBundle(FieldSettingsAsset::class);

        $volumeOptions = [];

        foreach (Craft::$app->getVolumes()->getAllVolumes() as $volume) {
            $volumeOptions[] = [
                'label' => Html::encode($volume->name),
                'value' => $volume->uid,
            ];
        }

        $transformOptions = [];

        foreach (Craft::$app->getImageTransforms()->getAllTransforms() as $transform) {
            $transformOptions[] = [
                'label' => Html::encode($transform->name),
                'value' => $transform->uid,
            ];
        }

        $sourceOptions = $this->_getSourceOptions();

        $uploadLocationWarning = $sourceOptions === []
            ? Craft::t('app', 'No volumes exist yet.')
            : null;

        $volumeOptionsWarning = $volumeOptions === []
            ? Craft::t('app', 'No volumes exist yet.')
            : null;

        $transformOptionsWarning = $transformOptions === []
            ? Craft::t('app', 'No image transforms exist yet.')
            : null;

        $pickerGroups = $this->_getBlockGroupsForSettings();
        $blockTypeOptions = array_map(
            static fn(BlockType $type) => [
                'label' => "{$type->name} ({$type->handle})",
                'value' => $type->uid,
            ],
            Vizy::$plugin->getBlockTypes()->getAllBlockTypes(),
        );
        $knownOptionUids = array_column($blockTypeOptions, 'value');

        foreach ($pickerGroups as $group) {
            foreach ($group['blockTypeUids'] as $uid) {
                if (!in_array($uid, $knownOptionUids, true)) {
                    $blockTypeOptions[] = ['label' => "Missing: {$uid}", 'value' => $uid];
                    $knownOptionUids[] = $uid;
                }
            }
        }

        $editorConfigOptions = Vizy::$plugin->getEditorConfigs()->getOptions();

        if ($this->editorConfig !== '' && !in_array($this->editorConfig, array_column($editorConfigOptions, 'value'), true)) {
            $editorConfigOptions[] = [
                'label' => Craft::t('vizy', 'Missing: {id}', ['id' => $this->editorConfig]),
                'value' => $this->editorConfig,
            ];
        }

        $referencedUids = [];

        foreach ($pickerGroups as $group) {
            foreach ($group['blockTypeUids'] as $uid) {
                $referencedUids[$uid] = true;
            }
        }

        // The configurator only ever presents summaries. Global Block Type
        // editing happens in a slideout against vizy/block-types/edit, so the
        // field settings form never embeds or submits global schema.
        $summarize = static fn(BlockType $type): array => [
            'uid' => $type->uid,
            'name' => $type->name,
            'handle' => $type->handle,
            'icon' => is_string($type->icon) ? $type->icon : null,
            'iconSvg' => Vizy::$plugin->getIcons()->blockTypeIconSvg($type->icon),
            'color' => $type->color,
            'template' => $type->template,
        ];

        $availableBlockTypes = [];
        $blockTypeSummaries = [];

        foreach (Vizy::$plugin->getBlockTypes()->getAllBlockTypes() as $type) {
            $availableBlockTypes[] = $summarize($type);

            if (isset($referencedUids[$type->uid])) {
                $blockTypeSummaries[$type->uid] = $summarize($type);
            }
        }

        // Unchanged missing references stay visible and submit as-is.
        foreach (array_keys($referencedUids) as $uid) {
            if (!isset($blockTypeSummaries[$uid])) {
                $blockTypeSummaries[$uid] = [
                    'uid' => $uid,
                    'name' => Craft::t('vizy', 'Missing: {uid}', ['uid' => $uid]),
                    'handle' => '',
                    'icon' => null,
                    'iconSvg' => null,
                    'color' => null,
                    'template' => null,
                    'missing' => true,
                ];
            }
        }

        // Craft's native condition builders remain outside the Lit-managed
        // configurator DOM so their HTMX state and registered scripts survive
        // row reorders. Each type the field uses (including an unchanged missing
        // reference) gets a panel, which keeps its stored conditions posting while
        // a referenced global type is unavailable. Only these types can have stored
        // conditions, since saving drops the rest. A type picked in the
        // configurator before saving fetches its panel from
        // `vizy/field/availability-panel`, so the page doesn't carry two builders
        // for every global type.
        $availabilityConditionPanels = [];

        if (Craft::$app->getRequest() instanceof \craft\web\Request) {
            foreach ($blockTypeSummaries as $summary) {
                $availabilityConditionPanels[] = $this->getBlockTypeAvailabilityPanel($summary['uid'], $summary['name']);
            }
        }

        return $view->renderTemplate('vizy/field/settings', [
            'field' => $this,
            'editorMode' => $this->getEditorMode(),
            'editorConfigOptions' => $editorConfigOptions,
            'pickerGroupsInputName' => $view->namespaceInputName('blockTypePickerGroups'),
            'configuratorInitial' => [
                'groups' => $pickerGroups,
                'blockTypes' => $blockTypeSummaries,
                'availableBlockTypes' => $availableBlockTypes,
            ],
            'availabilityConditionPanels' => $availabilityConditionPanels,
            // The namespace these settings render in, so a panel fetched later posts with them.
            'availabilityPanelNamespace' => $view->getNamespace(),
            'volumeOptions' => $volumeOptions,
            'sourceOptions' => $sourceOptions,
            'transformOptions' => $transformOptions,
            'uploadLocationWarning' => $uploadLocationWarning,
            'volumeOptionsWarning' => $volumeOptionsWarning,
            'transformOptionsWarning' => $transformOptionsWarning,
            'defaultTransformOptions' => [
                ...[
                    [
                        'label' => Craft::t('vizy', 'No transform'),
                        'value' => null,
                    ],
                ], ...$transformOptions,
            ],
        ]);
    }

    /**
     * The user and Entry condition builders for one Block Type's availability in this field, as
     * rendered in its settings. The settings page renders these for the types it uses, and
     * `vizy/field/availability-panel` renders one for a type picked before the field is saved.
     */
    public function getBlockTypeAvailabilityPanel(string $uid, string $name): array
    {
        $config = $this->blockTypeAvailabilityConditions[$uid] ?? [];

        $userCondition = $this->_availabilityCondition($config['userCondition'] ?? null)
            ?? User::createCondition();
        $userCondition->mainTag = 'div';
        $userCondition->id = "vizy-block-user-condition-{$uid}";
        $userCondition->name = "blockTypeAvailabilityConditions[{$uid}][userCondition]";
        $userCondition->forProjectConfig = true;

        $elementCondition = $this->_availabilityCondition($config['elementCondition'] ?? null)
            ?? Entry::createCondition();
        $elementCondition->mainTag = 'div';
        $elementCondition->id = "vizy-block-entry-condition-{$uid}";
        $elementCondition->name = "blockTypeAvailabilityConditions[{$uid}][elementCondition]";
        $elementCondition->forProjectConfig = true;

        return [
            'uid' => $uid,
            'name' => $name,
            'userConditionHtml' => Cp::fieldHtml($userCondition->getBuilderHtml(), [
                'label' => Craft::t('app', 'Current User Condition'),
                'instructions' => Craft::t('vizy', 'Only allow this block type to be inserted by users who match the following rules.'),
            ]),
            'elementConditionHtml' => Cp::fieldHtml($elementCondition->getBuilderHtml(), [
                'label' => Craft::t('vizy', 'Entry Condition'),
                'instructions' => Craft::t('vizy', 'Only allow this block type to be inserted when editing entries that match the following rules.'),
            ]),
        ];
    }

    public function normalizeValue(mixed $value, ?ElementInterface $element = null): CanonicalVizyDocument
    {
        // Craft's MCP tools set the document a client sent, which can key Block fields by handle.
        // Hosted fields are translated along with the document that contains them.
        if (is_array($value) && $element && !$element instanceof Block && $this->_isMcpRequest()) {
            try {
                return Vizy::$plugin->getDocuments()->normalizeValue(DocumentInput::translate($value, $this), $element, $this);
            } catch (InvalidDocumentException $exception) {
                // Craft only shows the client the message of a tool call exception.
                throw new ToolCallException($exception->getMessage(), 0, $exception);
            }
        }

        return $element
            ? Vizy::$plugin->getDocuments()->normalizeValue($value, $element, $this)
            : Vizy::$plugin->getDocuments()->normalizeDetached($value);
    }

    public function normalizeValueFromRequest(mixed $value, ?ElementInterface $element): mixed
    {
        $document = $this->normalizeValue($value, $element);

        if (!$element) {
            return $document;
        }

        // Craft ignores submitted values for fields the user can't see or edit, so do the same for Block fields.
        $document = BlockFieldEditability::filterRequestValue($document, $element->getFieldValue($this->handle), $element, $this);
        $document = $this->_detachSavedAsNew($document, $element);

        // Matrix rows in Blocks get the same per-user filtering when they're saved, but only for submitted
        // content. Content set in code keeps every field, as Craft's own Matrix fields do.
        $envelope = $document->toArray();
        $envelope['attrs']['_fromRequest'] = true;

        return $this->normalizeValue($envelope, $element);
    }

    public function serializeValue(mixed $value, ?ElementInterface $element = null): mixed
    {
        if ($value instanceof CanonicalVizyDocument) {
            return Vizy::$plugin->getDocuments()->serializeValue($value);
        }

        return $value;
    }

    public function serializeValueForDb(mixed $value, ElementInterface $element): mixed
    {
        if ($value instanceof CanonicalVizyDocument) {
            // Craft calls general serialization during reads and copies too.
            // Only this hook runs while persisting the owner's content row.
            $value = $value->recontextualize($element, $this);
            Vizy::$plugin->getContentVersions()->check($element, $this, $value->toArray()['attrs']['_storageToken'] ?? null);
            Vizy::$plugin->getSemanticReferences()->assertAuthorized(
                $value,
                Vizy::$plugin->getContentBaselines()->document($element, $this),
                $this->_referenceSourceSiteId($element),
            );
            $serialized = Vizy::$plugin->getDocuments()->serializeForPersistence($value);
            // After-save acknowledgements and upload finalization must observe
            // the exact snapshot written to the content row, including anchor UIDs.
            $stored = Vizy::$plugin->getDocuments()->normalizeValue($serialized, $element, $this);
            $element->setFieldValue($this->handle, $stored);

            // Craft's `:empty:` and "is empty" filters only match a missing value, so a
            // document with no content at all is stored as null, as Craft's own fields
            // do. Blank paragraphs are authored content and are stored as they are.
            return $stored->content()->nodes() === [] ? null : $serialized;
        }

        return parent::serializeValueForDb($value, $element);
    }

    /** Hyper persists the whole subtree as JSON within its real owner's transaction. */
    public function serializeValueForEmbeddedOwner(mixed $value, ElementInterface $owner): mixed
    {
        $document = $this->normalizeValue($value, $owner);
        Vizy::$plugin->getContentVersions()->check($owner, $this, $document->toArray()['attrs']['_storageToken'] ?? null);
        Vizy::$plugin->getSemanticReferences()->assertAuthorized($document, Vizy::$plugin->getContentBaselines()->document($owner, $this));
        $canonical = $document->toArray();
        $visit = function(array &$nodes, string $path = 'content') use (&$visit, $document): void {
            foreach ($nodes as $index => &$node) {
                if (($node['type'] ?? null) === 'vizyBlock') {
                    $block = $document->blockFromNode($node, $path . '.' . $index);

                    if ($block->blockType()?->getFieldLayout()) {
                        $slots = \verbb\hyper\services\EmbeddedFields::serialize($document->blockElement($block));
                        $node['attrs']['fieldSlots'] = [...$node['attrs']['fieldSlots'], ...$slots];
                    }
                }

                if (isset($node['content'])) {
                    $visit($node['content'], $path . '.' . $index . '.content');
                }
            }
        };
        $visit($canonical['content']);
        Vizy::$plugin->getEditorAcknowledgements()->stageEmbedded($owner, $this, $document);
        $serialized = Vizy::$plugin->getDocuments()->serializeValue($this->normalizeValue($canonical, $owner));
        // Derivative copies must not inherit this editor's submission token.
        // Keep the containing link and its validation scenario intact.
        $owner->setFieldValue($this->handle, $this->normalizeValue($serialized, $owner));

        return $serialized;
    }

    public function afterEmbeddedOwnerSave(mixed $value, ElementInterface $owner): void
    {
        $root = \verbb\vizy\helpers\EmbeddedOwners::scope($owner)['owner'] ?? null;

        if ($root) {
            Vizy::$plugin->getEditorAcknowledgements()->collectEmbedded($root);
        }
    }

    /**
     * Craft 5.12.1+ returns this to MCP clients in place of the stored JSON. See DocumentOutput.
     */
    public function getMcpValue(mixed $value, ElementInterface $element, McpOutputContext $context): mixed
    {
        if (!$value instanceof CanonicalVizyDocument) {
            $value = $this->normalizeValue($value, $element);
        }

        if ($value->isEmpty()) {
            return null;
        }

        return (new DocumentOutput($context))->document($value);
    }

    /**
     * Craft 5.12+ validates MCP writes against this. See DocumentInputSchema.
     */
    public function getInputSchema(): array
    {
        return DocumentInputSchema::forField($this);
    }

    public function getElementConditionRuleType(): array|string|null
    {
        return EmptyFieldConditionRule::class;
    }

    public function getStaticHtml(mixed $value, ElementInterface $element): string
    {
        $view = Craft::$app->getView();

        $view->registerAssetBundle(VizyAsset::class);

        if (!$value instanceof CanonicalVizyDocument) {
            $value = $this->normalizeValue($value, $element);
        }

        return Html::tag('div', (string)$value->render() ?: '&nbsp;', [
            'class' => 'text vizy-static',
        ]);
    }

    public function getPreviewHtml(mixed $value, ElementInterface $element): string
    {
        return Html::encode($this->_previewText($value, $element) ?? '');
    }

    public function previewPlaceholderHtml(mixed $value, ?ElementInterface $element): string
    {
        if ($value === null && $element === null) {
            return Html::encode(Craft::t('vizy', 'A short preview of your Vizy content will appear here.'));
        }

        if ($value === null) {
            $value = $element->getFieldValue($this->handle);
        }

        return Html::encode($this->_previewText($value, $element) ?? '');
    }

    public function beforeSave(bool $isNew): bool
    {
        if (!parent::beforeSave($isNew)) {
            return false;
        }

        // Canonical fields only store UID references. Global Block Type schema is
        // saved exclusively through services\BlockTypes via the CP screen, so a
        // field save can never mutate global schema as a side effect.
        $groups = [];

        foreach ($this->blockTypePickerGroups as $group) {
            $uids = array_values(array_filter(
                array_map('strval', $group['blockTypeUids'] ?? []),
                static fn(string $uid) => $uid !== '',
            ));

            if ($uids !== []) {
                // Disabled entries are only meaningful as a subset of membership, so
                // drop any that no longer reference UID in this group.
                $disabled = array_values(array_intersect(
                    array_map('strval', $group['disabledBlockTypeUids'] ?? []),
                    $uids,
                ));
                $groups[] = [
                    'name' => (string)($group['name'] ?? ''),
                    'blockTypeUids' => $uids,
                    'disabledBlockTypeUids' => $disabled,
                ];
            }
        }

        $this->blockTypePickerGroups = $groups;

        $allowed = array_fill_keys($this->getAllowedBlockTypeUids(), true);
        $conditions = [];

        foreach ($this->blockTypeAvailabilityConditions as $uid => $config) {
            if (!is_string($uid) || !isset($allowed[$uid]) || !is_array($config)) {
                continue;
            }

            $normalized = [];

            foreach (['userCondition', 'elementCondition'] as $key) {
                if ($condition = $this->_availabilityCondition($config[$key] ?? null)) {
                    if ($condition->getConditionRules()) {
                        $normalized[$key] = $condition->getConfig();
                    }
                }
            }

            if ($normalized !== []) {
                $conditions[$uid] = $normalized;
            }
        }

        $this->blockTypeAvailabilityConditions = $conditions;

        return true;
    }

    public function beforeElementSave(ElementInterface $element, bool $isNew): bool
    {
        if (!$this->_validatePromotedSiteCopy($element)) {
            return false;
        }

        // Craft's MCP tools set field values directly rather than from a request, so Block
        // fields the user can't see or edit would otherwise be saved as sent.
        if ($this->_isMcpRequest() && !$element->propagating && $element->isFieldDirty($this->handle)) {
            $document = $element->getFieldValue($this->handle);

            if ($document instanceof CanonicalVizyDocument) {
                $stored = Vizy::$plugin->getContentBaselines()->document($element, $this) ?? CanonicalVizyDocument::empty($element, $this);
                $element->setFieldValue($this->handle, BlockFieldEditability::filterRequestValue($document, $stored, $element, $this));
            }
        }

        Vizy::$plugin->getContentRecovery()->captureSave($element, $this);

        // Craft uses duplication internally for drafts, revisions, and restores.
        // Only a true canonical-owner duplicate receives new document identity.
        if (
            $element->duplicateOf
            && !$element->duplicateOf->getIsDerivative()
            && $element->getIsCanonical()
            && !$element->updatingFromDerivative
        ) {
            $document = $element->getFieldValue($this->handle);

            if ($document instanceof CanonicalVizyDocument) {
                $element->setFieldValue(
                    $this->handle,
                    // Craft has already rebound the cloned field value to the
                    // destination. Resolve stored Matrix rows against the trusted
                    // source owner before replacing the block identities.
                    Vizy::$plugin->getMultisiteDocuments()->duplicateForCraftOwner(
                        $document->recontextualize($element->duplicateOf, $this),
                        $element,
                    ),
                );
            }
        }

        return parent::beforeElementSave($element, $isNew);
    }

    public function afterElementSave(ElementInterface $element, bool $isNew): void
    {
        parent::afterElementSave($element, $isNew);
        Vizy::$plugin->getEditorAcknowledgements()->collectEmbedded($element);

        $document = $element->getFieldValue($this->handle);

        if ($document instanceof CanonicalVizyDocument) {
            // Field hooks run inside Craft's owner transaction. Register the
            // exact immutable scope; the public outermost DB commit event is
            // the only seam allowed to execute file moves.
            Vizy::$plugin->getAssetUploads()->defer($element, $this, $document);
            Vizy::$plugin->getEditorAcknowledgements()->collect($element, $this, $document);
        }
    }

    public function afterElementPropagate(ElementInterface $element, bool $isNew): void
    {
        parent::afterElementPropagate($element, $isNew);
        Vizy::$plugin->getContentRecovery()->endSave($element, $this);

        // Run once per owner after all localized content has been persisted,
        // still within Craft's save transaction. Hosted fields are visited by
        // their containing document rather than as separate synthetic owners.
        foreach ($element->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            if ($field instanceof self) {
                if ($field->id === $this->id && $field->handle === $this->handle) {
                    Vizy::$plugin->getAnchors()->gcOrphans($element);
                }

                break;
            }
        }
    }

    public function propagateValue(ElementInterface $from, ElementInterface $to): void
    {
        $source = $from->getFieldValue($this->handle);

        if (!$source instanceof CanonicalVizyDocument) {
            $source = $this->normalizeValue($source, $from);
        }

        // Craft clones the source over the target when propagateAll is active.
        // Reload through the public Elements API before applying localized slots.
        $targetOwner = $to;

        if ($from->propagateAll && $to->id) {
            $criteria = [];

            if ($to->getIsDraft()) {
                $criteria['draftId'] = $to->draftId;
            } elseif ($to->getIsRevision()) {
                $criteria['revisionId'] = $to->revisionId;
            }

            $targetOwner = Craft::$app->getElements()->getElementById(
                (int)$to->id,
                $to::class,
                $to->siteId,
                $criteria,
            ) ?? $to;
        }

        $target = $targetOwner->getFieldValue($this->handle);

        if (!$target instanceof CanonicalVizyDocument) {
            $target = $this->normalizeValue($target, $targetOwner);
        }

        if ($target->owner() !== $to) {
            $target = $target->recontextualize($to, $this);
        }

        // Translated content normally stays with its own site. A fresh element
        // has none to protect yet, and Craft only asks for required values when
        // the target site's value is empty, so both copy the whole source the
        // same way Craft's own fields do.
        $ignoreTranslation = ($from->propagateAll && $from->getIsFresh())
            || ($from->propagateRequired && $this->layoutElement?->required && $this->isValueEmpty($target, $to));

        $to->setFieldValue(
            $this->handle,
            Vizy::$plugin->getMultisiteDocuments()->mergeForCraftPropagation($source, $target, $ignoreTranslation),
        );
    }

    public function getBlockTypeById($blockTypeId)
    {
        return is_numeric($blockTypeId)
            ? Vizy::$plugin->getBlockTypes()->getBlockTypeById((int)$blockTypeId)
            : null;
    }

    public function getBlockTypeByIdOrHandle(string|int $blockTypeId): ?BlockType
    {
        $type = is_int($blockTypeId) || ctype_digit((string)$blockTypeId)
            ? Vizy::$plugin->getBlockTypes()->getBlockTypeById((int)$blockTypeId)
            : Vizy::$plugin->getBlockTypes()->getBlockTypeByUid((string)$blockTypeId)
                ?? Vizy::$plugin->getBlockTypes()->getBlockTypeByHandle((string)$blockTypeId);

        return $type && $this->allowsBlockTypeUid((string)$type->uid) ? $type : null;
    }

    public function getBlockTypes(): array
    {
        return $this->getAllowedBlockTypes();
    }

    /**
     * Every Block Type UID this field references, including field-locally disabled
     * ones. This is the permission/validation surface: an author who disables a
     * Block Type must still be able to open and validate Blocks already authored
     * with it.
     */
    public function getAllowedBlockTypeUids(): array
    {
        $uids = [];

        foreach ($this->blockTypePickerGroups as $group) {
            foreach ($group['blockTypeUids'] ?? [] as $uid) {
                $uids[] = (string)$uid;
            }
        }

        return $uids;
    }

    /**
     * The subset authors may actually insert. Insertion surfaces use this;
     * permission and validation use `getAllowedBlockTypeUids()`.
     */
    public function getInsertableBlockTypeUids(?ElementInterface $owner = null): array
    {
        if ($this->richTextOnly) {
            return [];
        }

        $disabled = $this->getDisabledBlockTypeUids();

        $uids = array_values(array_filter(
            $this->getAllowedBlockTypeUids(),
            static fn(string $uid) => !in_array($uid, $disabled, true),
        ));

        if ($owner === null) {
            return $uids;
        }

        return array_values(array_filter(
            $uids,
            fn(string $uid) => $this->blockTypeIsAvailableFor($uid, $owner),
        ));
    }

    /**
     * Whether a new Block of this type may be created for the current owner and
     * control-panel user. Existing Blocks are intentionally handled separately.
     */
    public function blockTypeIsAvailableFor(string $uid, ElementInterface $owner): bool
    {
        $owner = \verbb\vizy\helpers\EmbeddedOwners::scope($owner)['owner'] ?? $owner;

        while ($owner instanceof Block) {
            try {
                $owner = $owner->getOwner();
            } catch (\LogicException) {
                return false;
            }
        }

        $config = $this->blockTypeAvailabilityConditions[$uid] ?? null;

        if (!is_array($config)) {
            return true;
        }

        if (isset($config['elementCondition'])) {
            if (!$owner instanceof Entry) {
                return false;
            }

            $condition = $this->_availabilityCondition($config['elementCondition']);

            if (!$condition || !$condition->matchElement($owner)) {
                return false;
            }
        }

        if (isset($config['userCondition'])) {
            $condition = $this->_availabilityCondition($config['userCondition']);
            $matches = $condition && array_filter(
                $this->_availabilityUsers($owner),
                static fn(User $user) => $condition->matchElement($user),
            );

            if (!$matches) {
                return false;
            }
        }

        return true;
    }

    public function getDisabledBlockTypeUids(): array
    {
        $uids = [];

        foreach ($this->blockTypePickerGroups as $group) {
            foreach ($group['disabledBlockTypeUids'] ?? [] as $uid) {
                $uids[] = (string)$uid;
            }
        }

        return $uids;
    }

    public function getAllowedBlockTypes(): array
    {
        $types = [];

        foreach ($this->getAllowedBlockTypeUids() as $uid) {
            if ($type = Vizy::$plugin->getBlockTypes()->getBlockTypeByUid($uid)) {
                $types[] = $type;
            }
        }

        return $types;
    }

    public function allowsBlockTypeUid(string $uid): bool
    {
        return in_array($uid, $this->getAllowedBlockTypeUids(), true);
    }

    public function getBlockTypeDiagnostics(): array
    {
        $diagnostics = [];

        foreach ($this->getAllowedBlockTypeUids() as $uid) {
            if (!Vizy::$plugin->getBlockTypes()->getBlockTypeByUid($uid)) {
                $diagnostics[] = ['code' => 'missingAllowedBlockType', 'uid' => $uid];
            }
        }

        return $diagnostics;
    }

    public function getEditorConfigDiagnostics(): array
    {
        return Vizy::$plugin->getEditorConfigs()->getFieldDiagnostics($this);
    }

    /**
     * @internal Migration provenance supplies this immutable map.
     */
    public function getLegacySchemaMap(): ?array
    {
        return is_string($this->uid) && $this->uid !== ''
            ? Vizy::$plugin->getLegacySchemaMaps()->getSchemaMap($this->uid)
            : null;
    }

    public function getContentGqlType(): Type|array
    {
        // Field-scoped so Block Type unions match this field’s allowances.
        return VizyDocumentType::getType($this);
    }

    public function getElementValidationRules(): array
    {
        // Draft saves and Craft's snapshot duplication (drafts, revisions) run at
        // SCENARIO_ESSENTIALS, which skips Vizy's authoring policy. Craft also
        // publishes drafts at essentials (GraphQL publishDraft, or duplicating a
        // provisional draft), so the policy runs there whenever draft content
        // becomes canonical. It runs for a disabled nested entry too, which Craft
        // validates at essentials along with its owner.
        return [
            [
                'validateBlocks',
                'on' => [Element::SCENARIO_DEFAULT, Element::SCENARIO_LIVE],
                'skipOnEmpty' => false,
            ],
            [
                'validateBlocks',
                'on' => [Element::SCENARIO_ESSENTIALS],
                'skipOnEmpty' => false,
                'when' => fn(ElementInterface $element): bool => !$element->propagating
                    && ($this->_isPromotingDraftContent($element) || $this->_isDisabledNestedEntry($element)),
            ],
            [
                fn(ElementInterface $element) => $this->_validateOtherSitesInPlace($element),
                'on' => [Element::SCENARIO_ESSENTIALS],
                'skipOnEmpty' => false,
                'when' => fn(ElementInterface $element): bool => $this->_isPublishedInPlace($element),
            ],
        ];
    }

    public function validateBlocks(
        ElementInterface $element,
        ?CanonicalVizyDocument $trustedBaseline = null,
        ?int $sourceSiteId = null,
    ): void {
        $scenario = $element->getScenario();
        $value = $element->getFieldValue($this->handle);

        if (!$value instanceof CanonicalVizyDocument) {
            return;
        }

        $baseline = $trustedBaseline ?? Vizy::$plugin->getContentBaselines()->document($element, $this);

        $sourceSiteId ??= $this->_referenceSourceSiteId($element);

        foreach (Vizy::$plugin->getSemanticReferences()->violations($value, $baseline, $sourceSiteId) as $violation) {
            $element->addError($this->handle, $violation);
        }

        foreach (Vizy::$plugin->getEditorManifests()->validateCapabilities($value, $this, $baseline) as $violation) {
            $element->addError(
                $this->handle,
                "New or changed {$violation['kind']} {$violation['name']} is not enabled by Editor Config {$this->editorConfig}.",
            );
        }

        // Root-only policy (min/max, rootContentType). Type allowance + Craft
        // field validation must cover every TipTap-located Block — including
        // layout → column children — not only the document root.
        $rootBlocks = $value->content()->blocks(false, null);
        $allBlocks = $value->content()->blocks(true, null);

        if ($this->rootContentType === self::ROOT_CONTENT_BLOCKS) {
            foreach ($value->content()->nodes() as $node) {
                if (($node['type'] ?? null) !== 'vizyBlock') {
                    $element->addError($this->handle, 'This Vizy field only permits Blocks at its root.');

                    break;
                }
            }
        }

        $seen = [];

        foreach ($allBlocks as $block) {
            if (isset($seen[$block->uid()])) {
                $element->addError($this->handle, "Duplicate Vizy Block UID: {$block->uid()}.");
            }

            $seen[$block->uid()] = true;
        }

        foreach ($allBlocks as $block) {
            if (!$this->allowsBlockTypeUid($block->blockTypeUid())) {
                $element->addError(
                    $this->handle,
                    "Block Type {$block->blockTypeUid()} is not allowed in this Vizy field.",
                );
            }
        }

        // Availability conditions are insertion policy, not destructive content
        // policy. A saved Block keeps working after its owner/user stops matching;
        // a duplicate, pasted Block, or type change has a new identity/type pair
        // and must satisfy the current policy.
        $baselineTypes = [];
        $baselineBlocks = [];

        foreach ($baseline?->content()->blocks(true, null) ?? [] as $block) {
            $baselineTypes[$block->uid()] = $block->blockTypeUid();
            $baselineBlocks[$block->uid()] = $block;
        }

        $insertableBlockTypeUids = $this->getInsertableBlockTypeUids($element);

        foreach ($allBlocks as $block) {
            $uid = $block->uid();
            $typeUid = $block->blockTypeUid();

            if (
                $this->allowsBlockTypeUid($typeUid)
                && !in_array($typeUid, $insertableBlockTypeUids, true)
                && ($baselineTypes[$uid] ?? null) !== $typeUid
            ) {
                $element->addError(
                    $this->handle,
                    "Block Type {$typeUid} is not available for this entry or user.",
                );
            }
        }

        // Block counts are completeness rules, like a Matrix field's min/max, so
        // essentials validation (disabled Blocks and their nested content) skips them.
        if ($scenario !== Element::SCENARIO_ESSENTIALS && ($this->minBlocks !== null || $this->maxBlocks !== null)) {
            $arrayValidator = new ArrayValidator([
                'min' => $this->minBlocks,
                'max' => $this->maxBlocks,
                'tooFew' => $this->minBlocks ? Craft::t('app', '{attribute} should contain at least {min, number} {min, plural, one{block} other{blocks}}.', [
                    'attribute' => Craft::t('site', $this->name),
                    'min' => $this->minBlocks, // Need to pass this in now
                ]) : null,
                'tooMany' => $this->maxBlocks ? Craft::t('app', '{attribute} should contain at most {max, number} {max, plural, one{block} other{blocks}}.', [
                    'attribute' => Craft::t('site', $this->name),
                    'max' => $this->maxBlocks, // Need to pass this in now
                ]) : null,
                'skipOnEmpty' => false,
            ]);

            if (!$arrayValidator->validate($rootBlocks, $error)) {
                $element->addError($this->handle, $error);
            }
        }

        $validate = function(
            \verbb\vizy\document\VizyBlock $block,
            bool $ancestorEnabled = true,
            array $ancestorTypeUids = [],
        ) use ($element, $scenario, $baselineTypes, $baselineBlocks, $sourceSiteId): void {
            $enabled = $ancestorEnabled && $block->isEnabled();
            $type = $block->blockType();
            $layout = $type?->getFieldLayout();
            $typeUid = $block->blockTypeUid();

            // Consecutive same-type nesting; a different type resets.
            if (BlockTypes::consecutiveSameTypeDepth($ancestorTypeUids, $typeUid) > BlockTypes::SAME_BLOCK_TYPE_MAX_DEPTH) {
                $element->addError(
                    $this->handle,
                    "Block Type {$typeUid} exceeds the maximum same-type nesting depth of "
                    . BlockTypes::SAME_BLOCK_TYPE_MAX_DEPTH . '.',
                );
            }

            // Disabled Blocks, and every Block during essentials validation, only
            // check their Hosted Vizy fields' policy, so a layout without one
            // needs no Block projection.
            $policyOnly = !$enabled || $scenario === Element::SCENARIO_ESSENTIALS;

            if ($layout && (!$policyOnly || $this->_layoutHostsVizy($layout))) {
                $blockElement = clone $block->document()->blockElement($block);

                if ($sourceSiteId !== null) {
                    self::$_blockSourceSiteIds ??= new WeakMap();
                    self::$_blockSourceSiteIds[$blockElement] = $sourceSiteId;
                }

                $blockElement->setScenario($scenario);
                $baselineBlock = ($baselineTypes[$block->uid()] ?? null) === $typeUid
                    ? ($baselineBlocks[$block->uid()] ?? null)
                    : null;

                // Hosted fields validate recursively through this ephemeral
                // Block element. Seed each nested field with the corresponding
                // persisted fieldSlots document so preserve-existing capability
                // and availability checks retain their real baseline at every
                // Hosted depth.
                if ($baselineBlock) {
                    foreach ($layout->getCustomFieldElements() as $placement) {
                        $nestedField = $placement->getField();

                        if (!$nestedField instanceof self || !$baselineBlock->hasRawFieldValue($placement->uid)) {
                            continue;
                        }

                        try {
                            $nestedBaseline = $nestedField->normalizeValue(
                                $baselineBlock->rawFieldValue($placement->uid),
                                $blockElement,
                            );

                            if ($nestedBaseline instanceof CanonicalVizyDocument) {
                                Vizy::$plugin->getContentBaselines()->trust($blockElement, $nestedField, $nestedBaseline);
                            }
                        } catch (Throwable) {
                            // A malformed persisted nested value is not a trusted
                            // grandfather baseline; ordinary validation reports it.
                        }
                    }
                }

                if (!$policyOnly) {
                    // The document's read projection deliberately hydrates saved
                    // Matrix content. Validate the submitted rows on a separate
                    // projection without mutating that cached read value.
                    foreach ($layout->getCustomFieldElements() as $placement) {
                        $field = $placement->getField();

                        if ($field instanceof Matrix && $block->hasRawFieldValue($placement->uid)) {
                            $blockElement->setFieldValue($field->handle, MatrixHelper::normalizeContent(
                                $field,
                                $block->rawFieldValue($placement->uid),
                                $blockElement->getMatrixAnchor() ?? $blockElement,
                            ));
                        }
                    }

                    $blockElement->validate();
                } else {
                    // Disabled Blocks, and every Block during essentials validation,
                    // skip Craft field validation, as Craft does for a disabled
                    // nested entry. Their Hosted Vizy content is still saved, so it
                    // must satisfy that field's authoring policy, or it would become
                    // a trusted baseline once the Block is enabled.
                    $blockElement->setScenario(Element::SCENARIO_ESSENTIALS);
                    $blockElement->clearErrors();

                    foreach ($layout->getCustomFieldElements() as $placement) {
                        $field = $placement->getField();

                        if ($field instanceof self) {
                            $field->validateBlocks($blockElement);
                        }
                    }
                }

                if ($blockElement->hasErrors()) {
                    $placements = [];

                    foreach ($layout->getCustomFieldElements() as $placement) {
                        $placements[$placement->getField()->handle] = $placement->uid;
                    }

                    foreach ($blockElement->getErrors() as $attribute => $messages) {
                        $handle = str_starts_with($attribute, 'field:') ? substr($attribute, 6) : $attribute;
                        $placementUid = $placements[$handle] ?? '__block';

                        foreach ($messages as $message) {
                            $element->addError("{$this->handle}.{$block->uid()}.{$placementUid}", $message);
                        }
                    }
                }
            }

            // The Vizy fields on their Matrix rows get the same policy-only check.
            if ($layout && $policyOnly) {
                foreach ($layout->getCustomFieldElements() as $placement) {
                    $field = $placement->getField();

                    if ($field instanceof Matrix && $this->_matrixHostsVizy($field)) {
                        $this->_validatePolicyRows($element, $block, $field, $placement->uid);
                    }
                }
            }
            // TipTap leaf: nested composition is Hosted Vizy in fieldSlots (Craft field validate above).
        };

        // TipTap layout/column wrappers are not Block ancestors for same-type
        // depth — Hosted Vizy nesting advances ancestry via nested field validate.
        foreach ($allBlocks as $block) {
            $validate($block);
        }
    }


    // Protected Methods
    // =========================================================================

    protected function defineRules(): array
    {
        $rules = parent::defineRules();

        $rules[] = [['initialRows', 'minBlocks', 'maxBlocks'], 'integer', 'min' => 0];
        $rules[] = [['rootContentType'], 'in', 'range' => [self::ROOT_CONTENT_RICH, self::ROOT_CONTENT_BLOCKS]];
        $rules[] = [['blockPickerDisplay'], 'in', 'range' => [
            self::BLOCK_PICKER_DISPLAY_BOTH,
            self::BLOCK_PICKER_DISPLAY_LIST,
            self::BLOCK_PICKER_DISPLAY_GRID,
        ]];
        $rules[] = [['defaultBlockPickerView'], 'in', 'range' => [
            self::BLOCK_PICKER_DISPLAY_LIST,
            self::BLOCK_PICKER_DISPLAY_GRID,
        ]];
        $rules[] = [['editorConfig'], 'match', 'pattern' => '/^[a-z][a-z0-9_-]*$/'];
        $rules[] = [['editorConfig'], function(): void {
            Vizy::$plugin->getEditorConfigs()->validateFieldReference($this);
        }];
        $rules[] = [['maxBlocks'], 'compare', 'compareAttribute' => 'minBlocks', 'operator' => '>=', 'when' => fn() => $this->minBlocks !== null && $this->maxBlocks !== null];
        $rules[] = [['blockTypePickerGroups'], function(): void {
            $seen = [];

            foreach ($this->blockTypePickerGroups as $group) {
                if (trim((string)($group['name'] ?? '')) === '') {
                    $this->addError('blockTypePickerGroups', 'Picker group names are required.');
                }

                foreach ($group['blockTypeUids'] ?? [] as $uid) {
                    if (!is_string($uid) || !preg_match('/^[0-9a-f-]{36}$/i', $uid)) {
                        $this->addError('blockTypePickerGroups', 'Picker groups may contain only Block Type UIDs.');
                    } elseif (isset($seen[$uid])) {
                        $this->addError('blockTypePickerGroups', "Block Type UID {$uid} appears more than once.");
                    }

                    $seen[$uid] = true;
                }

                $membership = array_map('strval', $group['blockTypeUids'] ?? []);

                foreach ($group['disabledBlockTypeUids'] ?? [] as $uid) {
                    if (!in_array((string)$uid, $membership, true)) {
                        $this->addError('blockTypePickerGroups', "Disabled Block Type UID {$uid} is not a member of its group.");
                    }
                }
            }
        }];
        $rules[] = [['blockTypeAvailabilityConditions'], function(): void {
            $allowed = array_fill_keys($this->getAllowedBlockTypeUids(), true);

            foreach ($this->blockTypeAvailabilityConditions as $uid => $config) {
                if (!is_array($config)) {
                    $this->addError('blockTypeAvailabilityConditions', "Availability conditions for Block Type {$uid} are invalid.");

                    continue;
                }

                $hasRules = false;

                foreach (['userCondition', 'elementCondition'] as $key) {
                    if (!isset($config[$key])) {
                        continue;
                    }

                    $condition = $this->_availabilityCondition($config[$key]);

                    if (!$condition) {
                        $this->addError('blockTypeAvailabilityConditions', "Availability condition {$key} for Block Type {$uid} is invalid.");
                    } elseif ($condition->getConditionRules()) {
                        $hasRules = true;
                    }
                }

                if (
                    $hasRules
                    && (!is_string($uid) || !preg_match('/^[0-9a-f-]{36}$/i', $uid) || !isset($allowed[$uid]))
                ) {
                    $this->addError('blockTypeAvailabilityConditions', 'Availability conditions must reference a Block Type used by this field.');
                }
            }
        }];

        return $rules;
    }

    protected function inputHtml(mixed $value, ?ElementInterface $element, bool $inline): string
    {
        if (!$value instanceof CanonicalVizyDocument) {
            $value = $element
                ? $this->normalizeValue($value, $element)
                : Vizy::$plugin->getDocuments()->normalizeDetached($value);
        }

        if (!$element) {
            throw new InvalidConfigException('The canonical Vizy editor requires an owner context.');
        }

        // Block host → Hosted Vizy Editor (nested field), not Entry-owned root.
        if ($element instanceof Block) {
            return $this->_hostedInputHtml($value, $element);
        }

        return $this->_rootInputHtml($value, $element);
    }

    protected function searchKeywords(mixed $value, ElementInterface $element): string
    {
        $keywords = parent::searchKeywords($value, $element);

        if ($value instanceof CanonicalVizyDocument) {
            $parts = [];
            // Prose text + Image alt / Link labels / Asset titles from TipTap JSON.
            $this->_collectDocumentSearchParts($value->content()->nodes(), $parts, (int)$element->siteId);

            // Searchable Block FieldLayout fields (Hosted Vizy recurses here when
            // the nested field is searchable — same path as Vizy 3 nested Vizy).
            foreach ($value->blocks(null) as $block) {
                if ($fieldLayout = $block->blockType()?->getFieldLayout()) {
                    foreach ($fieldLayout->getCustomFields() as $field) {
                        if ($field->searchable) {
                            // Nested fields like Matrix read their content from the element they're given,
                            // so pass the Block element that owns the field rather than the parent element.
                            $blockElement = $block->document()->blockElement($block);
                            $parts[] = $field->searchKeywords($blockElement->getFieldValue($field->handle), $blockElement);
                        }
                    }
                }
            }

            $keywords = $parts;
        }

        if (is_array($keywords)) {
            $keywords = trim(self::_recursiveImplode($keywords, ' '));
        }

        return $keywords;
    }


    // Private Methods
    // =========================================================================

    /**
     * A form saved as a new element still names the original's Matrix rows in its Blocks. Rows the
     * editor submitted are saved as they are, and the rest are copied from the original.
     */
    private function _detachSavedAsNew(CanonicalVizyDocument $document, ElementInterface $element): CanonicalVizyDocument
    {
        $source = null;

        foreach (DocumentWalk::blocks($document) as $block) {
            if ($block->matrixAnchorUid() !== null) {
                $source = Vizy::$plugin->getContentVersions()->getSavedAsNewSource($element, $this, $document->toArray()['attrs']['_storageToken'] ?? null);

                break;
            }
        }

        $user = Craft::$app->getUser()->getIdentity();

        // Without a source the user can view, saving reports the rows as unresolved.
        if (!$source || !$user || !Craft::$app->getElements()->canView($source, $user)) {
            return $document;
        }

        $builder = new InternalDocumentBuilder(
            $this->normalizeValue($document->toArray(), $source),
            static fn() => true,
            new DeterministicUidFactory("saved-as-new:{$source->uid}"),
        );

        return $this->normalizeValue($builder->materializeMatrixForIndependentCopy(keepSubmittedRows: true)->commit()->toArray(), $element);
    }

    private function _isMcpRequest(): bool
    {
        // Neither controller exists before Craft 5.12, where `instanceof` is false.
        $controller = Craft::$app->controller;

        return $controller instanceof McpController || $controller instanceof ConsoleMcpController;
    }

    /**
     * Whether an essentials-scenario save turns draft content into canonical
     * content, which never passed this field's authoring policy.
     */
    private function _isPromotingDraftContent(ElementInterface $element): bool
    {
        if (!$element->getIsCanonical() || $element->getIsDraft() || $element->getIsRevision()) {
            return false;
        }

        $baselines = Vizy::$plugin->getContentBaselines();

        // A draft applied through updateCanonicalElement() or duplicated into a
        // new element, including its other-site copies and the Matrix entries
        // Craft carries over with it.
        if ($element->duplicateOf) {
            return $baselines->isDraftContent($element->duplicateOf) && !$baselines->isDraftContent($element);
        }

        // Drafts::removeDraftData() publishes an unpublished draft in place,
        // along with the Matrix entries it validates with the draft.
        return $baselines->isPublishingInPlace($element);
    }

    /**
     * Whether Craft is validating an element at essentials only because it's a
     * disabled nested entry, or inside one, of an owner saved with full
     * validation. Craft then saves it without validation, so its content would
     * become a trusted baseline once the entry is enabled.
     */
    private function _isDisabledNestedEntry(ElementInterface $element): bool
    {
        $entry = $element;
        $disabled = false;
        $seen = [];

        while ($element->getScenario() === Element::SCENARIO_ESSENTIALS) {
            if (
                !$element instanceof NestedElementInterface
                || $element->getIsDraft()
                || $element->getIsRevision()
                || isset($seen[spl_object_id($element)])
            ) {
                return false;
            }

            $seen[spl_object_id($element)] = true;
            $disabled = $disabled || !$element->enabled;

            try {
                $owner = $element->getOwner();
            } catch (Throwable) {
                return false;
            }

            if (!$owner) {
                return false;
            }

            $element = $owner;
        }

        // Craft also validates a nested entry on its own at essentials (resaves,
        // restores, propagation to a new site), with an owner loaded fresh. Draft
        // content is checked when it's published, and on the live check of its
        // draft, so only that live check counts for it here.
        if ($disabled && $element->getScenario() !== Element::SCENARIO_LIVE) {
            return !Vizy::$plugin->getContentBaselines()->isDraftContent($entry);
        }

        return $disabled;
    }

    /**
     * Whether Drafts::removeDraftData() is publishing this element's own rows,
     * rather than a Matrix entry validated along with its owner.
     */
    private function _isPublishedInPlace(ElementInterface $element): bool
    {
        return $element->firstSave && $element->id && !$element->duplicateOf && $this->_isPromotingDraftContent($element);
    }

    /**
     * Drafts::removeDraftData() validates an unpublished draft in one site, then
     * makes every site's row canonical without saving it. Each other-site copy
     * gets the same policy-only check, in the state removeDraftData() gives the
     * copy it validates.
     */
    private function _validateOtherSitesInPlace(ElementInterface $element): void
    {
        $siteIds = [];

        foreach (ElementHelper::supportedSitesForElement($element) as $siteInfo) {
            if ((int)$siteInfo['siteId'] !== (int)$element->siteId) {
                $siteIds[] = (int)$siteInfo['siteId'];
            }
        }

        if (!$siteIds) {
            return;
        }

        $siteElements = $element::find()
            ->id($element->id)
            ->siteId($siteIds)
            ->drafts(null)
            ->provisionalDrafts(null)
            ->status(null)
            ->all();

        foreach ($siteElements as $siteElement) {
            $siteElement->draftId = null;
            $siteElement->detachBehavior('draft');
            $siteElement->firstSave = true;
            $siteElement->setScenario(Element::SCENARIO_ESSENTIALS);
            $this->validateBlocks($siteElement, sourceSiteId: (int)$element->siteId);
            $siteName = $siteElement->getSite()->getName();

            foreach ($siteElement->getErrors() as $attribute => $messages) {
                foreach ($messages as $message) {
                    $element->addError($attribute, "{$siteName}: {$message}");
                }
            }
        }
    }

    /**
     * The site whose save Craft is copying to this element's site, if any.
     * Links that follow the owner's site were chosen there. Craft never
     * propagates a Block projection, so a Block takes its source from the
     * validation that made it, or else from its owner chain.
     */
    private function _referenceSourceSiteId(ElementInterface $element): ?int
    {
        while (true) {
            if (isset(self::$_blockSourceSiteIds[$element])) {
                return self::$_blockSourceSiteIds[$element];
            }

            if ($element->propagating && $element->propagatingFrom) {
                return (int)$element->propagatingFrom->siteId;
            }

            if (!$element instanceof Block) {
                return null;
            }

            try {
                $element = $element->getOwner();
            } catch (LogicException) {
                return null;
            }
        }
    }

    /**
     * Elements::duplicateElement() saves a promoted draft's other-site copies
     * while propagating, without validation, so each gets the same policy-only
     * check as the copy Craft validated, before anything is written.
     */
    private function _validatePromotedSiteCopy(ElementInterface $element): bool
    {
        if (
            !$element->propagating
            || !$element->duplicateOf
            || !$element->propagatingFrom
            || !$this->_isPromotingDraftContent($element->propagatingFrom)
            || !$this->_isPromotingDraftContent($element)
        ) {
            return true;
        }

        $errors = $element->getErrors();
        $scenario = $element->getScenario();
        $element->clearErrors();
        $element->setScenario(Element::SCENARIO_ESSENTIALS);

        // Trusted only as far as the content it was copied from, the same as
        // the validated copy's baseline.
        $this->validateBlocks($element, Vizy::$plugin->getContentBaselines()->document($element->duplicateOf, $this));
        $valid = !$element->hasErrors();

        $element->setScenario($scenario);
        $element->addErrors($errors);

        return $valid;
    }

    /**
     * The users a Block Type's availability can be satisfied by. Craft also
     * promotes draft content without a live check from GraphQL, queue,
     * console and workflow jobs, so promotion accepts the draft's creator as
     * well as the current user. With neither, it fails closed.
     */
    private function _availabilityUsers(ElementInterface $owner): array
    {
        $user = Craft::$app->getUser()->getIdentity();
        $users = $user instanceof User ? [$user] : [];

        if (!$this->_isPromotingDraftContent($owner) && self::$_promotedRowDepth === 0) {
            return $users;
        }

        $creatorId = Vizy::$plugin->getContentBaselines()->draftCreatorId($owner);
        $creator = $creatorId ? Craft::$app->getUsers()->getUserById($creatorId) : null;

        if ($creator) {
            $users[] = $creator;
        }

        return $users;
    }

    private function _layoutHostsVizy(FieldLayout $layout): bool
    {
        foreach ($layout->getCustomFieldElements() as $placement) {
            if ($placement->getField() instanceof self) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a Matrix field's entries, or entries nested anywhere in them, have
     * a Vizy field.
     */
    private function _matrixHostsVizy(ElementContainerFieldInterface $field, array &$seen = []): bool
    {
        $key = $field->id ?? spl_object_id($field);

        if (isset($seen[$key])) {
            return false;
        }

        $seen[$key] = true;

        foreach ($field->getFieldLayoutProviders() as $provider) {
            foreach ($provider->getFieldLayout()->getCustomFields() as $nestedField) {
                if ($nestedField instanceof self) {
                    return true;
                }

                if ($nestedField instanceof ElementContainerFieldInterface && $this->_matrixHostsVizy($nestedField, $seen)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Checks the Vizy fields on a Block's Matrix rows, as the policy-only pass
     * checks its Hosted Vizy fields. A disabled Block's posted rows are saved
     * without validation, and a promoted draft's rows are copied over the
     * canonical rows without it, so either would become a trusted baseline.
     */
    private function _validatePolicyRows(
        ElementInterface $element,
        \verbb\vizy\document\VizyBlock $block,
        Matrix $field,
        string $placementUid,
    ): void {
        $root = $element;

        while ($root instanceof Block) {
            $root = $root->getOwner();
        }

        if (!$root) {
            return;
        }

        $promoting = self::$_promotedRowDepth > 0 || $this->_isPromotingDraftContent($root);

        if ($block->hasRawFieldValue($placementUid)) {
            $blockElement = $block->document()->blockElement($block);
            $value = MatrixHelper::normalizeContent(
                $field,
                $block->rawFieldValue($placementUid),
                $blockElement->getMatrixAnchor() ?? $blockElement,
            );
            $rows = $value instanceof ElementQueryInterface ? $value->all() : (is_iterable($value) ? [...$value] : []);
        } elseif ($promoting) {
            $rows = $this->_promotedRows($root, $block, $field);
        } else {
            return;
        }

        if ($promoting) {
            self::$_promotedRowDepth++;
        }

        try {
            $seen = [];

            foreach ($rows as $row) {
                if (!$row instanceof ElementInterface) {
                    continue;
                }

                foreach ($this->_entryPolicyErrors($row, $seen) as $message) {
                    $element->addError("{$this->handle}.{$block->uid()}.{$placementUid}", $message);
                }
            }
        } finally {
            if ($promoting) {
                self::$_promotedRowDepth--;
            }
        }
    }

    /**
     * Checks an entry's Vizy fields against their authoring policy, without
     * Craft's other field rules, and those of the entries nested in it at any
     * depth, which are saved or copied along with it without validation.
     *
     * @return string[]
     */
    private function _entryPolicyErrors(ElementInterface $entry, array &$seen): array
    {
        $key = $entry->id ? "{$entry->id}:{$entry->siteId}" : 'new:' . spl_object_id($entry);

        if (isset($seen[$key])) {
            return [];
        }

        $seen[$key] = true;
        $entry->setScenario(Element::SCENARIO_ESSENTIALS);
        $entry->clearErrors();
        $containers = [];

        foreach ($entry->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            if ($field instanceof self) {
                $field->validateBlocks($entry);
            } elseif ($field instanceof ElementContainerFieldInterface && $this->_matrixHostsVizy($field)) {
                $containers[] = $field;
            }
        }

        $messages = [];

        foreach ($entry->getErrors() as $fieldMessages) {
            array_push($messages, ...$fieldMessages);
        }

        foreach ($containers as $field) {
            foreach ($this->_nestedEntries($entry, $field) as $nested) {
                array_push($messages, ...$this->_entryPolicyErrors($nested, $seen));
            }
        }

        return $messages;
    }

    /**
     * The entries a field holds on an entry: posted entries as they'll be saved,
     * otherwise its saved entries in any status.
     *
     * @return ElementInterface[]
     */
    private function _nestedEntries(ElementInterface $owner, ElementContainerFieldInterface $field): array
    {
        $value = $owner->getFieldValue($field->handle);

        if ($value instanceof ElementQueryInterface) {
            return $value->getCachedResult() ?? (clone $value)->status(null)->limit(null)->all();
        }

        if ($value instanceof ElementCollection) {
            return $value->all();
        }

        if (!$owner->id || !$owner->siteId) {
            return [];
        }

        return Entry::find()
            ->ownerId($owner->id)
            ->fieldId($field->id)
            ->siteId($owner->siteId)
            ->status(null)
            ->all();
    }

    /**
     * The rows MatrixPersistence copies over the canonical rows when a draft is
     * promoted: those of the draft's anchor for this Block and of the anchor the
     * Block references. An unpublished draft is published with its own rows.
     *
     * @return Entry[]
     */
    private function _promotedRows(ElementInterface $root, \verbb\vizy\document\VizyBlock $block, Matrix $field): array
    {
        if (!$root->siteId) {
            return [];
        }

        $anchors = Vizy::$plugin->getAnchors();
        $documentKey = $block->document()->anchorDocumentKey();
        // A draft duplicated into a new entry has no ID yet, but its source does.
        $source = $root->duplicateOf ?? $root;
        $candidates = [];

        if ($source->id) {
            $candidates[] = $anchors->getAnchor($source, $this, $block->uid(), null, $documentKey);
        }

        if ($root->id && $block->matrixAnchorUid()) {
            $candidates[] = $anchors->getStoredReferencedAnchor($root, $this, $block->uid(), $block->matrixAnchorUid(), $documentKey);
        }

        $rows = [];

        foreach ($candidates as $anchor) {
            if (!$anchor?->id) {
                continue;
            }

            $anchorRows = Entry::find()
                ->ownerId($anchor->id)
                ->fieldId($field->id)
                ->siteId($root->siteId)
                ->status(null)
                ->all();

            foreach ($anchorRows as $row) {
                $rows[$row->id] = $row;
            }
        }

        return array_values($rows);
    }

    /**
     * Normalizes both portable Project Config and raw condition-builder POST
     * payloads. Invalid/missing condition types fail closed at runtime and are
     * surfaced by field validation rather than breaking the editor bootstrap.
     */
    private function _availabilityCondition(mixed $config): ?ElementConditionInterface
    {
        if ($config === null || $config === '') {
            return null;
        }

        try {
            $condition = $config instanceof ElementConditionInterface
                ? $config
                : Craft::$app->getConditions()->createCondition($config);

            return $condition instanceof ElementConditionInterface ? $condition : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function _previewText(mixed $value, ?ElementInterface $element): ?string
    {
        if (!$value instanceof CanonicalVizyDocument) {
            $value = $element
                ? $this->normalizeValue($value, $element)
                : Vizy::$plugin->getDocuments()->normalizeDetached($value);
        }

        return Vizy::$plugin->getContentText()->project($value, self::CARD_PREVIEW_LIMIT);
    }

    /**
     * Entry (or other non-Block) Vizy field — owns ElementEditor dirty/save.
     */
    private function _rootInputHtml(CanonicalVizyDocument $value, ElementInterface $element): string
    {
        $view = Craft::$app->getView();
        $view->registerAssetBundle(VizyAsset::class);
        $editorId = 'vizy-editor-' . StringHelper::randomString(12);
        $inputId = $editorId . '-document';
        $manifest = Vizy::$plugin->getEditorManifests()->build($this, $element);
        $context = Vizy::$plugin->getEditorContexts()->issue($element, $this);
        $document = $value->toArray();
        $storageToken = Vizy::$plugin->getContentVersions()->issue($element, $this);
        $bootstrap = [
            'document' => $document,
            'storageToken' => $storageToken,
            'manifest' => $manifest,
            'editorContextToken' => $context['token'],
            'finalization' => Vizy::$plugin->getEditorAcknowledgements()->initialFinalization($value, $editorId),
            // Real FieldLayout forms for Blocks already in the document arrive with
            // the CP response. The browser adopts them before first paint; later
            // Blocks retain the request-driven viewport path.
            'initialFieldLayouts' => Vizy::$plugin->getInitialFieldLayouts()->build(
                $document,
                $context,
                $element,
                $this,
            ),
            // Per-owner Craft element link pickers — not cached with the manifest.
            'linkOptions' => FieldLinkOptions::forField($this, $element),
            'elementSiteId' => (int)$element->siteId,
            'contentDirection' => $this->getOrientation($element),
            // Image asset picker (volumes / transforms) — same owner scope.
            'imageAuthoring' => FieldImageOptions::forField($this),
            // Session thumbs for Image nodes (canonical never stores src).
            'imagePreviews' => FieldImagePreviews::forDocument($document, (int)$element->siteId, $this),
        ];
        // Embed bootstrap on the element (same path as Hosted). Slideouts /
        // CpScreen AJAX often miss registerJs + getElementById after namespace
        // rewrite; <template> survives HTML insertion and boots on connect.
        $bootstrapJson = Json::encode($bootstrap, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS);

        // One hidden control is the complete persisted field value. FieldLayout
        // widget controls use isolated vizyHost names and are stripped client-side.
        return Html::tag(
            'vizy-editor',
            Html::hiddenInput($this->handle, Json::encode([...$document, 'attrs' => [...$document['attrs'], '_storageToken' => $storageToken]]), [
                'id' => $inputId,
                'data-vizy-document' => true,
            ])
            . Html::tag('template', $bootstrapJson, [
                'data-vizy-bootstrap' => true,
            ]),
            [
                'id' => $editorId,
                'data-vizy-editor' => true,
            ],
        );
    }

    /**
     * Nested Vizy on a Block FieldLayout — Hosted Vizy Editor.
     * Own Editor Config; fragment lives in parent Block fieldSlots; no Entry POST.
     */
    private function _hostedInputHtml(CanonicalVizyDocument $value, Block $block): string
    {
        $depth = HostedVizy::nextDepth();

        if (!HostedVizy::allowsDepth($depth)) {
            return Html::tag('p', Craft::t('vizy', 'This Vizy field cannot nest further (max depth {max}).', [
                'max' => HostedVizy::MAX_DEPTH,
            ]), ['class' => 'warning']);
        }

        $owner = $block->getOwner();
        $parentField = $block->getField();
        $placementUid = FieldPlacements::uid($block, $this);

        if ($placementUid === null) {
            return Html::tag('p', Craft::t('vizy', 'Hosted Vizy field is missing its FieldLayout placement.'), [
                'class' => 'error',
            ]);
        }

        // Auth root = Entry-placed Vizy. Immediate parent may be another hosted
        // Vizy (Nested 2 → Nested 3); that field is not on the Entry layout.
        $entryFieldUid = HostedVizy::entryFieldUid() ?? $parentField->uid;
        $entryField = FieldPlacements::field($owner, $entryFieldUid, HostedVizy::entryPlacementUid());

        if (!$entryField instanceof VizyField) {
            $entryField = $parentField;
        }

        $view = Craft::$app->getView();
        $view->registerAssetBundle(VizyAsset::class);
        $editorId = 'vizy-editor-hosted-' . StringHelper::randomString(12);
        $inputId = $editorId . '-document';
        $manifest = Vizy::$plugin->getEditorManifests()->build($this, $owner);
        $context = Vizy::$plugin->getEditorContexts()->issueHosted($owner, $entryField, $this, [
            'depth' => $depth,
            'blockUid' => $block->getBlockUid(),
            'placementUid' => $placementUid,
            'parentFieldUid' => $parentField->uid,
            'path' => [...HostedVizy::renderingPath(), [
                'blockUid' => $block->getBlockUid(),
                'blockTypeUid' => $block->getType()->uid,
                'layoutUid' => $block->getFieldLayout()->uid,
                'placementUid' => $placementUid,
                'fieldUid' => $this->uid,
            ]],
        ]);
        $document = $value->toArray();
        $bootstrap = [
            'document' => $document,
            'manifest' => $manifest,
            'editorContextToken' => $context['token'],
            'hosted' => [
                'depth' => $depth,
                'entryFieldUid' => $entryField->uid,
                'parentFieldUid' => $parentField->uid,
                'blockUid' => $block->getBlockUid(),
                'placementUid' => $placementUid,
                'nestedFieldUid' => $this->uid,
            ],
            'initialFieldLayouts' => Vizy::$plugin->getInitialFieldLayouts()->build(
                $document,
                $context,
                $owner,
                $this,
            ),
            'linkOptions' => FieldLinkOptions::forField($this, $owner),
            'elementSiteId' => (int)$owner->siteId,
            'contentDirection' => $this->getOrientation($owner),
            'imageAuthoring' => FieldImageOptions::forField($this),
            'imagePreviews' => FieldImagePreviews::forDocument($document, (int)$owner->siteId, $this),
        ];
        // Embed bootstrap on the element so FieldLayout mount does not depend on
        // appendBodyHtml + getElementById (easy to miss after fragment distribution).
        // Same sole payload as root Entry Vizy (slideout-safe). Use <template> —
        // survives host.innerHTML; <script> is unreliable there.
        $bootstrapJson = Json::encode($bootstrap, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS);

        // Namespaced under vizyHost by FieldLayoutForms — stripped from Entry POST.
        // data-vizy-document still holds the fragment the hosted adapter reads.
        return Html::tag(
            'vizy-editor',
            Html::hiddenInput($this->handle, $value->toJson(), [
                'id' => $inputId,
                'data-vizy-document' => true,
            ])
            . Html::tag('template', $bootstrapJson, [
                'data-vizy-bootstrap' => true,
            ]),
            [
                'id' => $editorId,
                'data-vizy-editor' => true,
                'data-vizy-hosted' => true,
                'data-vizy-hosted-depth' => (string)$depth,
                'data-vizy-hosted-placement' => $placementUid,
            ],
        );
    }

    /**
     * Walk TipTap nodes for Craft element search keywords.
     *
     * Collects leaf `text`, Image `alt` + Asset title/filename, and Link mark
     * string values (url/email/tel/sms). Does not invent Craft relations.
     */
    private function _collectDocumentSearchParts(array $nodes, array &$parts, int $siteId): void
    {
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }

            if (is_string($node['text'] ?? null) && $node['text'] !== '') {
                $parts[] = $node['text'];
            }

            foreach ($node['marks'] ?? [] as $mark) {
                if (!is_array($mark) || ($mark['type'] ?? null) !== 'link') {
                    continue;
                }

                $attrs = is_array($mark['attrs'] ?? null) ? $mark['attrs'] : [];
                $kind = $attrs['type'] ?? null;
                $value = $attrs['value'] ?? null;

                if (in_array($kind, ['url', 'email', 'tel', 'sms'], true) && is_string($value) && $value !== '') {
                    $parts[] = $value;
                }
            }

            if (($node['type'] ?? null) === 'image') {
                $attrs = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];
                $alt = $attrs['alt'] ?? null;

                if (is_string($alt) && $alt !== '') {
                    $parts[] = $alt;
                }

                $assetUid = $attrs['assetUid'] ?? null;

                if (is_string($assetUid) && $assetUid !== '') {
                    $asset = Craft::$app->getElements()->getElementByUid($assetUid, Asset::class, $siteId);

                    if ($asset instanceof Asset) {
                        if ($asset->title !== '') {
                            $parts[] = $asset->title;
                        }

                        if ($asset->filename !== '') {
                            $parts[] = $asset->filename;
                        }
                    }
                }
            }

            $content = $node['content'] ?? null;

            if (is_array($content)) {
                $this->_collectDocumentSearchParts($content, $parts, $siteId);
            }
        }
    }

    private function _getBlockGroupsForSettings(): array
    {
        $groups = $this->blockTypePickerGroups;

        // Missing references remain visible and submit unchanged; this method
        // never expands UID into field-local schema or a copied FieldLayout.
        return array_map(static fn(array $group, int $index) => [
            'id' => 'group-' . $index,
            'name' => (string)($group['name'] ?? ''),
            'blockTypeUids' => array_values(array_map('strval', $group['blockTypeUids'] ?? [])),
            'disabledBlockTypeUids' => array_values(array_map('strval', $group['disabledBlockTypeUids'] ?? [])),
        ], $groups, array_keys($groups));
    }

    private function _getSourceOptions(): array
    {
        $sourceOptions = [];

        foreach (Asset::sources('settings') as $volume) {
            if (!isset($volume['heading'])) {
                $sourceOptions[] = [
                    'label' => $volume['label'],
                    'value' => $volume['key'],
                ];
            }
        }

        return $sourceOptions;
    }
}
