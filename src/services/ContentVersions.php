<?php
namespace verbb\vizy\services;

use verbb\vizy\Vizy;
use verbb\vizy\elements\Block;
use verbb\vizy\elements\MatrixAnchor;
use verbb\vizy\exceptions\ContentConflictException;
use verbb\vizy\fields\VizyField;
use verbb\vizy\helpers\EmbeddedOwners;

use Craft;
use craft\base\Component;
use craft\base\ElementInterface;
use craft\base\Field;
use craft\base\NestedElementInterface;
use craft\db\Table;
use craft\helpers\Json;

use RuntimeException;
use Throwable;
use WeakMap;

/** Signed optimistic versions for editor submissions and explicit API writes. */
final class ContentVersions extends Component
{
    // Properties
    // =========================================================================

    private ?WeakMap $_checked = null;


    // Public Methods
    // =========================================================================

    public function clear(): void
    {
        $this->_checked = new WeakMap();
    }

    public function issue(ElementInterface $owner, VizyField $field): string
    {
        $embedded = EmbeddedOwners::scope($owner);
        $owner = $embedded['owner'] ?? $owner;
        $snapshot = $embedded ? $this->_embeddedSnapshot($owner, $embedded['path'][0]['placementUid']) : $this->_translationSnapshot($owner, $field);
        $payload = ['purpose' => 'vizy-content-version', 'ownerId' => (int)$owner->id,
            'siteId' => (int)$owner->siteId, 'ownerClass' => $owner::class,
            'fieldUid' => $field->uid, 'placementUid' => $snapshot['placementUid'],
            'hash' => Vizy::$plugin->getContentRecovery()->hash($snapshot),
            'embeddedPlacementUid' => $embedded ? $embedded['path'][0]['placementUid'] : null];

        return rtrim(strtr(base64_encode(Craft::$app->getSecurity()->hashData(Json::encode($payload))), '+/', '-_'), '=');
    }

    public function check(ElementInterface $owner, VizyField $field, ?string $token): void
    {
        if (!$token) {
            return;
        }

        $embedded = EmbeddedOwners::scope($owner);
        $owner = $embedded['owner'] ?? $owner;
        $version = $this->_version($owner, $field, $token);

        if (!$version) {
            throw new RuntimeException('The Vizy content version is invalid. Your edits have been retained; reload the editor before retrying.');
        }

        if (($version['embeddedPlacementUid'] ?? null) !== ($embedded ? $embedded['path'][0]['placementUid'] : null)) {
            throw new RuntimeException('The Vizy content version belongs to another embedded placement.');
        }

        $sourceId = (int)$version['ownerId'];

        if ($sourceId === 0 && $owner->firstSave) {
            return;
        }

        // A draft's Matrix rows keep their saved rows' UIDs, and the editor's tokens
        // still name the saved row, which the checks below compare against.
        if ($sourceId !== (int)$owner->id && $sourceId !== (int)$owner->getCanonicalId()
            && $sourceId !== (int)($owner->duplicateOf?->id)
            && $sourceId !== (int)Vizy::$plugin->getAnchors()->getSourceRow($owner)?->id) {
            // A form saved as a new element has the original's tokens. The new
            // element has no stored content that this save could overwrite.
            if ($this->_isNewElement($owner)) {
                return;
            }

            throw new RuntimeException('The Vizy content version belongs to another owner.');
        }

        $db = Craft::$app->getDb();
        $transaction = $db->getTransaction();

        if (!$transaction?->getIsActive()) {
            throw new RuntimeException('Vizy version checks require the owner save transaction.');
        }

        $this->_checked ??= new WeakMap();
        $checked = $this->_checked[$transaction] ?? [];

        // A containing Vizy save already validates the entire persisted JSON.
        // Unchanged embedded editors may retain older tokens after a sibling
        // autosave, so use that enclosing check within this transaction.
        $scopeKey = 'scope:' . $owner::class . ':' . $owner->id . ':' . $owner->siteId . ':'
            . ($embedded ? $embedded['path'][0]['placementUid'] : \verbb\vizy\helpers\FieldPlacements::uid($owner, $field));

        if ($embedded && isset($checked[$scopeKey])) {
            return;
        }

        if (isset($checked[$token])) {
            if (!$embedded) {
                $checked[$scopeKey] = true;
                $this->_checked[$transaction] = $checked;
            }

            return;
        }

        $db->createCommand('SELECT [[id]] FROM ' . Table::ELEMENTS . ' WHERE [[id]] = :id FOR UPDATE', [':id' => $sourceId])->queryScalar();
        $source = $sourceId === (int)$owner->id ? $owner
            : Craft::$app->getElements()->getElementById($sourceId, $owner::class, $version['siteId']);

        if (!$source) {
            throw new RuntimeException('The original Vizy owner is no longer available. No submitted content has been discarded.');
        }

        $snapshot = $embedded ? $this->_embeddedSnapshot($source, $embedded['path'][0]['placementUid'], true) : $this->_translationSnapshot($source, $field, true);

        if (!hash_equals($version['hash'], Vizy::$plugin->getContentRecovery()->hash($snapshot))) {
            throw new ContentConflictException($source);
        }

        $checked[$token] = true;

        if (!$embedded) {
            $checked[$scopeKey] = true;
        }

        $this->_checked[$transaction] = $checked;
    }

