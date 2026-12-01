<?php
namespace verbb\vizy\legacy;

use verbb\vizy\Vizy;
use verbb\vizy\deprecations\VizyToolbarTokenDeprecations;
use verbb\vizy\helpers\EditorConfigPresentation;
use verbb\vizy\services\EditorConfigs;

use Craft;
use craft\helpers\Json;
use craft\helpers\StringHelper;

use RuntimeException;
use Throwable;

/**
 * Mints Project Config Editor Configs from Vizy 3 inline “Enter a custom config” JSON.
 *
 * File-backed `config/vizy/*.json` refs resolve to stable file IDs. Dedupes by normalized
 * authorable fingerprint so identical pastes share one config.
 */
final class ManualEditorConfigMigrator
{
    // Static Methods
    // =========================================================================

    public static function normalizeConfigId(string $id): string
    {
        // An empty Vizy 3 selection loaded Default.json when present.
        if ($id === '' && is_file(Craft::$app->getPath()->getConfigPath() . '/vizy/Default.json')) {
            $id = 'Default.json';
        }

        // The first upgrade fix saved filename stems in new promotion plans.
        // A retry must also resolve legacy stems such as ‘RK max’.
        if ($id !== '' && !str_ends_with($id, '.json')
            && is_file(Craft::$app->getPath()->getConfigPath() . '/vizy/' . $id . '.json')
        ) {
            $id .= '.json';
        }

        if (!str_ends_with($id, '.json')) {
            return $id;
        }

        $configs = Vizy::$plugin->getEditorConfigs();
        $resolved = $configs->getFileConfigId($id);

        if ($configs->fileOwnsId($resolved) && !$configs->isFileConfig($resolved)) {
            throw new RuntimeException("Selected Editor Config file {$id} cannot be loaded or is shadowed by Project Config. Correct the file or resolve the conflicting ID before upgrading.");
        }

        return $resolved;
    }


    // Public Methods
    // =========================================================================

    /**
     * Plan resolution for one field's settings without writing Project Config.
     *


     *   editorConfig: string,
     *   mint: ?array{id: string, config: array<string,mixed>},
     *   fingerprint: ?string,
     *   diagnostics: list<array{code:string,severity:string,location:string,message:string}>
     * }
     */
    public function plan(array $settings, string $fieldUid): array
    {
        if (($settings['configSelectionMode'] ?? 'choose') !== 'manual') {
            $id = is_string($settings['vizyConfig'] ?? null) ? $settings['vizyConfig'] : '';

            try {
                $resolved = self::normalizeConfigId($id);
            } catch (Throwable $exception) {
                return $this->_fail($fieldUid, 'fileEditorConfigUnavailable', $exception->getMessage());
            }

            return [
                'editorConfig' => $resolved,
                'mint' => null,
                'fingerprint' => null,
                'diagnostics' => [],
            ];
        }

        $raw = $settings['manualConfig'] ?? '';

        if (!is_string($raw) || trim($raw) === '') {
            return $this->_fail($fieldUid, 'manualEditorConfigEmpty', 'Inline manual Editor Config is empty; choose a file config or paste valid JSON.');
        }

        try {
            $decoded = Json::decode($raw);
        } catch (Throwable $exception) {
            return $this->_fail($fieldUid, 'manualEditorConfigInvalidJson', 'Inline manual Editor Config is not valid JSON: ' . $exception->getMessage());
        }

        if (!is_array($decoded) || array_is_list($decoded)) {
            return $this->_fail($fieldUid, 'manualEditorConfigInvalidShape', 'Inline manual Editor Config must be a JSON object.');
        }

        try {
            $authorable = $this->toAuthorablePayload($decoded, $fieldUid);
            $fingerprint = Vizy::$plugin->getEditorConfigs()->fingerprintAuthorable($authorable);
            $existingId = $this->_findExistingId($fingerprint);

            if ($existingId !== null) {
                return [
                    'editorConfig' => $existingId,
                    'mint' => null,
                    'fingerprint' => $fingerprint,
                    'diagnostics' => [],
                ];
            }

            // A deploy carries the config already minted where admin changes were allowed, and
            // `craft up` lifts read-only mode while that YAML is pending. Writing the same entry
            // then matches what Craft applies next, so only a config the YAML lacks needs them.
            $incomingId = $this->_findIncomingId($fingerprint);
            $incomingConfig = null;

            // An environment that upgraded on an earlier Vizy may have converted this config
            // differently. Its YAML still assigns the config it minted to this field, so use that.
            if ($incomingId === null) {
                [$incomingId, $incomingConfig] = $this->_findIncomingFieldConfig($fieldUid);
            }

            $readOnly = Craft::$app->getProjectConfig()->readOnly;

            if ($readOnly || ($incomingId === null && !Craft::$app->getConfig()->getGeneral()->allowAdminChanges)) {
                return $this->_fail(
                    $fieldUid,
                    'manualEditorConfigRequiresAdminChanges',
                    'Inline manual Editor Config needs a new Project Config artifact, but allowAdminChanges is false. Add an equivalent config/vizy/*.json or run the Vizy 3 upgrade where admin changes are allowed.',
                    $fingerprint,
                );
            }

            $id = $incomingId ?? $this->_mintId($fingerprint);

            return [
                'editorConfig' => $id,
                'mint' => ['id' => $id, 'config' => $incomingConfig ?? $authorable],
                'fingerprint' => $fingerprint,
                'diagnostics' => [],
            ];
        } catch (Throwable $exception) {
            return $this->_fail($fieldUid, 'manualEditorConfigConversionFailed', $exception->getMessage());
        }
    }

