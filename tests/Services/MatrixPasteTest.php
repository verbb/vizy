<?php

declare(strict_types=1);

use craft\db\Query;
use craft\elements\Entry;
use craft\elements\User;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use Tests\Support\Fixtures\AssetSpikeFixture;
use Tests\Support\Fixtures\MatrixSupportFixture;
use Tests\Support\WebControllerHarness;
use verbb\vizy\controllers\FieldController;
use verbb\vizy\elements\MatrixAnchor;
use verbb\vizy\services\FieldLayoutForms;
use verbb\vizy\Vizy;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;

/**
 * Craft's Matrix Paste inside a Vizy Block asks Vizy's create-entry endpoint for
 * a render-only copy of each copied row, as the row's Duplicate action does.
 */
function pasteFixture(): array
{
    $admin = AssetSpikeFixture::ensureAdminUser();
    $f = new MatrixSupportFixture();
    $target = $f->save([$f->block('paste-target', $f->payload(['Target row']))]);
    $sourceOwner = new Entry([
        'sectionId' => $target->sectionId,
        'typeId' => $target->typeId,
        'siteId' => $target->siteId,
        'title' => 'Paste source',
        'authorId' => $admin->id,
    ]);
    expect(Craft::$app->getElements()->saveElement($sourceOwner))->toBeTrue();
    $sourceOwner = $f->save([$f->block('paste-source', $f->payload(['Source row']))], $sourceOwner);

    return [
        'f' => $f,
        'target' => $target,
        'anchor' => Vizy::$plugin->getAnchors()->getAnchor($target, $f->field, 'paste-target'),
        'source' => $f->rows('paste-source', $sourceOwner)[0],
        'sourceOwner' => $sourceOwner,
    ];
}

/** Calls the create-entry endpoint as Craft's Matrix input would, inside the signed Block placement. */
function pasteRequest(array $fixture, int $sourceId, string $blockUid = 'paste-target', ?MatrixAnchor $anchor = null, ?int $entryTypeId = null): array
{
    $f = $fixture['f'];
    WebControllerHarness::beginWebRequest([], 'vizy/field/create-matrix-entry', false);
    try {
        Craft::$app->getRequest()->setIsCpRequest(true);
        $context = Vizy::$plugin->getEditorContexts()->issue($fixture['target'], $f->field);
        unset($context['token']);
        $context['matrixBlockUid'] = $blockUid;
        $context['matrixBlockTypeUid'] = $f->blockType->uid;
        $context['matrixAnchorUid'] = $anchor?->uid;
        $token = rtrim(strtr(base64_encode(Craft::$app->getSecurity()->hashData(Json::encode($context))), '+/', '-_'), '=');
        $segment = FieldLayoutForms::blockNamespaceSegment($blockUid);
        $body = [
            'fieldId' => $f->matrix->id,
            'entryTypeId' => $entryTypeId ?? $f->rowType->id,
            'ownerId' => $anchor?->id ?? -1,
            'ownerElementType' => \verbb\vizy\elements\Block::class,
            'siteId' => $fixture['target']->siteId,
            'namespace' => "vizyHost[$token][$segment][fields][fields][{$f->matrix->handle}]",
            'staticEntries' => false,
            'duplicate' => $sourceId,
        ];
        Craft::$app->getRequest()->setBodyParams($body);

        return (new FieldController('field', Vizy::$plugin))->actionCreateMatrixEntry()->data;
    } finally {
        WebControllerHarness::endWebRequest();
    }
}

function pasteElementCount(): int
{
    return (int)(new Query())->from('{{%elements}}')->count();
}

afterEach(function() {
    AssetSpikeFixture::ensureAdminUser();
});

it('renders a row pasted from another entry’s Block without saving anything', function() {
    $fixture = pasteFixture();
    $before = pasteElementCount();

    $result = pasteRequest($fixture, $fixture['source']->id, anchor: $fixture['anchor']);

    expect($result['blockHtml'])->toContain('Source row')
        // The rendered row is a new entry, not the source row.
        ->and($result['blockHtml'])->not->toContain($fixture['source']->uid)
        ->and(pasteElementCount())->toBe($before)
        ->and(array_map(fn(Entry $row) => $row->getFieldValue($fixture['f']->text->handle), $fixture['f']->rows('paste-target', $fixture['target'])))
            ->toBe(['Target row'])
        ->and(array_map(fn(Entry $row) => $row->id, $fixture['f']->rows('paste-source', $fixture['sourceOwner'])))
            ->toBe([$fixture['source']->id]);
});

it('renders a pasted row in a Block that has never been saved', function() {
    $fixture = pasteFixture();
    $before = pasteElementCount();

    $result = pasteRequest($fixture, $fixture['source']->id, StringHelper::UUID());

    expect($result['blockHtml'])->toContain('Source row')
        ->and($result['matrixAnchorUid'])->toBeNull()
        ->and(pasteElementCount())->toBe($before);
});

