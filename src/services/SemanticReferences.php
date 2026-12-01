<?php
namespace verbb\vizy\services;

use verbb\vizy\document\DocumentWalk;
use verbb\vizy\document\InvalidDocumentException;
use verbb\vizy\document\VizyDocument;
use verbb\vizy\fields\VizyField;
use verbb\vizy\marks\Link;

use Craft;
use craft\base\Component;
use craft\base\ElementInterface;
use craft\elements\Asset;
use craft\elements\Category;
use craft\elements\Entry;
use craft\elements\User;
use craft\helpers\StringHelper;

use Throwable;

/**
 * Authorizes new element references before canonical documents are persisted.
 *
 * Counted persisted references are grandfathered so permission or field-policy
 * changes do not destroy historical content, while copies and changed targets
 * must satisfy the current authoring policy.
 */
final class SemanticReferences extends Component
{
    // Constants
    // =========================================================================

    // Inline nodes that Shift+Enter, the Footnote button and the Emoji picker
    // insert without the surrounding link mark.
    private const LINK_RUN_ATOMS = ['hardBreak', 'emoji', 'footnoteReference'];


    // Public Methods
    // =========================================================================

    /**
     * Craft saves a field's copy in each of the owner's other sites after the
     * site being edited. `$sourceSiteId` is the site the content was saved in.
     * A reference that follows the owner's site is also accepted when the
     * target is available there, so a target that only exists in that site
     * doesn't block the copies. Rendering already drops the link where the
     * target is missing. References by slug get no fallback, because a slug
     * can be a different element in each site.
     */
    public function violations(VizyDocument $candidate, ?VizyDocument $baseline, ?int $sourceSiteId = null): array
    {
        $trusted = $baseline ? $this->_inventory($baseline) : [];
        $used = [];
        $decisions = [];
        $violations = [];

        foreach ($this->_references($candidate) as $reference) {
            $key = $this->_key($reference);
            $occurrence = $used[$key] ?? 0;
            $used[$key] = $occurrence + 1;

            if ($occurrence < ($trusted[$key] ?? 0)) {
                continue;
            }

            // A fixed-site reference and one that follows the site can share a
            // key, and only the second may use the source site.
            $decisionKey = $key . '|' . ($reference['followsSite'] ? 'follows' : 'fixed');

            if (!array_key_exists($decisionKey, $decisions)) {
                $decisions[$decisionKey] = $this->_allows($reference)
                    || (
                        $reference['followsSite']
                        && $reference['lookup'] !== 'ref'
                        && $sourceSiteId !== null
                        && $sourceSiteId !== $reference['siteId']
                        && $this->_allows([...$reference, 'siteId' => $sourceSiteId])
                    );
            }

            if (!$decisions[$decisionKey]) {
                $violations[] = "A new or changed Vizy {$reference['usage']} references an element that is unavailable for this field or user.";
            }
        }

        return array_values(array_unique($violations));
    }

    public function assertAuthorized(VizyDocument $candidate, ?VizyDocument $baseline, ?int $sourceSiteId = null): void
    {
        $violations = $this->violations($candidate, $baseline, $sourceSiteId);

        if ($violations !== []) {
            throw new InvalidDocumentException($violations[0]);
        }
    }


    /** Shared field policy for persistence, picker metadata and editor previews. */
    public function canSelectAsset(Asset $asset, VizyField $field, ?User $actor): bool
    {
        if (!$field->availableVolumes) {
            return false;
        }

        $volume = $asset->getVolume();

        if (is_array($field->availableVolumes) && !in_array($volume->uid, $field->availableVolumes, true)) {
            return false;
        }

        if (!$actor) {
            return true;
        }

        if (!$field->showUnpermittedVolumes && !$actor->can("viewAssets:$volume->uid")) {
            return false;
        }

        return $field->showUnpermittedFiles || Craft::$app->getElements()->canView($asset, $actor);
    }


    // Private Methods
    // =========================================================================

    private function _inventory(VizyDocument $document): array
    {
        $inventory = [];

        foreach ($this->_references($document) as $reference) {
            $key = $this->_key($reference);
            $inventory[$key] = ($inventory[$key] ?? 0) + 1;
        }

        return $inventory;
    }

