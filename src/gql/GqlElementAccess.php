<?php
namespace verbb\vizy\gql;

use Craft;
use craft\base\ElementInterface;
use craft\elements\Asset;
use craft\elements\Category;
use craft\elements\Entry;
use craft\elements\User;
use craft\helpers\Gql as GqlHelper;
use craft\services\Elements;

use yii\base\Event;
use yii\base\InvalidConfigException;

/**
 * Schema-aware element projection for GraphQL convenience fields.
 *
 * Distinct from trusted Twig resolution ({@see \verbb\vizy\marks\Link::resolveHref}):
 * GraphQL must not return elements or URLs the active schema cannot query.
 * Fail closed (null) when there is no active schema or the entity is out of scope.
 */
final class GqlElementAccess
{
    // Static Methods
    // =========================================================================

    public static function elementByUid(string $uid, string $elementType, ?int $siteId = null): ?ElementInterface
    {
        if ($uid === '' || !self::hasActiveSchema() || !in_array($elementType, [Asset::class, Entry::class, Category::class], true)) {
            return null;
        }

        // Repeated links and images share one lookup within a GraphQL query. The
        // memo holds the result after the scope and permission checks below, keyed
        // by the schema they ran against and the site the lookup resolved to. A null
        // site means the request's current site, which is fixed during a query.
        $key = self::_schemaKey() . '|' . $elementType . '|' . $uid . '|' . ($siteId ?? '');

        if (self::$_lookups !== null && array_key_exists($key, self::$_lookups)) {
            return self::$_lookups[$key];
        }

        // Use public-query defaults; the Elements service explicitly includes
        // disabled elements, drafts, and revisions in its UID lookup.
        $element = $elementType::find()->uid($uid)->siteId($siteId)->one();
        $result = $element instanceof $elementType && self::allowsElement($element) ? $element : null;

        if (self::$_lookups !== null) {
            self::$_lookups[$key] = $result;
        }

        return $result;
    }

    /**
     * Starts memoizing lookups for one GraphQL query. Each query starts empty, so
     * lookups never carry over to a later query. While it runs, saving or deleting
     * any element (such as a mutation field earlier in the same operation) empties
     * the memo, so later fields look their targets up again.
     */
    public static function beginQuery(): void
    {
        self::$_lookups = [];

        // Off first, so a query that never reached endQuery() doesn't leave a second copy.
        Event::off(Elements::class, Elements::EVENT_AFTER_SAVE_ELEMENT, [self::class, 'clearLookups']);
        Event::off(Elements::class, Elements::EVENT_AFTER_DELETE_ELEMENT, [self::class, 'clearLookups']);
        Event::on(Elements::class, Elements::EVENT_AFTER_SAVE_ELEMENT, [self::class, 'clearLookups']);
        Event::on(Elements::class, Elements::EVENT_AFTER_DELETE_ELEMENT, [self::class, 'clearLookups']);
    }

    public static function endQuery(): void
    {
        self::$_lookups = null;

        Event::off(Elements::class, Elements::EVENT_AFTER_SAVE_ELEMENT, [self::class, 'clearLookups']);
        Event::off(Elements::class, Elements::EVENT_AFTER_DELETE_ELEMENT, [self::class, 'clearLookups']);
    }

    public static function clearLookups(): void
    {
        if (self::$_lookups !== null) {
            self::$_lookups = [];
        }
    }

    public static function assetByUid(string $uid, ?int $siteId = null): ?Asset
    {
        $element = self::elementByUid($uid, Asset::class, $siteId);

        return $element instanceof Asset ? $element : null;
    }

    public static function allowsElement(ElementInterface $element): bool
    {
        if (!self::hasActiveSchema()) {
            return false;
        }

        if (!$element->enabled || !$element->getEnabledForSite() || $element->getIsDerivative() || $element->trashed) {
            return false;
        }

        if ($element instanceof Entry && $element->getStatus() !== Entry::STATUS_LIVE) {
            return false;
        }

        // A user-bound schema (OAuth or a personal access token) must also respect
        // the user's own view permissions, such as View peer entries, the same as
        // Craft's own element queries and relation fields do for that schema.
        $user = self::_schemaUser();

        if ($user !== null && !Craft::$app->getElements()->canView($element, $user)) {
            return false;
        }

        try {
            $site = Craft::$app->getSites()->getSiteById($element->siteId);

            if (!$site || !GqlHelper::isSchemaAwareOf('sites.' . $site->uid)) {
                return false;
            }

            if ($element instanceof Asset) {
                if (!GqlHelper::canQueryAssets()) {
                    return false;
                }

                $volume = $element->getVolume();

                return GqlHelper::isSchemaAwareOf('volumes.' . $volume->uid);
            }

            if ($element instanceof Entry) {
                if (!GqlHelper::canQueryEntries()) {
                    return false;
                }

                // Section-owned entries: section scope. Nested entries: field scope.
                if ($element->sectionId) {
                    $section = $element->getSection();

                    if ($section === null) {
                        return false;
                    }

                    return GqlHelper::isSchemaAwareOf('sections.' . $section->uid);
                }

                if ($element->fieldId) {
                    $field = Craft::$app->getFields()->getFieldById($element->fieldId);

                    if ($field === null) {
                        return false;
                    }

                    return GqlHelper::isSchemaAwareOf('nestedentryfields.' . $field->uid);
                }

                return false;
            }

            if ($element instanceof Category) {
                if (!GqlHelper::canQueryCategories()) {
                    return false;
                }

                $group = $element->getGroup();

                return GqlHelper::isSchemaAwareOf('categorygroups.' . $group->uid);
            }
        } catch (InvalidConfigException) {
            return false;
        }

        // Unknown element types are not projected through Vizy GQL convenience.
        return false;
    }

    public static function hasActiveSchema(): bool
    {
        try {
            Craft::$app->getGql()->getActiveSchema();

            return true;
        } catch (\Throwable) {
            return false;
        }
    }


    // Properties
    // =========================================================================

    private static ?array $_lookups = null;


    // Private Methods
    // =========================================================================

    private static function _schemaKey(): string
    {
        try {
            $schema = Craft::$app->getGql()->getActiveSchema();
        } catch (\Throwable) {
            return '';
        }

        // Saved and user-bound schemas have a UID. Fall back to the ID, then to the
        // object itself for schemas built in code.
        return $schema->uid ?? (isset($schema->id) ? 'id:' . $schema->id : 'object:' . spl_object_id($schema));
    }

    private static function _schemaUser(): ?User
    {
        try {
            $schema = Craft::$app->getGql()->getActiveSchema();
        } catch (\Throwable) {
            return null;
        }

        // Schemas can only be bound to a user from Craft 5.12. Token and public
        // schemas have no user, so their schema scope alone decides access.
        return $schema->user ?? null;
    }
}