it('only pastes Matrix rows of the requested entry type', function() {
    $fixture = pasteFixture();
    $f = $fixture['f'];

    // An entry of the row's own type that isn't a Matrix row: it passes the entry
    // type checks, so only the Matrix row check can refuse it.
    $section = new craft\models\Section([
        'name' => 'Paste rows ' . StringHelper::randomString(6),
        'handle' => 'pasteRows' . StringHelper::randomString(6),
        'type' => craft\models\Section::TYPE_CHANNEL,
    ]);
    $section->setEntryTypes([$f->rowType]);
    $section->setSiteSettings([new craft\models\Section_SiteSettings([
        'siteId' => $fixture['target']->siteId, 'enabledByDefault' => true, 'hasUrls' => false,
    ])]);
    expect(Craft::$app->getEntries()->saveSection($section))->toBeTrue(json_encode($section->getErrors()));
    $standalone = new Entry([
        'sectionId' => $section->id,
        'typeId' => $f->rowType->id,
        'siteId' => $fixture['target']->siteId,
        'title' => 'Not a row',
    ]);
    expect(Craft::$app->getElements()->saveElement($standalone))->toBeTrue(json_encode($standalone->getErrors()));

    expect(fn() => pasteRequest($fixture, $standalone->id, anchor: $fixture['anchor']))
        ->toThrow(BadRequestHttpException::class, "Invalid source element ID: $standalone->id");
    // The same request with a row of that type is accepted.
    expect(pasteRequest($fixture, $fixture['source']->id, anchor: $fixture['anchor'])['blockHtml'])->toContain('Source row');
    // A row can't be pasted as an entry type the target Matrix field doesn't allow.
    expect(fn() => pasteRequest($fixture, $fixture['source']->id, anchor: $fixture['anchor'], entryTypeId: $fixture['target']->typeId))
        ->toThrow(BadRequestHttpException::class);
});

it('refuses to paste a row from another author’s draft unless the author can view peer drafts', function() {
    $fixture = pasteFixture();
    $f = $fixture['f'];
    $admin = AssetSpikeFixture::ensureAdminUser();
    $section = Craft::$app->getEntries()->getSectionById($fixture['target']->sectionId);

    // An unpublished draft by another author, whose Block holds a row.
    $draft = new Entry([
        'sectionId' => $section->id,
        'typeId' => $fixture['target']->typeId,
        'siteId' => $fixture['target']->siteId,
        'title' => 'Peer draft',
        'authorId' => $admin->id,
    ]);
    $draft->setFieldValue($f->field->handle, [
        'type' => 'doc', 'attrs' => ['schemaVersion' => 2],
        'content' => [$f->block('paste-draft', $f->payload(['Draft row']))],
    ]);
    expect(Craft::$app->getDrafts()->saveElementAsDraft($draft, $admin->id))->toBeTrue(json_encode($draft->getErrors()));
    $draftRow = $f->rows('paste-draft', $draft)[0];

    $author = new User([
        'username' => 'pastedraft' . strtolower(StringHelper::randomString(6)),
        'email' => strtolower(StringHelper::randomString(8)) . '@example.test',
        'active' => true,
        'pending' => false,
    ]);
    expect(Craft::$app->getElements()->saveElement($author))->toBeTrue();
    $permissions = [
        'accessCp',
        'editSite:' . Craft::$app->getSites()->getPrimarySite()->uid,
        "viewEntries:$section->uid",
        "viewPeerEntries:$section->uid",
        "saveEntries:$section->uid",
        "savePeerEntries:$section->uid",
    ];
    Craft::$app->getUserPermissions()->reset();
    Craft::$app->getUserPermissions()->saveUserPermissions($author->id, $permissions);

    Craft::$app->getUser()->setIdentity($author);
    try {
        expect(fn() => pasteRequest($fixture, $draftRow->id, anchor: $fixture['anchor']))
            ->toThrow(ForbiddenHttpException::class, 'User not authorized to view this element.');

        AssetSpikeFixture::ensureAdminUser();
        Craft::$app->getUserPermissions()->reset();
        Craft::$app->getUserPermissions()->saveUserPermissions($author->id, [...$permissions, "viewPeerEntryDrafts:$section->uid"]);
        Craft::$app->getUser()->setIdentity($author);

        expect(pasteRequest($fixture, $draftRow->id, anchor: $fixture['anchor'])['blockHtml'])->toContain('Draft row');
    } finally {
        AssetSpikeFixture::ensureAdminUser();
    }
});

