<?php
namespace verbb\vizy;

use verbb\vizy\base\PluginTrait;
use verbb\vizy\base\Routes;
use verbb\vizy\elements\Block as BlockElement;
use verbb\vizy\elements\MatrixAnchor;
use verbb\vizy\fields\VizyField;
use verbb\vizy\gql\GqlElementAccess;
use verbb\vizy\gql\types\ArrayType;
use verbb\vizy\gql\types\VizyDocumentType;
use verbb\vizy\integrations\feedme\fields\Vizy as FeedMeVizyField;
use verbb\vizy\models\Settings;
use verbb\vizy\services\BlockTypes;
use verbb\vizy\services\EditorConfigs;
use verbb\vizy\utilities\SupportUtility;

use Craft;
use craft\base\Element;
use craft\base\Plugin;
use craft\elements\ContentBlock;
use craft\elements\Entry;
use craft\events\CreateFieldLayoutFormEvent;
use craft\events\DefineFieldLayoutCustomFieldsEvent;
use craft\events\InvalidateElementCachesEvent;
use craft\events\ModelEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterGqlTypesEvent;
use craft\fieldlayoutelements\CustomField;
use craft\helpers\UrlHelper;
use craft\models\FieldLayout;
use craft\services\Elements;
use craft\services\Drafts;
use craft\services\Fields;
use craft\services\Gc;
use craft\services\Gql;
use craft\services\ProjectConfig;
use craft\services\Utilities;
use craft\web\Controller;
use craft\web\Response;

use yii\base\ActionEvent;
use yii\base\Event;
use yii\db\Connection;
use yii\web\BadRequestHttpException;

use craft\feedme\events\RegisterFeedMeFieldsEvent;
use craft\feedme\services\Fields as FeedMeFields;

class Vizy extends Plugin
{
    // Traits
    // =========================================================================

    use PluginTrait;
    use Routes;


    // Properties
    // =========================================================================

    public bool $hasCpSettings = true;
    public string $schemaVersion = '1.0.9';


    // Public Methods
    // =========================================================================

    public function init(): void
    {
        parent::init();

        self::$plugin = $this;

        $this->_registerFieldTypes();
        $this->_registerElementTypes();
        $this->_registerProjectConfigEventHandlers();
        $this->_registerGraphQl();
        $this->_registerEventHandlers();
        Craft::$app->getView()->registerCpTwigExtension(new web\twig\VizyCpExtension());

        if (Craft::$app->getRequest()->getIsCpRequest()) {
            $this->_registerCpRoutes();
            Event::on(\craft\web\View::class, \craft\web\View::EVENT_BEGIN_PAGE, [\verbb\vizy\services\BrowserDiagnostics::class, 'registerAssets']);
        }
    }

    public function getSettingsResponse(): mixed
    {
        return Craft::$app->getResponse()->redirect(UrlHelper::cpUrl('vizy/settings'));
    }


    // Protected Methods
    // =========================================================================

    protected function createSettingsModel(): Settings
    {
        return new Settings();
    }


    // Private Methods
    // =========================================================================

    private function _registerFieldTypes(): void
    {
        Event::on(Fields::class, Fields::EVENT_REGISTER_FIELD_TYPES, function(RegisterComponentTypesEvent $event) {
            $event->types[] = VizyField::class;
        });
    }

    private function _registerElementTypes(): void
    {
        Event::on(Elements::class, Elements::EVENT_REGISTER_ELEMENT_TYPES, function(RegisterComponentTypesEvent $event) {
            $event->types[] = MatrixAnchor::class;
        });
    }

    private function _registerProjectConfigEventHandlers(): void
    {
        Craft::$app->getProjectConfig()
            ->onAdd(BlockTypes::PROJECT_CONFIG_PATH . '.{uid}', [$this->getBlockTypes(), 'handleChangedBlockType'])
            ->onUpdate(BlockTypes::PROJECT_CONFIG_PATH . '.{uid}', [$this->getBlockTypes(), 'handleChangedBlockType'])
            ->onRemove(BlockTypes::PROJECT_CONFIG_PATH . '.{uid}', [$this->getBlockTypes(), 'handleDeletedBlockType'])
            ->onAdd(EditorConfigs::PROJECT_CONFIG_PATH . '.{id}', [$this->getEditorConfigs(), 'handleChangedConfig'])
            ->onUpdate(EditorConfigs::PROJECT_CONFIG_PATH . '.{id}', [$this->getEditorConfigs(), 'handleChangedConfig'])
            ->onRemove(EditorConfigs::PROJECT_CONFIG_PATH . '.{id}', [$this->getEditorConfigs(), 'handleDeletedConfig']);
    }

