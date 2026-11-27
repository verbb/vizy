<?php

declare(strict_types=1);

use craft\elements\Entry;
use craft\elements\User;
use craft\elements\conditions\users\AdminConditionRule;
use craft\helpers\StringHelper;
use Tests\Support\Fixtures\AssetSpikeFixture;
use Tests\Support\Fixtures\MatrixSupportFixture;
use Tests\Support\WebControllerHarness;
use verbb\vizy\Vizy;

/**
 * A copy of a Block made in the control panel carries its Matrix rows as posted
 * values with new UIDs, which the server saves as new rows on the copy's anchor.
 */
beforeEach(function() {
    AssetSpikeFixture::ensureAdminUser();
});

afterEach(function() {
    AssetSpikeFixture::ensureAdminUser();
});

/** The saved document's Block nodes, keyed by Block UID. */
function copyRowsBlocks(MatrixSupportFixture $f, Entry $owner): array
{
    $blocks = [];

    foreach ($f->reload($owner)->getFieldValue($f->field->handle)->toArray()['content'] as $node) {
        $blocks[$node['attrs']['blockUid']] = $node;
    }

    return $blocks;
}

/** Rows as the editor's copy posts them: new UIDs as bare keys, in sortOrder and on each row. */
function copyRowsPayload(MatrixSupportFixture $f, array $fields): array
{
    $entries = [];

    foreach ($fields as $values) {
        $uid = StringHelper::UUID();
        $entries[$uid] = ['type' => $f->rowType->handle, 'enabled' => '1', 'uid' => $uid, 'fields' => $values];
    }

    return ['entries' => $entries, 'sortOrder' => array_keys($entries)];
}

it('reports whether each Block’s Matrix field has rows when its fields are rendered', function() {
    $f = new MatrixSupportFixture();
    $owner = $f->save([
        $f->block('with-rows', $f->payload(['Row A'])),
        $f->block('without-rows', ['entries' => [], 'sortOrder' => []]),
    ]);
    $blocks = copyRowsBlocks($f, $owner);
    $context = Vizy::$plugin->getEditorContexts()->issue($owner, $f->field);
    $unsaved = $f->block(StringHelper::UUID(), $f->payload(['Unsaved row']));

    $hasRows = [];

    foreach (['with-rows' => $blocks['with-rows'], 'without-rows' => $blocks['without-rows'], 'unsaved' => $unsaved] as $label => $block) {
        $response = WebControllerHarness::renderFieldLayout([
            'editorContextToken' => $context['token'], 'requestId' => StringHelper::UUID(),
            'documentRevision' => 1, 'blockHash' => WebControllerHarness::stableBlockHash($block),
            'block' => $block, 'destination' => ['kind' => 'root'],
        ]);
        expect($response->getStatusCode())->toBe(200);
        $hasRows[$label] = $response->data['fields'][0]['matrixHasRows'] ?? null;
    }

    expect($hasRows)->toBe(['with-rows' => true, 'without-rows' => false, 'unsaved' => true]);
});

it('saves a copied Block’s posted rows as new rows on a new anchor without touching the source', function() {
    $f = new MatrixSupportFixture();
    $owner = $f->save([$f->block('source', $f->payload(['Row A', 'Row B']))]);
    $sourceRows = array_map(fn(Entry $row) => [$row->id, $row->uid], $f->rows('source', $owner));
    $sourceAnchor = Vizy::$plugin->getAnchors()->getAnchor($owner, $f->field, 'source');
    $copy = copyRowsPayload($f, [[$f->text->handle => 'Row A'], [$f->text->handle => 'Row B']]);

    $owner = $f->save([copyRowsBlocks($f, $owner)['source'], $f->block('copy', $copy)], $owner);

    $copyRows = $f->rows('copy', $owner);
    $copyAnchor = Vizy::$plugin->getAnchors()->getAnchor($owner, $f->field, 'copy');
    expect($copyAnchor->id)->not->toBe($sourceAnchor->id)
        ->and(array_map(fn(Entry $row) => $row->uid, $copyRows))->toBe($copy['sortOrder'])
        ->and(array_map(fn(Entry $row) => $row->getFieldValue($f->text->handle), $copyRows))->toBe(['Row A', 'Row B'])
        ->and(array_map(fn(Entry $row) => [$row->id, $row->uid], $f->rows('source', $owner)))->toBe($sourceRows);
});

it('reports a Block’s Matrix field as not editable for an author its edit condition excludes', function() {
    $admin = AssetSpikeFixture::ensureAdminUser();
    $f = new MatrixSupportFixture();
    // Only admins can edit the Block's Matrix field.
    $condition = User::createCondition();
    $rule = new AdminConditionRule();
    $rule->value = true;
    $condition->setConditionRules([$rule]);
    $f->blockType->getFieldLayout()->getCustomFieldElements()[0]->setEditCondition($condition);
    expect(Vizy::$plugin->getBlockTypes()->saveBlockType($f->blockType))->toBeTrue();
    (new ReflectionMethod(Vizy::$plugin->getBlockTypes(), '_resetCache'))->invoke(Vizy::$plugin->getBlockTypes());

    $owner = $f->save([$f->block('locked', $f->payload(['Row A']))]);
    $block = copyRowsBlocks($f, $owner)['locked'];
    $section = Craft::$app->getEntries()->getSectionById($owner->sectionId);
    $author = new User([
        'username' => 'copyrows' . strtolower(StringHelper::randomString(6)),
        'email' => strtolower(StringHelper::randomString(8)) . '@example.test',
        'active' => true,
        'pending' => false,
    ]);
    expect(Craft::$app->getElements()->saveElement($author))->toBeTrue();
    Craft::$app->getUserPermissions()->reset();
    Craft::$app->getUserPermissions()->saveUserPermissions($author->id, [
        'accessCp',
        'editSite:' . Craft::$app->getSites()->getPrimarySite()->uid,
        "viewEntries:$section->uid",
        "viewPeerEntries:$section->uid",
        "saveEntries:$section->uid",
        "savePeerEntries:$section->uid",
    ]);

    $render = function() use ($owner, $f, $block): array {
        $context = Vizy::$plugin->getEditorContexts()->issue($owner, $f->field);
        $response = WebControllerHarness::renderFieldLayout([
            'editorContextToken' => $context['token'], 'requestId' => StringHelper::UUID(),
            'documentRevision' => 1, 'blockHash' => WebControllerHarness::stableBlockHash($block),
            'block' => $block, 'destination' => ['kind' => 'root'],
        ], false);
        expect($response->getStatusCode())->toBe(200);
        $field = $response->data['fields'][0];

        return [$field['matrixHasRows'] ?? null, $field['matrixEditable'] ?? null];
    };

    expect($render())->toBe([true, true]);

    Craft::$app->getUser()->setIdentity($author);
    try {
        expect($render())->toBe([true, false]);
    } finally {
        AssetSpikeFixture::ensureAdminUser();
    }
});