    /**
     * Persist planned mints (idempotent). Shared fingerprints mint once.
     */
    public function applyMints(array $fieldPlans): void
    {
        $written = [];

        foreach ($fieldPlans as $fieldPlan) {
            $mint = $fieldPlan['editorConfigMint'] ?? null;

            if (!is_array($mint) || !is_string($mint['id'] ?? null) || !is_array($mint['config'] ?? null)) {
                continue;
            }

            $id = $mint['id'];

            if (isset($written[$id])) {
                continue;
            }

            $configs = Vizy::$plugin->getEditorConfigs();

            if ($configs->getConfig($id) !== null) {
                $written[$id] = true;

                continue;
            }

            $configs->saveConfig($id, $mint['config']);
            $written[$id] = true;
        }
    }

    public function toAuthorablePayload(array $legacy, string $context): array
    {
        if (isset($legacy['toolbar']) || isset($legacy['capabilities'])) {
            $payload = [
                'label' => trim((string)($legacy['label'] ?? '')) ?: 'Imported manual config',
                'capabilities' => [
                    'nodes' => array_values($legacy['capabilities']['nodes'] ?? ['paragraph']),
                    'marks' => array_values($legacy['capabilities']['marks'] ?? ['bold', 'italic', 'link']),
                ],
                'headings' => [
                    'levels' => array_values($legacy['headings']['levels'] ?? [2, 3, 4]),
                ],
                'toolbar' => array_values($legacy['toolbar'] ?? EditorConfigPresentation::defaultToolbar()),
                'bubble' => $legacy['bubble'] ?? EditorConfigPresentation::defaultBubble(),
            ];

            if (isset($legacy['dropdowns']) && is_array($legacy['dropdowns']) && !array_is_list($legacy['dropdowns'])) {
                $payload['dropdowns'] = $legacy['dropdowns'];
            }

            return $payload;
        }

        $buttons = is_array($legacy['buttons'] ?? null) ? $legacy['buttons'] : [];
        $formatting = is_array($legacy['formatting'] ?? null) ? $legacy['formatting'] : null;
        $table = is_array($legacy['table'] ?? null) ? $legacy['table'] : null;

        $toolbar = [];
        $needsFormatting = $formatting !== null;
        $needsAlignment = false;
        $needsTable = $table !== null;
        $headingLevels = [];
        // Vizy 3 listed quote/code as loose buttons; Vizy 4 owns them only inside Formatting.
        // Collect them here so we do not drop the capability when MEMBER_ONLY strips the button.
        $formattingMembersFromButtons = [];
        $hasFormattingButton = false;

        foreach ($buttons as $button) {
            if (!is_string($button) || $button === '') {
                continue;
            }

            $id = VizyToolbarTokenDeprecations::canonicalize($button, "manual Editor Config {$context}");

            if (in_array($id, EditorConfigPresentation::RETIRED_TOOLBAR_IDS, true)) {
                continue;
            }

            if (preg_match('/^heading([1-6])$/', $id, $m)) {
                $needsFormatting = true;
                $headingLevels[] = (int)$m[1];

                continue;
            }

            // A Formatting button with no options lost its dropdown before 4.2. Give it Vizy 4's
            // Formatting dropdown in the same position. With options, it converts as it always has,
            // so configs other environments already minted from it keep matching.
            if ($id === 'formatting' && !$formatting) {
                $needsFormatting = true;
                $hasFormattingButton = true;

                if (!in_array('dropdown:formatting', $toolbar, true)) {
                    $toolbar[] = 'dropdown:formatting';
                }

                continue;
            }

            if ($id === 'paragraph') {
                $needsFormatting = true;

                continue;
            }

            // Same ownership as headings: keep the node, fold into the Formatting roster.
            if (in_array($id, ['blockquote', 'codeBlock'], true)) {
                $needsFormatting = true;

                if (!in_array($id, $formattingMembersFromButtons, true)) {
                    $formattingMembersFromButtons[] = $id;
                }

                continue;
            }

            if (in_array($id, ['alignLeft', 'alignCenter', 'alignRight', 'alignJustify'], true)) {
                $needsAlignment = true;

                continue;
            }

            if ($id === 'table' || str_starts_with($id, 'table')) {
                $needsTable = true;

                continue;
            }

            if (EditorConfigPresentation::isMemberOnlyToolbarId($id)) {
                continue;
            }

            if (!in_array($id, $toolbar, true)) {
                $toolbar[] = $id;
            }
        }

        $dropdowns = [];

        if ($needsFormatting) {
            if (!in_array('dropdown:formatting', $toolbar, true)) {
                array_unshift($toolbar, 'dropdown:formatting');
            }

            if ($hasFormattingButton && !$formatting) {
                // Vizy 3 showed these options when the Formatting button had none configured.
                $members = ['paragraph', 'codeBlock', 'blockquote', 'heading1', 'heading2', 'heading3', 'heading4', 'heading5', 'heading6'];
            } else {
                $members = $formatting !== null
                    ? VizyToolbarTokenDeprecations::canonicalizeList(
                        array_values(array_filter($formatting, 'is_string')),
                        "manual Editor Config {$context} formatting",
                    )
                    : array_values(array_unique([
                        'paragraph',
                        ...array_map(static fn(int $level) => 'heading' . $level, $headingLevels ?: [2, 3, 4]),
                    ]));
            }

            // Append button-derived quote/code even when `formatting` was an explicit heading list.
            foreach ($formattingMembersFromButtons as $member) {
                if (!in_array($member, $members, true)) {
                    $members[] = $member;
                }
            }

            if ($members !== []) {
                $dropdowns['formatting'] = $members;
            }
        }

        if ($needsAlignment && !in_array('dropdown:alignment', $toolbar, true)) {
            $toolbar[] = 'dropdown:alignment';
        }

        if ($needsTable) {
            if (!in_array('dropdown:table', $toolbar, true)) {
                $toolbar[] = 'dropdown:table';
            }

            if ($table !== null) {
                $members = VizyToolbarTokenDeprecations::canonicalizeList(
                    array_values(array_filter($table, 'is_string')),
                    "manual Editor Config {$context} table",
                );

                if ($members !== []) {
                    $dropdowns['table'] = $members;
                }
            }
        }

        $payload = [
            'label' => trim((string)($legacy['label'] ?? '')) ?: 'Imported manual config',
            'capabilities' => [
                'nodes' => $this->_legacyNodes($toolbar),
                'marks' => $this->_legacyMarks(),
            ],
            // V3's heading extension allowed all levels; formatting only chose menu items.
            'headings' => ['levels' => [1, 2, 3, 4, 5, 6]],
            'toolbar' => $toolbar !== [] ? $toolbar : EditorConfigPresentation::defaultToolbar(),
            'bubble' => EditorConfigPresentation::defaultBubble(),
        ];

        if ($dropdowns !== []) {
            $payload['dropdowns'] = $dropdowns;
        }

        // Validate early so analyze fails closed before apply.
        Vizy::$plugin->getEditorConfigs()->fingerprintAuthorable($payload);

        return $payload;
    }


