<?php
namespace verbb\vizy\services;

use verbb\vizy\Vizy;
use verbb\vizy\document\DocumentWalk;
use verbb\vizy\document\VizyBlock;
use verbb\vizy\document\VizyDocument;
use verbb\vizy\elements\Block;
use verbb\vizy\fields\VizyField;
use verbb\vizy\helpers\Matrix as MatrixHelper;

use craft\base\Component;
use craft\fields\Matrix;

use RuntimeException;

/**
 * Matrix-in-Block persistence — explicit write boundary.
 *
 * Canonical serialize/fingerprint stay pure. Owner-save serialization calls
 * {@see syncCanonicalTree()} so Matrix Entries land on MatrixAnchor before the
 * JSON snapshot is stored.
 */
final class MatrixPersistence extends Component
{
    // Public Methods
    // =========================================================================

    /**
     * Ensure anchors and sync Matrix fieldSlots onto them for every Block
     * (including Hosted). Mutates `$canonical` content tree in place with
     * `matrixAnchorUid` and stripped Matrix blobs.
     */
    public function syncCanonicalTree(VizyDocument $document, array &$canonical): void
    {
        if (!isset($canonical['content']) || !is_array($canonical['content'])) {
            return;
        }

        $canonical['content'] = $this->_syncNodes($document, $canonical['content'], 'content');
    }

    /**
     * Sync one Block's Matrix placements into `$node` attrs (by reference).
     */
    public function syncBlockNode(VizyDocument $document, VizyBlock $block, array &$node): void
    {
        $layout = $block->blockType()?->getFieldLayout();

        if (!$layout) {
            return;
        }

        foreach ($layout->getCustomFieldElements() as $placement) {
            $field = $placement->getField();

            if (!$field instanceof Matrix) {
                continue;
            }

            $this->_syncMatrixPlacement(
                $document,
                $block,
                $node,
                $field,
                $placement->uid,
                $block->hasRawFieldValue($placement->uid),
            );
        }
    }


    // Private Methods
    // =========================================================================

    private function _syncNodes(VizyDocument $document, array $nodes, string $basePath): array
    {
        foreach ($nodes as $index => $node) {
            if (!is_array($node)) {
                continue;
            }

            $path = "{$basePath}.{$index}";

            if (($node['type'] ?? null) === 'vizyBlock') {
                $block = $document->blockFromNode($node, $path);
                $this->syncBlockNode($document, $block, $node);

                // Hosted Vizy: sync nested documents before embedding them.
                $layout = $block->blockType()?->getFieldLayout();

                if ($layout) {
                    foreach ($layout->getCustomFieldElements() as $placement) {
                        $field = $placement->getField();

                        if (is_a($field, 'verbb\\hyper\\fields\\HyperField') && method_exists($field, 'serializeValueForDb')) {
                            $host = $document->blockElement($block);
                            $node['attrs']['fieldSlots'][$placement->uid] = $field->serializeValueForDb($host->getFieldValue($field->handle), $host);

                            continue;
                        }

                        if (!$field instanceof VizyField) {
                            continue;
                        }

                        $raw = $node['attrs']['fieldSlots'][$placement->uid] ?? null;

                        if (!DocumentWalk::isHostedEnvelope($raw)) {
                            continue;
                        }

                        $nested = Vizy::$plugin->getDocuments()->normalizeValue(
                            $raw,
                            $document->blockElement($block),
                            $field,
                        );
                        $nestedCanonical = $nested->toArray();
                        $this->syncCanonicalTree($nested, $nestedCanonical);
                        $node['attrs']['fieldSlots'][$placement->uid] = $nestedCanonical;
                    }
                }
            }

            if (is_array($node['content'] ?? null)) {
                $node['content'] = $this->_syncNodes($document, $node['content'], "{$path}.content");
            }

            $nodes[$index] = $node;
        }

        return $nodes;
    }

    private function _syncMatrixPlacement(
        VizyDocument $document,
        VizyBlock $block,
        array &$node,
        Matrix $field,
        string $placementUid,
        bool $hasRawValue,
    ): void {
        $owner = $document->owner();
        $vizyField = $document->field();

        while ($owner instanceof Block) {
            $owner = $owner->getOwner();
        }

        if (!$owner || !$vizyField || !$owner->id) {
            throw new RuntimeException('Matrix persistence requires a saved Vizy owner.');
        }

        $documentKey = $document->anchorDocumentKey();
        $priorAnchor = Vizy::$plugin->getAnchors()->getAnchor($owner, $vizyField, $block->uid(), null, $documentKey);
        $referencedAnchor = $block->matrixAnchorUid()
            ? Vizy::$plugin->getAnchors()->getStoredReferencedAnchor(
                $owner,
                $vizyField,
                $block->uid(),
                $block->matrixAnchorUid(),
                $documentKey,
            )
            : null;

        $layout = $block->blockType()?->getFieldLayout();
        $anchor = Vizy::$plugin->getAnchors()->ensureAnchor(
            $owner,
            $vizyField,
            $block->uid(),
            $layout,
            $block->matrixAnchorUid(),
            $documentKey,
        );

        if (!$anchor) {
            throw new RuntimeException('Unable to persist the Vizy Matrix anchor.');
        }

        if ($priorAnchor && $referencedAnchor && $referencedAnchor->id !== $anchor->id) {
            // An interrupted historical draft repair may already have a target
            // anchor. The stored reference still names the authoritative source.
            $referencedAnchor->setFieldLayout($layout);
            Vizy::$plugin->getAnchors()->copyMatrixField($field, $referencedAnchor, $anchor);
        }

        $node['attrs']['matrixAnchorUid'] = $anchor->uid;

        if (!$hasRawValue) {
            // Publishing a persisted draft/revision must copy its snapshot over
            // the existing canonical anchor, even when no Matrix POST is present.
            $sourceOwner = $owner->duplicateOf;

            if ($priorAnchor && $sourceOwner && $sourceOwner->id !== $owner->id) {
                $source = Vizy::$plugin->getAnchors()->getAnchor($sourceOwner, $vizyField, $block->uid(), null, $documentKey);

                if ($source) {
                    $source->setFieldLayout($layout);
                    Vizy::$plugin->getAnchors()->copyMatrixField($field, $source, $anchor);
                }
            }

            Vizy::$plugin->getAnchors()->repairDuplicateMatrixEntries($field, $anchor);

            return;
        }

        $content = $block->rawFieldValue($placementUid);
        // Rows Vizy copied keep every field. Posted rows only set the fields the user can see and edit.
        $isCopy = Vizy::$plugin->getAnchors()->isCopyPayload($content);
        $fieldValue = MatrixHelper::normalizeContent($field, $content, $anchor, !$isCopy);

        Vizy::$plugin->getAnchors()->saveMatrixField($field, $anchor, $fieldValue, false);

        // Craft's nested-element manager already runs the real Entry lifecycle.
        // Replaying field callbacks would duplicate side effects and hide failures.
        unset($node['attrs']['fieldSlots'][$placementUid]);
    }
}
