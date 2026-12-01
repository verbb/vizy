<?php
namespace verbb\vizy\helpers;

use verbb\vizy\fields\VizyField;

use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\fields\BaseRelationField;
use craft\fields\Checkboxes;
use craft\fields\Date;
use craft\fields\Link;
use craft\fields\MultiSelect;
use craft\fields\PlainText;
use craft\fields\Table;
use craft\helpers\Json;

use DateTimeInterface;

/**
 * Prepares Block fieldSlots values before Element::setFieldValue.
 *
 * Client transport and legacy stored shapes sometimes differ from what Craft
 * field normalizeValue expects on an ephemeral Block.
 */
final class FieldSlotValues
{
    // Static Methods
    // =========================================================================

    /**
     * Shape a raw fieldSlots value for Element::setFieldValue.
     *
     * `$raw` is the value from Block `attrs.fieldSlots[placementUid]`.
     */
    public static function forSetFieldValue(
        FieldInterface $field,
        mixed $raw,
        ?ElementInterface $element = null,
    ): mixed {
        // Hosted Vizy: convert V3 bare lists/strings via the nested field's
        // provenance before the Block form / serializer touch the value.
        // Element::setFieldValue will normalize again; VizyDocument is idempotent.
        if ($field instanceof VizyField && $element !== null) {
            return $field->normalizeValue($raw, $element);
        }

        // Vizy 3 nested some Craft values as JSON text inside TipTap fieldSlots
        // (Link objects, Checkboxes arrays, relation id lists, Tables). Only
        // those structured field types decode — never Plain Text / other text,
        // or legitimate `["red","blue"]` content becomes an array and throws.
        if (self::_needsLegacyJsonTextDecode($field) && is_string($raw) && $raw !== '' && ($raw[0] === '{' || $raw[0] === '[')) {
            $decoded = Json::decodeIfJson($raw);

            if ($decoded !== $raw) {
                $raw = $decoded;
            }
        }

        if ($field instanceof Date && is_array($raw)) {
            return self::collapseDateRequestScalars($raw);
        }

        return $raw;
    }

    /**
     * Shape a submitted fieldSlots value that differs from the stored one.
     *
     * Block fields are set with Element::setFieldValue, which reads values in their stored
     * form, so typed text would have its emoji shortcodes, such as `:smile:`, turned into emoji.
     * Plain Text takes Craft's stored form of the submitted text instead, with its shortcodes
     * escaped, as the same field on an entry would. Already escaped text is left as it is.
     *
     * A Date field that shows its time zone stores `{date, tz}`, but MCP reads and sends it as an
     * ISO-8601 string, which can't name a zone. A string for the same moment as the stored value
     * keeps the stored value, so sending a Block back over MCP doesn't reset its zone.
     */
    public static function forRequest(FieldInterface $field, mixed $raw, mixed $storedRaw = null, ?ElementInterface $element = null): mixed
    {
        if ($field instanceof Date) {
            return self::_isSameZonedDate($field, $raw, $storedRaw, $element) ? $storedRaw : $raw;
        }

        if (!$field instanceof PlainText || !is_string($raw)) {
            return $raw;
        }

        $value = $field->normalizeValueFromRequest($raw, $element);

        return $value === null ? $raw : $field->serializeValue($value, $element);
    }

    /**
     * Craft Date+Time inputHtml emits locale (and sometimes timezone) from both
     * date.twig and time.twig. PHP form POST last-wins; poisoned fieldSlots may
     * still hold string[] from an older craft.generic that promoted duplicates.
     * DateTimeHelper::getLocaleById() requires a string.
     */
    public static function collapseDateRequestScalars(array $value): array
    {
        foreach (['locale', 'timezone'] as $key) {
            if (!array_key_exists($key, $value) || !is_array($value[$key])) {
                continue;
            }

            // Same as PHP last-wins for duplicate form names.
            $last = null;

            foreach ($value[$key] as $item) {
                if (is_string($item) || is_int($item) || is_float($item)) {
                    $last = (string)$item;
                }
            }

            if ($last !== null) {
                $value[$key] = $last;
            } else {
                unset($value[$key]);
            }
        }

        return $value;
    }

    private static function _isSameZonedDate(Date $field, mixed $raw, mixed $storedRaw, ?ElementInterface $element): bool
    {
        if (!$field->showTimeZone || !is_string($raw) || !is_array($storedRaw) || !isset($storedRaw['tz'])) {
            return false;
        }

        $submitted = $field->normalizeValue($raw, $element);
        $stored = $field->normalizeValue($storedRaw, $element);

        return $submitted instanceof DateTimeInterface
            && $stored instanceof DateTimeInterface
            && $submitted->getTimestamp() === $stored->getTimestamp();
    }

    /**
     * Field types whose Vizy 3 TipTap storage used JSON text for structured
     * values. Text-like fields must never infer format from the first character.
     */
    private static function _needsLegacyJsonTextDecode(FieldInterface $field): bool
    {
        return $field instanceof Link
            || $field instanceof Checkboxes
            || $field instanceof MultiSelect
            || $field instanceof Table
            || $field instanceof BaseRelationField;
    }
}
