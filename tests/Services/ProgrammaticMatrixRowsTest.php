<?php

declare(strict_types=1);

use craft\elements\Entry;
use craft\elements\User;
use craft\elements\conditions\users\AdminConditionRule;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use Tests\Support\Fixtures\AssetSpikeFixture;
use Tests\Support\Fixtures\MatrixSupportFixture;
use Tests\Support\WebControllerHarness;
use verbb\vizy\Vizy;

beforeEach(function() {
    AssetSpikeFixture::ensureAdminUser();
});

afterEach(function() {
    WebControllerHarness::endWebRequest();
    Craft::$app->getUser()->setIdentity(AssetSpikeFixture::ensureAdminUser());
    Vizy::$plugin->getContentBaselines()->clear();
});

/** A Matrix Block whose row text field only admins can edit. */
function programmaticRowsFixture(): MatrixSupportFixture
{
    $f = new MatrixSupportFixture();
    $condition = User::createCondition();
    $rule = new AdminConditionRule();
    $rule->value = true;
    $condition->setConditionRules([$rule]);
    $f->rowType->getFieldLayout()->getCustomFieldElements()[0]->setEditCondition($condition);
    expect(Craft::$app->getEntries()->saveEntryType($f->rowType))->toBeTrue();

    return $f;
}

function programmaticRowsAuthor(): User
{
    $author = new User([
        'username' => 'programmatic' . StringHelper::randomString(6),
        'email' => StringHelper::randomString(8) . '@example.test',
        'active' => true,
        'pending' => false,
    ]);
    expect(Craft::$app->getElements()->saveElement($author))->toBeTrue();

    return $author;
}

function programmaticRowsTexts(MatrixSupportFixture $f, string $uid, ?Entry $owner = null): array
{
    return array_map(static fn(Entry $row) => $row->getFieldValue($f->text->handle), $f->rows($uid, $owner));
}

it('keeps every Matrix row field when Vizy content is saved in code with no logged-in user', function() {
    $f = programmaticRowsFixture();
    $uid = StringHelper::UUID();
    Craft::$app->getUser()->setIdentity(null);

    // Console commands, queue jobs and imports save content with no user, as Craft's own Matrix allows.
    $owner = $f->save([$f->block($uid, $f->payload(['Imported row']))]);
    Craft::$app->getUser()->setIdentity(AssetSpikeFixture::ensureAdminUser());

    expect(programmaticRowsTexts($f, $uid, $owner))->toBe(['Imported row']);
});

it('keeps every Matrix row field when code saves Vizy content while a restricted user is logged in', function() {
    $f = programmaticRowsFixture();
    $uid = StringHelper::UUID();
    Craft::$app->getUser()->setIdentity(programmaticRowsAuthor());

    $owner = $f->save([$f->block($uid, $f->payload(['Set in code']))]);
    Craft::$app->getUser()->setIdentity(AssetSpikeFixture::ensureAdminUser());

    expect(programmaticRowsTexts($f, $uid, $owner))->toBe(['Set in code']);
});

it('still applies Craft\'s field conditions to Matrix rows posted in a Block', function(bool $hosted) {
    if (version_compare(Craft::$app->getVersion(), '5.12.1', '<')) {
        $this->markTestSkipped('Craft applies a nested entry\'s field conditions to submitted values from 5.12.1.');
    }

    $f = programmaticRowsFixture();
    $uid = StringHelper::UUID();
    $hostUid = StringHelper::UUID();
    $content = $hosted ? [$f->hostedBlock($hostUid, [$f->block($uid, $f->payload(['Row stored']))])] : [$f->block($uid, $f->payload(['Row stored']))];
    $owner = $f->save($content);
    $rowsOwner = $hosted ? null : $owner;
    $rowUid = $hosted
        ? (function() use ($f, $owner, $uid) {
            $document = $f->reload($owner)->getFieldValue($f->field->handle);
            $host = $document->blocks(null)[0];
            $nested = $document->blockElement($host)->getFieldValue($f->hostedField->handle);

            return $nested->blockElement($nested->findBlock($uid))->getFieldValue($f->matrix->handle)->all()[0]->uid;
        })()
        : $f->rows($uid, $owner)[0]->uid;

    $author = programmaticRowsAuthor();
    Craft::$app->getUser()->setIdentity($author);
    $entry = $f->reload($owner);
    $document = $entry->getFieldValue($f->field->handle)->toArray();
    $document['attrs']['_storageToken'] = Vizy::$plugin->getContentVersions()->issue($entry, $f->field);
    $rows = [
        'entries' => ['uid:' . $rowUid => ['type' => $f->rowType->handle, 'enabled' => '1', 'fields' => [$f->text->handle => 'Row tampered']]],
        'sortOrder' => [$rowUid],
    ];

    if ($hosted) {
        $placement = $f->hostType->getFieldLayout()->getCustomFieldElements()[0]->uid;
        $document['content'][0]['attrs']['fieldSlots'][$placement]['content'][0]['attrs']['fieldSlots'][$f->placementUid] = $rows;
    } else {
        $document['content'][0]['attrs']['fieldSlots'][$f->placementUid] = $rows;
    }

    WebControllerHarness::beginWebRequest(['fields' => [$f->field->handle => Json::encode($document)]], ensureAdmin: false);

    try {
        $entry->setFieldValuesFromRequest('fields');
        expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue(json_encode($entry->getErrors()));
    } finally {
        WebControllerHarness::endWebRequest();
        Craft::$app->getUser()->setIdentity(AssetSpikeFixture::ensureAdminUser());
    }

    $saved = $f->reload($owner);
    $stored = (new \craft\db\Query())->select('content')->from('{{%elements_sites}}')->where(['elementId' => $owner->id])->column();

    // The request marker is transient and never stored.
    expect(implode('', $stored))->not->toContain('_fromRequest');

    if ($hosted) {
        $document = $saved->getFieldValue($f->field->handle);
        $nested = $document->blockElement($document->blocks(null)[0])->getFieldValue($f->hostedField->handle);
        $texts = array_map(fn(Entry $row) => $row->getFieldValue($f->text->handle), $nested->blockElement($nested->findBlock($uid))->getFieldValue($f->matrix->handle)->all());
    } else {
        $texts = programmaticRowsTexts($f, $uid, $saved);
    }

    expect($texts)->toBe(['Row stored']);
})->with(['in a Block' => false, 'in a hosted Vizy field' => true]);