it('refuses to paste a row from an entry the author can’t view', function() {
    $fixture = pasteFixture();
    $f = $fixture['f'];
    $section = Craft::$app->getEntries()->getSectionById($fixture['target']->sectionId);
    // The same entry type in a section the author has no permissions for.
    $hidden = new craft\models\Section([
        'name' => 'Paste hidden ' . StringHelper::randomString(6),
        'handle' => 'pasteHidden' . StringHelper::randomString(6),
        'type' => craft\models\Section::TYPE_CHANNEL,
    ]);
    $hidden->setEntryTypes([$fixture['target']->getType()]);
    $hidden->setSiteSettings([new craft\models\Section_SiteSettings([
        'siteId' => $fixture['target']->siteId, 'enabledByDefault' => true, 'hasUrls' => false,
    ])]);
    expect(Craft::$app->getEntries()->saveSection($hidden))->toBeTrue(json_encode($hidden->getErrors()));
    $hiddenOwner = new Entry([
        'sectionId' => $hidden->id,
        'typeId' => $fixture['target']->typeId,
        'siteId' => $fixture['target']->siteId,
        'title' => 'Hidden paste source',
    ]);
    expect(Craft::$app->getElements()->saveElement($hiddenOwner))->toBeTrue();
    $hiddenOwner = $f->save([$f->block('paste-hidden', $f->payload(['Hidden row']))], $hiddenOwner);
    $hiddenRow = $f->rows('paste-hidden', $hiddenOwner)[0];

    $author = new User([
        'username' => 'paste' . strtolower(StringHelper::randomString(6)),
        'email' => strtolower(StringHelper::randomString(8)) . '@example.test',
        'active' => true,
        'pending' => false,
    ]);
    expect(Craft::$app->getElements()->saveElement($author))->toBeTrue();
    // Craft memoizes the known permissions, and drops ones for sections created
    // after that. Earlier tests in the same process may already have built the list.
    Craft::$app->getUserPermissions()->reset();
    Craft::$app->getUserPermissions()->saveUserPermissions($author->id, [
        'accessCp',
        'editSite:' . Craft::$app->getSites()->getPrimarySite()->uid,
        "viewEntries:$section->uid",
        "viewPeerEntries:$section->uid",
        "saveEntries:$section->uid",
        "savePeerEntries:$section->uid",
    ]);
    $own = $f->rows('paste-target', $fixture['target'])[0];
    $before = pasteElementCount();

    Craft::$app->getUser()->setIdentity($author);
    try {
        expect(fn() => pasteRequest($fixture, $hiddenRow->id, anchor: $fixture['anchor']))
            ->toThrow(ForbiddenHttpException::class, 'User not authorized to view this element.');
        // The same author can paste a row from an entry they can view.
        expect(pasteRequest($fixture, $fixture['source']->id, anchor: $fixture['anchor'])['blockHtml'])->toContain('Source row')
            ->and(pasteRequest($fixture, $own->id, anchor: $fixture['anchor'])['blockHtml'])->toContain('Target row');
    } finally {
        AssetSpikeFixture::ensureAdminUser();
    }
    expect(pasteElementCount())->toBe($before);
});

/** Craft's own Paste request, as an editor opened before Vizy's Paste would send it. */
function bulkDuplicateRequest(Entry $row, int $ownerId): void
{
    WebControllerHarness::beginWebRequest([
        'elements' => [['type' => Entry::class, 'id' => $row->id, 'fieldId' => $row->fieldId, 'ownerId' => $row->ownerId, 'siteId' => $row->siteId]],
        'newAttributes' => ['primaryOwnerId' => $ownerId, 'ownerId' => $ownerId, 'fieldId' => $row->fieldId, 'siteId' => $row->siteId],
    ], 'elements/bulk-duplicate');
    try {
        Craft::$app->getRequest()->setIsCpRequest(true);
        $controller = new craft\controllers\ElementsController('elements', Craft::$app);
        $controller->request = Craft::$app->getRequest();
        $controller->response = Craft::$app->getResponse();
        $controller->runAction('bulk-duplicate');
    } finally {
        WebControllerHarness::endWebRequest();
    }
}

it('refuses Craft’s bulk duplicate onto a Vizy Block’s Matrix owner', function() {
    $fixture = pasteFixture();
    $before = pasteElementCount();

    foreach ([$fixture['anchor']->id, -1] as $ownerId) {
        expect(fn() => bulkDuplicateRequest($fixture['source'], $ownerId))
            ->toThrow(BadRequestHttpException::class, 'Matrix entries can’t be pasted into Vizy Blocks this way.');
    }

    expect(pasteElementCount())->toBe($before)
        ->and(array_map(fn(Entry $row) => $row->getFieldValue($fixture['f']->text->handle), $fixture['f']->rows('paste-target', $fixture['target'])))
            ->toBe(['Target row']);
});

it('leaves Craft’s bulk duplicate alone for other owners', function() {
    $fixture = pasteFixture();
    $message = null;

    try {
        bulkDuplicateRequest($fixture['source'], (int)$fixture['target']->id);
    } catch (\Throwable $e) {
        $message = $e->getMessage();
    }

    expect((string)$message)->not->toContain('pasted into Vizy Blocks');
});