    private function _references(VizyDocument $document): iterable
    {
        $previousLinks = null;

        foreach (DocumentWalk::tipTapNodes($document, true) as $visit) {
            $node = $visit['node'];
            $owningDocument = $visit['document'];
            $field = $owningDocument->field();
            $links = [];

            foreach ($node['marks'] ?? [] as $mark) {
                if (is_array($mark) && ($mark['type'] ?? null) === 'link' && is_array($mark['attrs'] ?? null)) {
                    $links[] = $mark['attrs'];
                }
            }

            // Formatting part of a link's text splits it across sibling text
            // nodes. Count that run as one link so it stays grandfathered.
            $continues = $previousLinks !== null
                && $previousLinks['document'] === $owningDocument
                && $previousLinks['path'] === $this->_previousSiblingPath($visit['path']);
            $continuedLinks = $continues ? $previousLinks['links'] : [];

            // An unmarked line break, emoji or footnote inside a link's text
            // also splits it, so the run carries on past it to the next node.
            $runLinks = $links === [] && $continues && in_array($node['type'] ?? null, self::LINK_RUN_ATOMS, true)
                ? $continuedLinks
                : $links;
            $previousLinks = ['document' => $owningDocument, 'path' => $visit['path'], 'links' => $runLinks];

            if (!$field instanceof VizyField) {
                continue;
            }

            if (($node['type'] ?? null) === 'image') {
                $attrs = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];
                $assetUid = $attrs['assetUid'] ?? null;

                if (is_string($assetUid) && $assetUid !== '') {
                    yield $this->_uidReference(
                        $field,
                        $owningDocument,
                        $attrs,
                        Asset::class,
                        $assetUid,
                        'image',
                    );
                }

                if (is_array($attrs['link'] ?? null)) {
                    yield from $this->_linkReferences($field, $owningDocument, $attrs['link']);
                }

                if (is_string($attrs['url'] ?? null)) {
                    yield from $this->_legacyReferences($field, $owningDocument, $attrs['url'], 'link');
                }
            }

            foreach ($links as $attrs) {
                if (in_array($attrs, $continuedLinks, true)) {
                    continue;
                }

                yield from $this->_linkReferences($field, $owningDocument, $attrs);
            }
        }
    }

    private function _previousSiblingPath(string $path): ?string
    {
        if (!preg_match('/^(.*\.)(\d+)$/', $path, $matches) || $matches[2] === '0') {
            return null;
        }

        return $matches[1] . ((int)$matches[2] - 1);
    }

    private function _linkReferences(VizyField $field, VizyDocument $document, array $attrs): iterable
    {
        $elementType = match ($attrs['type'] ?? null) {
            'asset' => Asset::class,
            'category' => Category::class,
            'entry' => Entry::class,
            default => null,
        };
        $targetUid = $attrs['targetUid'] ?? null;

        if ($elementType !== null && is_string($targetUid) && $targetUid !== '') {
            yield $this->_uidReference($field, $document, $attrs, $elementType, $targetUid, 'link');
        }

        // Element refs in a link's href or value resolve in the link's own
        // site, as Link::resolveHref() does when rendering.
        foreach (['href', 'value'] as $attribute) {
            if (is_string($attrs[$attribute] ?? null)) {
                yield from $this->_legacyReferences($field, $document, $attrs[$attribute], 'link', $attrs);
            }
        }
    }

    private function _legacyReferences(
        VizyField $field,
        VizyDocument $document,
        string $value,
        string $usage,
        array $linkAttrs = [],
    ): iterable {
        preg_match_all(
            '/(?:#|%23)(entry|asset|category):(\d+)(?:@(\d+))?/i',
            $value,
            $legacyMatches,
            PREG_SET_ORDER,
        );

        foreach ($legacyMatches as $match) {
            $elementType = match (strtolower($match[1])) {
                'asset' => Asset::class,
                'category' => Category::class,
                'entry' => Entry::class,
            };
            $namesSite = isset($match[3]) && $match[3] !== '';

            yield [
                'field' => $field,
                'elementType' => $elementType,
                'lookup' => 'id',
                'target' => (string)$match[2],
                'siteId' => $namesSite ? (int)$match[3] : $this->_siteId($linkAttrs, $document),
                'followsSite' => !$namesSite && $this->_followsSite($linkAttrs),
                'usage' => $usage,
            ];
        }

        preg_match_all(
            '/\{(?P<elementType>[\w\\\\]+):(?P<ref>[^@:\}\|]+)(?:@(?P<site>[^:\}\|]+))?(?::(?P<attr>[^\}\| ]+))?(?:\s*\|\|\s*(?P<fallback>[^\}]+))?\}/',
            $value,
            $refTagMatches,
            PREG_SET_ORDER,
        );

        foreach ($refTagMatches as $match) {
            $elementType = Craft::$app->getElements()->getElementTypeByRefHandle($match['elementType']);

            if (!in_array($elementType, [Asset::class, Category::class, Entry::class], true)) {
                continue;
            }

            $namesSite = ($match['site'] ?? '') !== '';

            yield [
                'field' => $field,
                'elementType' => $elementType,
                'lookup' => is_numeric($match['ref']) ? 'id' : 'ref',
                'target' => (string)$match['ref'],
                'siteId' => $namesSite ? $this->_refSiteId($match['site']) : $this->_siteId($linkAttrs, $document),
                'followsSite' => !$namesSite && $this->_followsSite($linkAttrs),
                'usage' => $usage,
            ];
        }
    }

    private function _uidReference(
        VizyField $field,
        VizyDocument $document,
        array $attrs,
        string $elementType,
        string $uid,
        string $usage,
    ): array {
        return [
            'field' => $field,
            'elementType' => $elementType,
            'lookup' => 'uid',
            'target' => $uid,
            'siteId' => $this->_siteId($attrs, $document),
            'followsSite' => $this->_followsSite($attrs),
            'usage' => $usage,
        ];
    }

    private function _siteId(array $attrs, VizyDocument $document): int
    {
        return Link::resolveSiteId($attrs, $document->siteId())
            ?? (int)Craft::$app->getSites()->getCurrentSite()->id;
    }

    /** Whether a reference resolves in whichever site the owner is in, rather than a fixed one. */
    private function _followsSite(array $attrs): bool
    {
        return Link::resolveSiteId($attrs) === null;
    }

    private function _refSiteId(string $siteReference): int
    {
        if (is_numeric($siteReference)) {
            return (int)$siteReference;
        }

        try {
            $sites = Craft::$app->getSites();
            $site = StringHelper::isUUID($siteReference)
                ? $sites->getSiteByUid($siteReference)
                : $sites->getSiteByHandle($siteReference);
        } catch (Throwable) {
            return 0;
        }

        return $site ? (int)$site->id : 0;
    }

    private function _key(array $reference): string
    {
        $field = $reference['field'];
        $fieldIdentity = $field->uid ?: ($field->handle ?: 'object:' . spl_object_id($field));

        return implode('|', [
            $fieldIdentity,
            $reference['usage'],
            $reference['elementType'],
            $reference['lookup'],
            $reference['target'],
            (string)$reference['siteId'],
        ]);
    }

    private function _allows(array $reference): bool
    {
        try {
            $element = $this->_resolve($reference);
            $elementType = $reference['elementType'];

            if (!$element instanceof $elementType) {
                return false;
            }

            if ($element instanceof Asset) {
                return $this->canSelectAsset($element, $reference['field'], $this->_actor());
            }

            $actor = $this->_actor();

            return !$actor || Craft::$app->getElements()->canView($element, $actor);
        } catch (Throwable) {
            return false;
        }
    }

    private function _resolve(array $reference): ?ElementInterface
    {
        if ($reference['lookup'] === 'id') {
            return Craft::$app->getElements()->getElementById(
                (int)$reference['target'],
                $reference['elementType'],
                $reference['siteId'],
            );
        }

        if ($reference['lookup'] === 'ref') {
            return Craft::$app->getElements()->createElementQuery($reference['elementType'])
                ->siteId($reference['siteId'])
                ->status(null)
                ->ref($reference['target'])
                ->one();
        }

        return Craft::$app->getElements()->getElementByUid(
            $reference['target'],
            $reference['elementType'],
            $reference['siteId'],
        );
    }

    private function _actor(): ?User
    {
        if (!Craft::$app->has('user')) {
            return null;
        }

        $identity = Craft::$app->getUser()->getIdentity();

        return $identity instanceof User ? $identity : null;
    }
}