    // Private Methods
    // =========================================================================

    /**

     *   editorConfig: string,
     *   mint: null,
     *   fingerprint: ?string,
     *   diagnostics: list<array{code:string,severity:string,location:string,message:string}>
     * }
     */
    private function _fail(string $fieldUid, string $code, string $message, ?string $fingerprint = null): array
    {
        return [
            'editorConfig' => '',
            'mint' => null,
            'fingerprint' => $fingerprint,
            'diagnostics' => [[
                'code' => $code,
                'severity' => 'error',
                'location' => $fieldUid,
                'message' => $message,
            ]],
        ];
    }

    private function _findExistingId(string $fingerprint): ?string
    {
        $configs = Vizy::$plugin->getEditorConfigs();

        foreach ($configs->getAllConfigs() as $id => $config) {
            if (hash_equals($fingerprint, $configs->fingerprintAuthorable($configs->authorablePayload($config)))) {
                return $id;
            }
        }

        return null;
    }

    private function _findIncomingId(string $fingerprint): ?string
    {
        $configs = Vizy::$plugin->getEditorConfigs();
        $incoming = Craft::$app->getProjectConfig()->get(EditorConfigs::PROJECT_CONFIG_PATH, true);

        if (!is_array($incoming)) {
            return null;
        }

        // Every environment mints the same ID, so prefer it over another entry with equal content.
        $preferred = 'imported-' . substr($fingerprint, 0, 12);
        uksort($incoming, static fn($a, $b) => ($b === $preferred) <=> ($a === $preferred));

        foreach ($incoming as $id => $config) {
            if (!is_string($id) || !is_array($config)) {
                continue;
            }

            try {
                if (hash_equals($fingerprint, $configs->fingerprintAuthorable($config))) {
                    return $id;
                }
            } catch (Throwable) {
                // An entry this install can't load can't be the config this field needs.
                continue;
            }
        }

        return null;
    }