    /**
     * The element whose edit form is being saved as a new element, as with "Save as a new event" in
     * Solspace Calendar. Craft has no link between the two, so the form's signed token identifies it.
     */
    public function getSavedAsNewSource(ElementInterface $owner, VizyField $field, ?string $token): ?ElementInterface
    {
        if (!$token || $owner->duplicateOf || !$this->_isNewElement($owner)) {
            return null;
        }

        $version = $this->_version($owner, $field, $token);
        $sourceId = (int)($version['ownerId'] ?? 0);

        if (!$sourceId || $sourceId === (int)$owner->id) {
            return null;
        }

        return Craft::$app->getElements()->getElementById($sourceId, $owner::class, $version['siteId']);
    }


    // Private Methods
    // =========================================================================

    private function _version(ElementInterface $owner, VizyField $field, string $token): ?array
    {
        $decoded = base64_decode(strtr($token, '-_', '+/'), true);
        $json = $decoded === false ? false : Craft::$app->getSecurity()->validateData($decoded);
        $version = is_string($json) ? Json::decode($json) : null;

        return is_array($version) && ($version['purpose'] ?? null) === 'vizy-content-version'
            && $version['fieldUid'] === $field->uid && $version['ownerClass'] === $owner::class ? $version : null;
    }

    /**
     * Whether an element, or the outermost element that owns it, is being created by this save.
     * A new Matrix row on an existing element doesn't count, and neither does a draft being
     * published in place, which already has content on its site.
     */
    private function _isNewElement(ElementInterface $element): bool
    {
        $seen = [];

        while (!isset($seen[spl_object_id($element)])) {
            $seen[spl_object_id($element)] = true;

            try {
                $owner = match (true) {
                    $element instanceof MatrixAnchor => $element->getParentOwner(),
                    $element instanceof Block, $element instanceof NestedElementInterface => $element->getOwner(),
                    default => null,
                };
            } catch (Throwable) {
                return false;
            }

            if (!$owner) {
                break;
            }

            $element = $owner;
        }

        return !$element->id || ($element->firstSave && $element->isNewForSite);
    }

    /**
     * Another site's copy of a field with a different translation key can't be
     * changed by this owner's save or overwrite it, so only the sites sharing the
     * owner's translation key take part in the version. The nested `tables` stay
     * whole, because Matrix rows inside a Block can be shared across sites.
     */
    private function _translationSnapshot(ElementInterface $owner, VizyField $field, bool $lock = false): array
    {
        $snapshot = Vizy::$plugin->getContentRecovery()->snapshot($owner, $field, $lock);

        if ($field->translationMethod === Field::TRANSLATION_METHOD_NONE || !$owner->id) {
            return $snapshot;
        }

        $ownerKey = $field->getTranslationKey($owner);
        $sites = [];

        foreach ($snapshot['sites'] as $site) {
            if ($site['siteId'] === (int)$owner->siteId) {
                $sites[] = $site;

                continue;
            }

            // A per-site key only matches the owner's own site.
            if ($field->translationMethod === Field::TRANSLATION_METHOD_SITE) {
                continue;
            }

            // Language and site group keys depend only on the site, as in Craft's
            // ElementHelper::translationKey(), so they don't need the owner loaded.
            // An unknown site is kept, so the check stays conservative.
            if (in_array($field->translationMethod, [Field::TRANSLATION_METHOD_LANGUAGE, Field::TRANSLATION_METHOD_SITE_GROUP], true)) {
                $otherSite = Craft::$app->getSites()->getSiteById($site['siteId'], true);
                $ownerSite = $owner->getSite();
                $shared = $field->translationMethod === Field::TRANSLATION_METHOD_LANGUAGE
                    ? $otherSite?->language === $ownerSite->language
                    : $otherSite?->groupId === $ownerSite->groupId;

                if (!$otherSite || $shared) {
                    $sites[] = $site;
                }

                continue;
            }

            // A custom key reads the owner on that site, as Craft's propagation does.
            // A site whose owner can't be loaded is kept, so the check stays conservative.
            $siteOwner = Craft::$app->getElements()->getElementById((int)$owner->id, $owner::class, $site['siteId']);

            if (!$siteOwner || $field->getTranslationKey($siteOwner) === $ownerKey) {
                $sites[] = $site;
            }
        }

        $snapshot['sites'] = $sites;

        return $snapshot;
    }

    private function _embeddedSnapshot(ElementInterface $owner, string $placement, bool $lock = false): array
    {
        $values = [];

        $command = (new \craft\db\Query())->select(['siteId', 'content'])->from(Table::ELEMENTS_SITES)
            ->where(['elementId' => $owner->id])->orderBy('siteId')->createCommand();
        // A locking read sees the latest committed JSON even when Craft's save
        // transaction already established a repeatable-read snapshot.
        $rows = $lock ? Craft::$app->getDb()->createCommand($command->getRawSql() . ' FOR UPDATE')->queryAll() : $command->queryAll();

        foreach ($rows as $row) {
            $content = is_string($row['content']) ? Json::decode($row['content']) : $row['content'];
            $values[] = ['siteId' => (int)$row['siteId'], 'value' => $content[$placement] ?? null];
        }

        return ['placementUid' => $placement, 'values' => $values];
    }

}
