<?php
namespace verbb\vizy\helpers;

use verbb\vizy\document\VizyBlock;
use verbb\vizy\document\VizyDocument;
use verbb\vizy\elements\Block as BlockElement;
use verbb\vizy\fields\VizyField;
use verbb\vizy\helpers\Matrix as MatrixHelper;

use Craft;
use craft\base\ElementInterface;
use craft\base\FieldLayoutComponent;
use craft\errors\FieldNotFoundException;
use craft\errors\GqlException;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Matrix;
use craft\models\FieldLayout;

use yii\base\Event;

use LogicException;
use UnexpectedValueException;

/**
 * Applies Block field layout conditions to submitted Vizy content.
 *
 * Craft only sets the fields of a submitted element, or of its nested entries, that the current
 * user can see and edit. Block fields arrive inside the Vizy field's value, so they get the same
 * rule here: a field the user can't see or edit keeps its stored value, and is left at its default
 * on a new Block. Values the user changed are also shaped as Craft's request path would read them.
 */
final class BlockFieldEditability
{
    // Static Methods
    // =========================================================================

    public static function filterRequestValue(VizyDocument $submitted, VizyDocument $stored, ElementInterface $owner, VizyField $field): VizyDocument
    {
        // Craft lets a GraphQL schema token set any field, as there's no user to check.
        if (self::_isUnauthenticatedGqlRequest()) {
            return $submitted;
        }

        $envelope = $submitted->toArray();
        $content = $envelope['content'] ?? [];
        $filtered = self::_filterNodes($content, 'content', $submitted, $stored, $owner, $field);

        if ($filtered === $content) {
            return $submitted;
        }

        $envelope['content'] = $filtered;

        return $field->normalizeValue($envelope, $owner);
    }


    // Private Methods
    // =========================================================================

    private static function _filterNodes(array $nodes, string $basePath, VizyDocument $submitted, ?VizyDocument $stored, ElementInterface $owner, VizyField $field): array
    {
        foreach ($nodes as $index => $node) {
            if (!is_array($node)) {
                continue;
            }

            $path = "{$basePath}.{$index}";

            if (($node['type'] ?? null) === 'vizyBlock') {
                $nodes[$index]['attrs']['fieldSlots'] = self::_filterSlots($submitted->blockFromNode($node, $path), $stored, $owner, $field);
            }

            if (is_array($node['content'] ?? null)) {
                $nodes[$index]['content'] = self::_filterNodes($node['content'], "{$path}.content", $submitted, $stored, $owner, $field);
            }
        }

        return $nodes;
    }

    private static function _filterSlots(VizyBlock $block, ?VizyDocument $stored, ElementInterface $owner, VizyField $field): array
    {
        $slots = $block->rawFieldValues();
        $layout = $block->blockType()?->getFieldLayout();

        if (!$layout) {
            return $slots;
        }

        $placements = self::_placements($layout);
        $storedBlock = self::_storedBlock($stored, $block);
        $storedSlots = $storedBlock?->rawFieldValues() ?? [];
        $working = array_intersect_key($storedSlots, $placements);
        $allowed = [];
        $element = null;

        if (self::_hasConditions($layout)) {
            $storedElement = self::_storedElement($stored, $storedBlock);
            $pending = array_intersect_key($slots, $placements);

            // Like Craft, check again after applying values, as they can make other fields visible or editable.
            do {
                $progressed = false;
                $element = self::_element($block, $layout, $placements, $working, $storedElement, $owner, $field);

                foreach (self::_editablePlacementUids($layout, $element) as $uid) {
                    if (isset($allowed[$uid])) {
                        continue;
                    }

                    $allowed[$uid] = true;

                    if (array_key_exists($uid, $pending)) {
                        $working[$uid] = $pending[$uid];
                        unset($pending[$uid]);
                        $progressed = true;
                    }
                }
            } while ($progressed && $pending);
        } else {
            $allowed = array_fill_keys(array_keys($placements), true);
        }

        foreach ($placements as $uid => $placement) {
            if (!isset($allowed[$uid])) {
                if (array_key_exists($uid, $storedSlots)) {
                    $slots[$uid] = $storedSlots[$uid];
                } else {
                    // A new Block, or a field the stored Block doesn't have yet, keeps its default.
                    unset($slots[$uid]);
                }

                continue;
            }

            $hostedField = $placement->getField();

            if ($hostedField instanceof VizyField && array_key_exists($uid, $slots)) {
                // Without conditions here, the Block only needs to own the hosted content.
                $element ??= self::_element($block, $layout, $placements, $working, null, $owner, $field);
                $slots[$uid] = self::_filterHosted($slots[$uid], $storedSlots[$uid] ?? null, $element, $hostedField);
            } elseif (array_key_exists($uid, $slots) && (!array_key_exists($uid, $storedSlots) || $slots[$uid] !== $storedSlots[$uid])) {
                // Untouched fields post their stored value back, which is already in its stored form.
                $slots[$uid] = FieldSlotValues::forRequest($hostedField, $slots[$uid], $storedSlots[$uid] ?? null, $element);
            }
        }

        return $slots;
    }