    private function _registerGraphQl(): void
    {
        Event::on(Gql::class, Gql::EVENT_REGISTER_GQL_TYPES, function(RegisterGqlTypesEvent $event) {
            $event->types[] = VizyDocumentType::class;
            $event->types[] = ArrayType::class;
            $event->types[] = \verbb\vizy\gql\interfaces\VizyNodeInterface::class;
            $event->types[] = \verbb\vizy\gql\interfaces\VizyMarkInterface::class;
            $event->types[] = \verbb\vizy\gql\interfaces\VizyBlockInterface::class;
        });

        // Share link and image lookups across one query's resolvers.
        Event::on(Gql::class, Gql::EVENT_BEFORE_EXECUTE_GQL_QUERY, [GqlElementAccess::class, 'beginQuery']);
        Event::on(Gql::class, Gql::EVENT_AFTER_EXECUTE_GQL_QUERY, [GqlElementAccess::class, 'endQuery']);
    }

    private function _registerEventHandlers(): void
    {
        Event::on(Utilities::class, Utilities::EVENT_REGISTER_UTILITIES, function(RegisterComponentTypesEvent $event) {
            $event->types[] = SupportUtility::class;
        });

        Event::on(Elements::class, Elements::EVENT_INVALIDATE_CACHES, function(InvalidateElementCachesEvent $event) {
            // Raw migrations invalidate all element caches after their outer
            // commit. Reload persisted validation state in long-lived callers.
            if (in_array('element', $event->tags, true)) {
                $this->getContentBaselines()->clear();
                $this->getContentVersions()->clear();
            }
        });
        Event::on(Fields::class, Fields::EVENT_AFTER_SAVE_FIELD_LAYOUT, [$this->getBlockTypes(), 'handleAfterSaveFieldLayout']);
        Event::on(Elements::class, Elements::EVENT_AFTER_SAVE_ELEMENT, [$this->getAssetUploads(), 'handleAfterSave']);
        Event::on(Response::class, Response::EVENT_BEFORE_SEND, [$this->getEditorAcknowledgements(), 'augmentResponse']);
        Event::on(Drafts::class, Drafts::EVENT_AFTER_CREATE_DRAFT, [$this->getEditorAcknowledgements(), 'collectDraftIdentity']);
        // Baselines and draft ownership read while promoting describe the content
        // before it. Cleared once the outermost transaction commits, so a
        // rolled-back apply keeps its cache.
        Event::on(Drafts::class, Drafts::EVENT_AFTER_APPLY_DRAFT, fn() => $this->getContentBaselines()->clearAfterCommit());
        // Craft deletes a draft once it has applied it. Recovery skips that delete, as the
        // draft's content now lives in the canonical owner.
        Event::on(Drafts::class, Drafts::EVENT_BEFORE_APPLY_DRAFT, [$this->getContentRecovery(), 'handleBeforeApplyDraft']);
        Event::on(Drafts::class, Drafts::EVENT_AFTER_APPLY_DRAFT, [$this->getContentRecovery(), 'handleAfterApplyDraft']);
        // A long-running process, such as a queue worker or an import, can save
        // the same owner again. Its next save must read the content this one
        // committed, not the baseline cached before it.
        Event::on(Elements::class, Elements::EVENT_AFTER_SAVE_ELEMENT, fn() => $this->getContentBaselines()->clearAfterCommit());

        // Matrix anchor reference checks read every element written in the same transaction again, since a
        // rolled-back savepoint can restore its content. Registered first on the service itself, so no other
        // handler that marks the event handled can hide the write.
        $elements = Craft::$app->getElements();

        foreach ([
            Elements::EVENT_BEFORE_SAVE_ELEMENT,
            Elements::EVENT_AFTER_SAVE_ELEMENT,
            Elements::EVENT_BEFORE_DELETE_ELEMENT,
            Elements::EVENT_AFTER_DELETE_ELEMENT,
            Elements::EVENT_AFTER_DELETE_FOR_SITE,
        ] as $name) {
            $elements->on($name, [$this->getAnchors(), 'handleReferenceWrite'], null, false);
        }

        // Craft's trash purge removes an anchor's owner without element events, leaving the anchor and its Matrix rows.
        Event::on(Gc::class, Gc::EVENT_RUN, fn() => $this->getAnchors()->handleGarbageCollection());
        // Craft points relation fields and the relations table at the element that prevails in a merge, such as an
        // asset replaced by moving another with the same name. Vizy's own references need the same update.
        Event::on(Elements::class, Elements::EVENT_AFTER_MERGE_ELEMENTS, fn($event) => $this->getMergedElementReferences()->handleAfterMergeElements($event));
        Event::on(Response::class, Response::EVENT_BEFORE_SEND, [\verbb\vizy\helpers\ConflictResponse::class, 'beforeSend']);
        $db = Craft::$app->getDb();
        $db->on(Connection::EVENT_COMMIT_TRANSACTION, [$this->getEditorAcknowledgements(), 'handleTransactionCommit']);
        $db->on(Connection::EVENT_ROLLBACK_TRANSACTION, [$this->getEditorAcknowledgements(), 'handleTransactionRollback']);
        $db->on(Connection::EVENT_COMMIT_TRANSACTION, [$this->getAssetUploads(), 'handleTransactionCommit']);
        $db->on(Connection::EVENT_ROLLBACK_TRANSACTION, [$this->getAssetUploads(), 'handleTransactionRollback']);
        $db->on(Connection::EVENT_COMMIT_TRANSACTION, [$this->getAnchors(), 'handleTransactionEnd']);
        $db->on(Connection::EVENT_ROLLBACK_TRANSACTION, [$this->getAnchors(), 'handleTransactionEnd']);

        // Nested fields inside Vizy blocks should never render as static/read-only.
        Event::on(FieldLayout::class, FieldLayout::EVENT_CREATE_FORM, function(CreateFieldLayoutFormEvent $event) {
            $element = $event->element;

            if ($element instanceof BlockElement) {
                $event->static = false;

                return;
            }

            if ($element instanceof MatrixAnchor) {
                $event->static = false;

                return;
            }

            if ($element instanceof Entry && $element->getOwner() instanceof BlockElement) {
                $event->static = false;
            }

            if ($element instanceof Entry && $element->getOwner() instanceof MatrixAnchor) {
                $event->static = false;
            }
        });

        // Block Type FLD: hide nested-owner fields from the existing-field library.
        // (New-field type menus are gated separately via vizyBlockTypeLayout + JS.)
        Event::on(FieldLayout::class, FieldLayout::EVENT_DEFINE_CUSTOM_FIELDS, function(DefineFieldLayoutCustomFieldsEvent $event) {
            $layout = $event->sender;

            if (!$layout instanceof FieldLayout || $layout->type !== BlockElement::class) {
                return;
            }

            $lifecycle = self::getInstance()?->getFieldLifecycle();

            if (!$lifecycle) {
                return;
            }

            foreach ($event->fields as $groupName => &$fields) {
                $fields = array_values(array_filter(
                    $fields,
                    static function(mixed $element) use ($lifecycle): bool {
                        if (!$element instanceof CustomField) {
                            return true;
                        }

                        $field = $element->getField();

                        return $field !== null && $lifecycle->permitsNewPlacement($field);
                    },
                ));
            }

            unset($fields);
        });

        // Block Type FLD “New field” / edit-field slideout: strip nested-owner types
        // from Craft’s field-type menu when the designer passes vizyBlockTypeLayout=1.
        Event::on(Fields::class, Fields::EVENT_REGISTER_FIELD_TYPES, function(RegisterComponentTypesEvent $event) {
            $request = Craft::$app->getRequest();

            if ($request->getIsConsoleRequest() || !$request->getParam('vizyBlockTypeLayout')) {
                return;
            }

            $lifecycle = self::getInstance()?->getFieldLifecycle();

            if (!$lifecycle) {
                return;
            }

            $event->types = array_values(array_filter(
                $event->types,
                static fn(string $class): bool => $lifecycle->permitsNewPlacementClass($class),
            ));
        });

        // Hijack requests to `actions/matrix/create-entry` to handle non-saved-element owners.
        Event::on(Controller::class, Controller::EVENT_BEFORE_ACTION, function(ActionEvent $event) {
            if ($event->action->id == 'create-entry' && $event->sender->id == 'matrix') {
                $ownerElementType = $event->sender->request->getParam('ownerElementType');

                // Only override things if this is coming from a Vizy field
                if ($ownerElementType === BlockElement::class) {
                    // `Response::send()` does not terminate Yii's action pipeline.
                    // Cancel the core Matrix action before dispatching our
                    // ephemeral-owner implementation, otherwise Craft attempts
                    // to resolve the Vizy Block as a persisted element afterward.
                    $event->isValid = false;
                    Craft::$app->runAction('vizy/field/create-matrix-entry')->send();
                }
            }
        });

        // Vizy's own Paste renders rows through matrix/create-entry. Craft's
        // bulk-duplicate would save pasted rows straight onto a Block's live
        // MatrixAnchor, so refuse it for editors opened before that change.
        Event::on(Controller::class, Controller::EVENT_BEFORE_ACTION, function(ActionEvent $event) {
            if ($event->sender->id !== 'elements' || $event->action->id !== 'bulk-duplicate') {
                return;
            }

            $attributes = $event->sender->request->getBodyParam('newAttributes', []);

            foreach (['ownerId', 'primaryOwnerId'] as $key) {
                $ownerId = is_array($attributes) ? (int)($attributes[$key] ?? 0) : 0;

                if ($ownerId === -1 || ($ownerId > 0 && Craft::$app->getElements()->getElementTypeById($ownerId) === MatrixAnchor::class)) {
                    throw new BadRequestHttpException(Craft::t('vizy', 'Matrix entries can’t be pasted into Vizy Blocks this way. Reload the page, then try again.'));
                }
            }
        });

        // Pending Matrix rows are deliberately not persisted by the form endpoint.
        // Their condition refresh must use the same signed placement as creation.
        Event::on(Controller::class, Controller::EVENT_BEFORE_ACTION, function(ActionEvent $event) {
            if ($event->sender->id !== 'elements' || $event->action->id !== 'update-field-layout') {
                return;
            }

            $namespace = (string)$event->sender->request->getHeaders()->get('X-Craft-Namespace');

            if (preg_match('/^vizyHost\[[A-Za-z0-9_-]+\]\[[^\]]+\]\[fields\]\[fields\]\[[^\]]+\]\[entries\]\[uid:[^\]]+\]$/D', $namespace)) {
                $event->isValid = false;
                Craft::$app->end(0, Craft::$app->runAction('vizy/field/refresh-matrix-entry'));
            }
        });

        // Content Blocks within Vizy Blocks will try and save immediately, so we need to prevent that.
        Event::on(ContentBlock::class, ContentBlock::EVENT_BEFORE_SAVE, function(ModelEvent $event) {
            $contentBlock = $event->sender;

            if ($contentBlock->getOwner() instanceof BlockElement) {
                $event->isValid = false;
            }
        });

        Event::on(Element::class, Element::EVENT_BEFORE_DELETE, function(ModelEvent $event) {
            Vizy::$plugin->getAnchors()->prepareOwnerDeletion($event->sender);
        });

        Event::on(Element::class, Element::EVENT_AFTER_RESTORE, function(Event $event) {
            Vizy::$plugin->getAnchors()->restoreAnchorsForOwner($event->sender);
        });

        if (class_exists(FeedMeFields::class)) {
            Event::on(FeedMeFields::class, FeedMeFields::EVENT_REGISTER_FEED_ME_FIELDS, function(RegisterFeedMeFieldsEvent $event) {
                $event->fields[] = FeedMeVizyField::class;
            });
        }
    }
}
