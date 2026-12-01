<?php
namespace verbb\vizy\elements;

use verbb\vizy\elements\conditions\BlockCondition;
use verbb\vizy\fields\VizyField;
use verbb\vizy\models\BlockType;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\elements\conditions\ElementConditionInterface;
use craft\elements\User;
use craft\fields\Money;
use craft\fields\Number;
use craft\fields\Range;
use craft\models\FieldLayout;

class Block extends Element
{
    // Static Methods
    // =========================================================================

    public static function isLocalized(): bool
    {
        return true;
    }

    public static function createCondition(): ElementConditionInterface
    {
        return Craft::createObject(BlockCondition::class, [static::class]);
    }


    // Properties
    // =========================================================================

    private ?FieldLayout $_fieldLayout = null;
    private ?ElementInterface $_owner = null;
    private ?BlockType $_type = null;
    private ?VizyField $_field = null;
    private string $_blockUid = '';
    private ?MatrixAnchor $_matrixAnchor = null;
    private bool $_readingStoredValue = false;


    // Public Methods
    // =========================================================================

    /**
     * Craft treats an element with no site settings as fresh, and gives a fresh element's empty fields
     * their Default Value. A Block never has site settings, so it stays fresh, which a new Block's
     * untouched fields rely on to get their defaults.
     */
    public function getIsFresh(): bool
    {
        return !$this->_readingStoredValue && parent::getIsFresh();
    }

    /**
     * Reads a cleared Number, Money or Range field as empty rather than as its Default Value, as Craft does
     * for a saved element. A slot that holds `null` was cleared, while a slot the Block doesn't have yet
     * still gets its default. Other field types keep reading a `null` slot as they always have.
     */
    public function normalizeStoredEmptyValue(FieldInterface $field): void
    {
        if (!$field instanceof Number && !$field instanceof Money && !$field instanceof Range) {
            return;
        }

        $this->_readingStoredValue = true;

        try {
            $this->getFieldValue($field->handle);
        } finally {
            $this->_readingStoredValue = false;
        }
    }

    public function getMatrixAnchor(): ?MatrixAnchor
    {
        return $this->_matrixAnchor;
    }

    public function setMatrixAnchor(?MatrixAnchor $anchor): void
    {
        $this->_matrixAnchor = $anchor;
    }

    public function getFieldLayout(): ?FieldLayout
    {
        return $this->_fieldLayout;
    }

    public function setFieldLayout(?FieldLayout $fieldLayout): void
    {
        $this->_fieldLayout = $fieldLayout;
    }

    public function getType(): BlockType
    {
        if (!$this->_type) {
            throw new \LogicException('Vizy Block Element has no Block Type context.');
        }

        return $this->_type;
    }

    public function setType(BlockType $type): void
    {
        $this->_type = $type;
    }

    public function getField(): VizyField
    {
        if (!$this->_field) {
            throw new \LogicException('Vizy Block Element has no Vizy field context.');
        }

        return $this->_field;
    }

    public function setField(VizyField $field): void
    {
        $this->_field = $field;
    }

    public function getBlockUid(): string
    {
        return $this->_blockUid;
    }

    public function setBlockUid(string $uid): void
    {
        $this->_blockUid = $uid;
    }

    public function getOwner(): ElementInterface
    {
        if (!$this->_owner) {
            throw new \LogicException('Vizy Block Element has no owner context.');
        }

        return $this->_owner;
    }

    public function setOwner(ElementInterface $owner): void
    {
        $this->_owner = $owner;
        $this->siteId = $owner->siteId;
    }

    public function canSave(User $user): bool
    {
        $owner = \verbb\vizy\helpers\EmbeddedOwners::scope($this)['owner'] ?? $this->getOwner();

        if ($owner instanceof ElementInterface) {
            return Craft::$app->getElements()->canSave($owner, $user);
        }

        return false;
    }

}