    private static function _filterHosted(mixed $raw, mixed $storedRaw, BlockElement $owner, VizyField $field): mixed
    {
        $submitted = $field->normalizeValue($raw, $owner);
        $stored = $storedRaw === null ? null : $field->normalizeValue($storedRaw, $owner);
        $envelope = $submitted->toArray();
        $content = $envelope['content'] ?? [];
        $filtered = self::_filterNodes($content, 'content', $submitted, $stored, $owner, $field);

        if ($filtered === $content) {
            return $raw;
        }

        $envelope['content'] = $filtered;

        return $envelope;
    }

    /**
     * @return array<string, CustomField>
     */
    private static function _placements(FieldLayout $layout): array
    {
        $placements = [];

        foreach ($layout->getCustomFieldElements() as $placement) {
            try {
                $placement->getField();
            } catch (FieldNotFoundException) {
                continue;
            }

            $placements[$placement->uid] = $placement;
        }

        return $placements;
    }

    private static function _hasConditions(FieldLayout $layout): bool
    {
        // Plugins can hide layout elements without a condition.
        if (Event::hasHandlers(FieldLayoutComponent::class, FieldLayoutComponent::EVENT_DEFINE_SHOW_IN_FORM)) {
            return true;
        }

        foreach ($layout->getTabs() as $tab) {
            if ($tab->hasConditions()) {
                return true;
            }

            foreach ($tab->getElements() as $layoutElement) {
                if ($layoutElement instanceof CustomField && $layoutElement->hasConditions()) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Matches Craft's visible and editable custom fields, which also respects tab conditions.
     */
    private static function _editablePlacementUids(FieldLayout $layout, BlockElement $element): array
    {
        $uids = [];

        foreach ($layout->getTabs() as $tab) {
            if (isset($tab->uid) && !$tab->showInForm($element)) {
                continue;
            }

            foreach ($tab->getElements() as $layoutElement) {
                if (
                    $layoutElement instanceof CustomField &&
                    isset($layoutElement->uid) &&
                    $layoutElement->showInForm($element) &&
                    $layoutElement->editable($element)
                ) {
                    $uids[] = $layoutElement->uid;
                }
            }
        }

        return $uids;
    }

    /**
     * A Block element holding the given slot values, to evaluate conditions against. It's set up like the
     * Block the form renders, with the stored Block's anchor and Matrix rows unless rows were submitted.
     */
    private static function _element(VizyBlock $block, FieldLayout $layout, array $placements, array $slots, ?BlockElement $storedElement, ElementInterface $owner, VizyField $field): BlockElement
    {
        $element = new BlockElement();
        $element->setOwner($owner);
        $element->setField($field);
        $element->setBlockUid($block->uid());
        $element->setType($block->blockType());
        $element->setFieldLayout($layout);
        $anchor = $storedElement?->getMatrixAnchor();

        if ($anchor) {
            $element->id = $anchor->id;
            $element->setMatrixAnchor($anchor);
        }

        foreach ($placements as $uid => $placement) {
            $craftField = $placement->getField();

            if ($craftField instanceof Matrix) {
                if (array_key_exists($uid, $slots)) {
                    $element->setFieldValue($craftField->handle, MatrixHelper::normalizeContent($craftField, $slots[$uid], $anchor ?? $element));
                } elseif ($storedElement) {
                    $element->setFieldValue($craftField->handle, $storedElement->getFieldValue($craftField->handle));
                }

                continue;
            }

            if (array_key_exists($uid, $slots)) {
                $element->setFieldValue($craftField->handle, FieldSlotValues::forSetFieldValue($craftField, $slots[$uid], $element));

                // Conditions must read a cleared field as the form and the saved Block do.
                if ($slots[$uid] === null) {
                    $element->normalizeStoredEmptyValue($craftField);
                }
            }
        }

        return $element;
    }

    private static function _storedElement(?VizyDocument $stored, ?VizyBlock $storedBlock): ?BlockElement
    {
        if (!$stored || !$storedBlock?->blockType()?->getFieldLayout()) {
            return null;
        }

        try {
            return $stored->blockElement($storedBlock);
        } catch (LogicException) {
            // Stored Matrix content that can't be resolved leaves the Block without rows to evaluate.
            return null;
        }
    }

    private static function _storedBlock(?VizyDocument $stored, VizyBlock $block): ?VizyBlock
    {
        try {
            $storedBlock = $stored?->findBlock($block->uid());
        } catch (UnexpectedValueException) {
            // Stored content with a repeated Block UID can't identify which one was submitted.
            return null;
        }

        // A Block that changed type has none of its new fields stored yet.
        return $storedBlock?->blockTypeUid() === $block->blockTypeUid() ? $storedBlock : null;
    }

    private static function _isUnauthenticatedGqlRequest(): bool
    {
        try {
            $schema = Craft::$app->getGql()->getActiveSchema();
        } catch (GqlException) {
            return false;
        }

        // Schemas can only be bound to a user from Craft 5.12.
        return !isset($schema->user);
    }
}