    /**
     * The editor config the incoming Project Config assigns to this field, and its incoming entry,
     * when the YAML holds both.
     */
    private function _findIncomingFieldConfig(string $fieldUid): array
    {
        $projectConfig = Craft::$app->getProjectConfig();
        $id = $projectConfig->get("fields.{$fieldUid}.settings.editorConfig", true);

        if (!is_string($id) || $id === '') {
            return [null, null];
        }

        $config = $projectConfig->get(EditorConfigs::PROJECT_CONFIG_PATH . '.' . $id, true);

        return is_array($config) ? [$id, $config] : [null, null];
    }

    private function _mintId(string $fingerprint): string
    {
        $id = 'imported-' . substr($fingerprint, 0, 12);

        if (Vizy::$plugin->getEditorConfigs()->getConfig($id) !== null) {
            $id = 'imported-' . substr($fingerprint, 0, 8) . '-' . strtolower(StringHelper::randomString(4));
        }

        return $id;
    }

    private function _legacyNodes(array $toolbar): array
    {
        // V3 loaded these core extensions independently of the visible controls.
        // Keep content editable even when its insertion button was not configured.
        $nodes = ['paragraph', 'heading', 'bulletList', 'orderedList', 'blockquote', 'codeBlock', 'horizontalRule', 'image', 'table', 'iframe', 'mediaEmbed'];

        if (in_array('layout', $toolbar, true)) {
            $nodes[] = 'layout';
        }

        return $nodes;
    }

    private function _legacyMarks(): array
    {
        // Vizy 3's core extensions and TextStyle loaded independently of its buttons.
        // Preserve that schema without adding controls to the author's toolbar;
        // inferring marks from buttons makes existing formatted text opaque.
        return ['bold', 'italic', 'underline', 'strike', 'code', 'link', 'subscript', 'superscript', 'highlight', 'textStyle'];
    }
}
