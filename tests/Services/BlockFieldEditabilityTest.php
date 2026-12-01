<?php

declare(strict_types=1);

use craft\behaviors\CustomFieldBehavior;
use craft\elements\Entry;
use craft\elements\User;
use craft\elements\conditions\users\AdminConditionRule;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Lightswitch;
use craft\fields\PlainText;
use craft\fields\conditions\EmptyFieldConditionRule;
use craft\fields\conditions\LightswitchFieldConditionRule;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use Tests\Support\Fixtures\AssetSpikeFixture;
use Tests\Support\Fixtures\MatrixSupportFixture;
use Tests\Support\Fixtures\VizyFixtureFactory;
use Tests\Support\WebControllerHarness;
use verbb\vizy\elements\Block;
use verbb\vizy\fields\VizyField;
use verbb\vizy\models\BlockType;
use verbb\vizy\Vizy;

beforeEach(function() {
    AssetSpikeFixture::ensureAdminUser();
});

afterEach(function() {
    WebControllerHarness::endWebRequest();
    Craft::$app->getUser()->setIdentity(AssetSpikeFixture::ensureAdminUser());
});

function editabilityAdminCondition(): \craft\elements\conditions\users\UserCondition
{
    $condition = User::createCondition();
    $rule = new AdminConditionRule();
    $rule->value = true;
    $condition->setConditionRules([$rule]);

    return $condition;
}

function editabilityTextField(string $name): PlainText
{
    $field = new PlainText(['name' => $name, 'handle' => lcfirst(str_replace(' ', '', $name)) . StringHelper::randomString(5)]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    CustomFieldBehavior::$fieldHandles[$field->handle] = true;

    return $field;
}

function editabilitySyncLayoutField(Entry $owner, VizyField $field): void
{
    // The entry type layout keeps its own copy of the field, from before this test changed it.
    foreach ($owner->getFieldLayout()?->getCustomFieldElements() ?? [] as $placement) {
        $layoutField = $placement->getField();

        if ($layoutField instanceof VizyField && $layoutField->uid === $field->uid) {
            $layoutField->richTextOnly = false;
            $layoutField->blockTypePickerGroups = $field->blockTypePickerGroups;
        }
    }
}

/**
 * A Block Type with a field only admins can edit, one only admins can see, one gated on a
 * Lightswitch in the same Block, and an unconditional one, on the shared Vizy field.
 */
function editabilityFixture(): array
{
    $admin = AssetSpikeFixture::ensureAdminUser();
    $note = editabilityTextField('Review Note');
    $secret = editabilityTextField('Secret Note');
    $gated = editabilityTextField('Gated Note');
    $free = editabilityTextField('Free Note');
    $toggle = new Lightswitch(['name' => 'Unlock', 'handle' => 'unlock' . StringHelper::randomString(5)]);
    expect(Craft::$app->getFields()->saveField($toggle))->toBeTrue();
    CustomFieldBehavior::$fieldHandles[$toggle->handle] = true;

    $layout = new FieldLayout(['uid' => StringHelper::UUID(), 'type' => Block::class]);
    $layout->setTabs([new FieldLayoutTab([
        'layout' => $layout,
        'name' => 'Fields',
        'elements' => array_map(
            static fn($field) => ['type' => CustomField::class, 'fieldUid' => $field->uid],
            [$note, $secret, $toggle, $gated, $free],
        ),
    ])]);
    $type = new BlockType([
        'uid' => StringHelper::UUID(),
        'name' => 'Editability',
        'handle' => 'editability' . StringHelper::randomString(5),
    ]);
    $type->setFieldLayout($layout);
    expect(Vizy::$plugin->getBlockTypes()->saveBlockType($type))->toBeTrue();
    $type = Vizy::$plugin->getBlockTypes()->getBlockTypeByUid($type->uid);
    $layout = $type->getFieldLayout();
    [$notePlacement, $secretPlacement, $togglePlacement, $gatedPlacement, $freePlacement] = $layout->getCustomFieldElements();

    $notePlacement->setEditCondition(editabilityAdminCondition());
    $secretPlacement->setUserCondition(editabilityAdminCondition());
    $gatedCondition = Block::createCondition();
    $gatedCondition->setFieldLayouts([$layout]);
    $rule = new LightswitchFieldConditionRule();
    $rule->setFieldUid($toggle->uid);
    $rule->value = true;
    $gatedCondition->setConditionRules([$rule]);
    $gatedPlacement->setElementEditCondition($gatedCondition);
    // Save the Block Type, as the CP does, so its project config keeps the conditions when it's reloaded.
    expect(Vizy::$plugin->getBlockTypes()->saveBlockType($type))->toBeTrue();
    (new ReflectionMethod(Vizy::$plugin->getBlockTypes(), '_resetCache'))->invoke(Vizy::$plugin->getBlockTypes());
    $type = Vizy::$plugin->getBlockTypes()->getBlockTypeByUid($type->uid);
    expect($type->getFieldLayout()->getCustomFieldElements()[0]->getEditCondition())->not->toBeNull();

    $field = VizyFixtureFactory::vizyField();
    $field->richTextOnly = false;
    $field->blockTypePickerGroups = [['name' => 'Root', 'blockTypeUids' => [$type->uid]]];
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    Craft::$app->getFields()->refreshFields();
    $field = Craft::$app->getFields()->getFieldByUid($field->uid);
    expect($field)->toBeInstanceOf(VizyField::class);

    $author = new User([
        'username' => 'editability' . StringHelper::randomString(6),
        'email' => StringHelper::randomString(8) . '@example.test',
        'active' => true,
        'pending' => false,
    ]);
    $author->newPassword = 'Testing1!';
    expect(Craft::$app->getElements()->saveElement($author))->toBeTrue();
    $section = VizyFixtureFactory::section();
    Craft::$app->getUserPermissions()->saveUserPermissions($author->id, [
        'accessCp',
        'editSite:' . Craft::$app->getSites()->getPrimarySite()->uid,
        "viewEntries:$section->uid",
        "saveEntries:$section->uid",
    ]);

    $placements = [
        'note' => $notePlacement->uid,
        'secret' => $secretPlacement->uid,
        'toggle' => $togglePlacement->uid,
        'gated' => $gatedPlacement->uid,
        'free' => $freePlacement->uid,
    ];
    $owner = VizyFixtureFactory::entry('Editability owner ' . StringHelper::randomString(5));
    $owner->setAuthorIds([$author->id]);
    editabilitySyncLayoutField($owner, $field);
    $owner->setFieldValue($field->handle, editabilityDocument([editabilityBlock($type->uid, [
        $placements['note'] => 'Approved by legal',
        $placements['secret'] => 'Hidden secret',
        $placements['toggle'] => false,
        $placements['gated'] => 'Gated stored',
        $placements['free'] => 'Free stored',
    ])]));
    expect(Craft::$app->getElements()->saveElement($owner))->toBeTrue(json_encode($owner->getErrors()));

    return compact('admin', 'author', 'type', 'field', 'owner', 'placements');
}

function editabilityBlock(string $typeUid, array $slots, ?string $uid = null): array
{
    return [
        'type' => 'vizyBlock',
        'attrs' => [
            'blockUid' => $uid ?? StringHelper::UUID(),
            'blockTypeUid' => $typeUid,
            'enabled' => true,
            'fieldSlots' => $slots,
        ],
    ];
}

function editabilityDocument(array $content): array
{
    return ['type' => 'doc', 'attrs' => ['schemaVersion' => 2], 'content' => $content];
}

/**
 * Posts the owner's stored document, changed by `$change`, through Craft's request path as `$user`.
 */
function editabilityPost(array $f, User $user, callable $change, ?Entry $element = null): Entry
{
    $element ??= $f['owner'];
    $entry = Entry::find()->id($element->id)->drafts(null)->provisionalDrafts(null)->status(null)->one();

    return editabilityPostDocument($entry, $f['field'], $user, $f['admin'], $change);
}

function editabilityPostDocument(Entry $entry, VizyField $field, User $user, User $admin, callable $change): Entry
{
    Craft::$app->getUser()->setIdentity($user);
    $document = $entry->getFieldValue($field->handle)->toArray();
    $document['attrs']['_storageToken'] = Vizy::$plugin->getContentVersions()->issue($entry, $field);
    $document = $change($document);
    WebControllerHarness::beginWebRequest(['fields' => [$field->handle => Json::encode($document)]], ensureAdmin: false);

    try {
        $entry->setFieldValuesFromRequest('fields');
        expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue(json_encode($entry->getErrors()));
    } finally {
        WebControllerHarness::endWebRequest();
        Craft::$app->getUser()->setIdentity($admin);
    }

    Vizy::$plugin->getContentBaselines()->clear();

    return Entry::find()->id($entry->id)->drafts(null)->provisionalDrafts(null)->status(null)->one();
}

function editabilitySlots(array $f, Entry $entry, int $index = 0): array
{
    return $entry->getFieldValue($f['field']->handle)->toArray()['content'][$index]['attrs']['fieldSlots'];
}

it('keeps Block fields the current user cannot edit or see at their stored values', function() {
    $f = editabilityFixture();
    $p = $f['placements'];

    $saved = editabilityPost($f, $f['author'], function(array $document) use ($p) {
        $document['content'][0]['attrs']['fieldSlots'][$p['note']] = 'Tampered';
        $document['content'][0]['attrs']['fieldSlots'][$p['secret']] = 'Tampered hidden';
        $document['content'][0]['attrs']['fieldSlots'][$p['free']] = 'Free changed';

        return $document;
    });
    $slots = editabilitySlots($f, $saved);

    expect($slots[$p['note']])->toBe('Approved by legal')
        ->and($slots[$p['secret']])->toBe('Hidden secret')
        ->and($slots[$p['free']])->toBe('Free changed');

    // Clearing or leaving out a locked slot doesn't clear its stored value either.
    $saved = editabilityPost($f, $f['author'], function(array $document) use ($p) {
        unset($document['content'][0]['attrs']['fieldSlots'][$p['note']]);
        $document['content'][0]['attrs']['fieldSlots'][$p['secret']] = '';

        return $document;
    });
    $slots = editabilitySlots($f, $saved);

    expect($slots[$p['note']])->toBe('Approved by legal')
        ->and($slots[$p['secret']])->toBe('Hidden secret')
        ->and($slots[$p['free']])->toBe('Free changed');
});

it('lets a user who matches the conditions change those Block fields', function() {
    $f = editabilityFixture();
    $p = $f['placements'];

    $saved = editabilityPost($f, $f['admin'], function(array $document) use ($p) {
        $document['content'][0]['attrs']['fieldSlots'][$p['note']] = 'Changed by admin';
        $document['content'][0]['attrs']['fieldSlots'][$p['secret']] = 'Secret changed by admin';

        return $document;
    });
    $slots = editabilitySlots($f, $saved);

    expect($slots[$p['note']])->toBe('Changed by admin')
        ->and($slots[$p['secret']])->toBe('Secret changed by admin');
});

it('ignores locked Block field values submitted for a new Block', function() {
    $f = editabilityFixture();
    $p = $f['placements'];

    $saved = editabilityPost($f, $f['author'], function(array $document) use ($f, $p) {
        $document['content'][] = editabilityBlock($f['type']->uid, [
            $p['note'] => 'Forged approval',
            $p['secret'] => 'Forged secret',
            $p['free'] => 'New free',
        ]);

        return $document;
    });
    $slots = editabilitySlots($f, $saved, 1);

    expect($slots[$p['note']] ?? null)->not->toBe('Forged approval')
        ->and($slots[$p['secret']] ?? null)->not->toBe('Forged secret')
        ->and($slots[$p['free']])->toBe('New free')
        ->and(editabilitySlots($f, $saved)[$p['note']])->toBe('Approved by legal');
});

it('evaluates Block element edit conditions as submitted values unlock them, like Craft', function() {
    $f = editabilityFixture();
    $p = $f['placements'];

    $saved = editabilityPost($f, $f['author'], function(array $document) use ($p) {
        $document['content'][0]['attrs']['fieldSlots'][$p['gated']] = 'Gated tampered';

        return $document;
    });

    expect(editabilitySlots($f, $saved)[$p['gated']])->toBe('Gated stored');

    $saved = editabilityPost($f, $f['author'], function(array $document) use ($p) {
        $document['content'][0]['attrs']['fieldSlots'][$p['toggle']] = true;
        $document['content'][0]['attrs']['fieldSlots'][$p['gated']] = 'Gated unlocked';

        return $document;
    });
    $slots = editabilitySlots($f, $saved);

    expect($slots[$p['toggle']])->toBeTrue()
        ->and($slots[$p['gated']])->toBe('Gated unlocked');
});

it('keeps locked Block fields on a draft at the draft\'s stored values', function() {
    $f = editabilityFixture();
    $p = $f['placements'];
    $draft = Craft::$app->getDrafts()->createDraft($f['owner'], $f['author']->id, provisional: true);

    $saved = editabilityPost($f, $f['author'], function(array $document) use ($p) {
        $document['content'][0]['attrs']['fieldSlots'][$p['note']] = 'Tampered in draft';
        $document['content'][0]['attrs']['fieldSlots'][$p['free']] = 'Free in draft';

        return $document;
    }, $draft);
    $slots = editabilitySlots($f, $saved);

    expect($saved->id)->toBe($draft->id)
        ->and($slots[$p['note']])->toBe('Approved by legal')
        ->and($slots[$p['free']])->toBe('Free in draft');
});

it('checks locked fields on Blocks inside a Vizy field hosted in a Block', function() {
    $f = editabilityFixture();
    $p = $f['placements'];
    $inner = new VizyField(['name' => 'Editability inner', 'handle' => 'editabilityInner' . StringHelper::randomString(6)]);
    $inner->richTextOnly = false;
    $inner->blockTypePickerGroups = [['name' => 'Inner', 'blockTypeUids' => [$f['type']->uid]]];
    expect(Craft::$app->getFields()->saveField($inner))->toBeTrue();
    CustomFieldBehavior::$fieldHandles[$inner->handle] = true;

    $hostLayout = new FieldLayout(['uid' => StringHelper::UUID(), 'type' => Block::class]);
    $hostLayout->setTabs([new FieldLayoutTab([
        'layout' => $hostLayout,
        'name' => 'Fields',
        'elements' => [['type' => CustomField::class, 'fieldUid' => $inner->uid]],
    ])]);
    $host = new BlockType(['uid' => StringHelper::UUID(), 'name' => 'Editability host', 'handle' => 'editabilityHost' . StringHelper::randomString(5)]);
    $host->setFieldLayout($hostLayout);
    expect(Vizy::$plugin->getBlockTypes()->saveBlockType($host))->toBeTrue();
    $host = Vizy::$plugin->getBlockTypes()->getBlockTypeByUid($host->uid);
    $hostPlacement = $host->getFieldLayout()->getCustomFieldElements()[0]->uid;

    $field = $f['field'];
    $field->blockTypePickerGroups = [['name' => 'Root', 'blockTypeUids' => [$f['type']->uid, $host->uid]]];
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    Craft::$app->getFields()->refreshFields();
    $f['field'] = Craft::$app->getFields()->getFieldByUid($field->uid);

    $owner = Entry::find()->id($f['owner']->id)->status(null)->one();
    editabilitySyncLayoutField($owner, $f['field']);
    $owner->setFieldValue($f['field']->handle, editabilityDocument([editabilityBlock($host->uid, [
        $hostPlacement => editabilityDocument([editabilityBlock($f['type']->uid, [
            $p['note'] => 'Inner approved',
            $p['free'] => 'Inner free',
        ])]),
    ])]));
    expect(Craft::$app->getElements()->saveElement($owner))->toBeTrue(json_encode($owner->getErrors()));

    $saved = editabilityPost($f, $f['author'], function(array $document) use ($p, $hostPlacement) {
        $nested = &$document['content'][0]['attrs']['fieldSlots'][$hostPlacement];
        $nested['content'][0]['attrs']['fieldSlots'][$p['note']] = 'Inner tampered';
        $nested['content'][0]['attrs']['fieldSlots'][$p['free']] = 'Inner free changed';
        unset($nested);

        return $document;
    });
    $nestedSlots = editabilitySlots($f, $saved)[$hostPlacement]['content'][0]['attrs']['fieldSlots'];

    expect($nestedSlots[$p['note']])->toBe('Inner approved')
        ->and($nestedSlots[$p['free']])->toBe('Inner free changed');
});

it('keeps emoji shortcodes typed into Plain Text fields in Blocks', function() {
    $f = editabilityFixture();
    $placement = collect($f['type']->getFieldLayout()->getCustomFieldElements())->first(fn($placement) => $placement->uid === $f['placements']['free']);
    $handle = $placement->getField()->handle;
    $text = 'Use :smile: to react, Size:m:Blue';
    $value = function(Entry $entry) use ($f, $handle): mixed {
        $document = $entry->getFieldValue($f['field']->handle);

        return $document->blockElement($document->blocks()[0])->getFieldValue($handle);
    };
    $post = fn(string $slot) => editabilityPost($f, $f['admin'], function(array $document) use ($f, $slot) {
        $document['content'][0]['attrs']['fieldSlots'][$f['placements']['free']] = $slot;

        return $document;
    });

    // The editor posts the text as typed, which Craft stores with its shortcodes escaped.
    $saved = $post($text);

    expect($value($saved))->toBe($text)
        ->and(editabilitySlots($f, $saved)[$f['placements']['free']])->toBe('Use \\:smile\\: to react, Size\\:m\\:Blue');

    // A field left untouched posts its stored value back, which keeps its escapes as they are.
    $saved = editabilityPost($f, $f['admin'], fn(array $document) => $document);

    expect($value($saved))->toBe($text)
        ->and(editabilitySlots($f, $saved)[$f['placements']['free']])->toBe('Use \\:smile\\: to react, Size\\:m\\:Blue');

    // Editing it posts the text as shown.
    $saved = $post($text . ' now');

    expect($value($saved))->toBe($text . ' now');
});

function editabilityMatrixFixture(bool $lockRowField): array
{
    $admin = AssetSpikeFixture::ensureAdminUser();
    $f = new MatrixSupportFixture();

    if ($lockRowField) {
        $f->rowType->getFieldLayout()->getCustomFieldElements()[0]->setEditCondition(editabilityAdminCondition());
        expect(Craft::$app->getEntries()->saveEntryType($f->rowType))->toBeTrue();
    } else {
        $f->blockType->getFieldLayout()->getCustomFieldElements()[0]->setEditCondition(editabilityAdminCondition());
        expect(Vizy::$plugin->getBlockTypes()->saveBlockType($f->blockType))->toBeTrue();
        (new ReflectionMethod(Vizy::$plugin->getBlockTypes(), '_resetCache'))->invoke(Vizy::$plugin->getBlockTypes());
    }

    $uid = StringHelper::UUID();
    $f->save([$f->block($uid, $f->payload(['Row stored']))]);
    $author = new User([
        'username' => 'editabilityrows' . StringHelper::randomString(6),
        'email' => StringHelper::randomString(8) . '@example.test',
        'active' => true,
        'pending' => false,
    ]);
    expect(Craft::$app->getElements()->saveElement($author))->toBeTrue();

    return [$f, $uid, $admin, $author];
}

function editabilityRowsPost(MatrixSupportFixture $f, string $uid, User $admin, User $author): array
{
    $row = $f->rows($uid)[0];
    $new = $f->payload(['Row added']);

    editabilityPostDocument($f->reload(), $f->field, $author, $admin, function(array $document) use ($f, $row, $new) {
        $document['content'][0]['attrs']['fieldSlots'][$f->placementUid] = [
            'entries' => ['uid:' . $row->uid => ['type' => $f->rowType->handle, 'enabled' => '1', 'fields' => [
                $f->text->handle => 'Row tampered',
            ]]] + $new['entries'],
            'sortOrder' => [$row->uid, ...$new['sortOrder']],
        ];

        return $document;
    });

    return array_map(static fn(Entry $row) => $row->getFieldValue($f->text->handle), $f->rows($uid));
}

it('ignores submitted rows for a Matrix field the current user cannot edit in a Block', function() {
    [$f, $uid, $admin, $author] = editabilityMatrixFixture(lockRowField: false);

    expect(editabilityRowsPost($f, $uid, $admin, $author))->toBe(['Row stored']);
});

it('leaves locked fields on Matrix rows in a Block to Craft, as for native Matrix fields', function() {
    [$f, $uid, $admin, $author] = editabilityMatrixFixture(lockRowField: true);

    $values = editabilityRowsPost($f, $uid, $admin, $author);

    expect($values)->toHaveCount(2);

    // Craft applies a nested entry's field layout conditions to submitted values from 5.12.1.
    if (version_compare(Craft::$app->getVersion(), '5.12.1', '>=')) {
        expect($values[0])->toBe('Row stored')
            ->and($values[1])->not->toBe('Row added');
    } else {
        expect($values[0])->toBe('Row tampered');
    }
});

it('evaluates Block conditions against the Block\'s stored Matrix rows, like the form', function() {
    $admin = AssetSpikeFixture::ensureAdminUser();
    $f = new MatrixSupportFixture();
    $note = editabilityTextField('Rows Note');
    $layout = $f->blockType->getFieldLayout();
    $tab = $layout->getTabs()[0];
    $placement = new CustomField($note);
    $placement->uid = StringHelper::UUID();
    $condition = Block::createCondition();
    $condition->setFieldLayouts([$layout]);
    $rule = new EmptyFieldConditionRule();
    $rule->setFieldUid($f->matrix->uid);
    $rule->operator = 'notempty';
    $condition->setConditionRules([$rule]);
    $placement->setElementEditCondition($condition);
    $tab->setElements([...$tab->getElements(), $placement]);
    expect(Vizy::$plugin->getBlockTypes()->saveBlockType($f->blockType))->toBeTrue();
    (new ReflectionMethod(Vizy::$plugin->getBlockTypes(), '_resetCache'))->invoke(Vizy::$plugin->getBlockTypes());

    $uid = StringHelper::UUID();
    $block = $f->block($uid, $f->payload(['Row stored']));
    $block['attrs']['fieldSlots'][$placement->uid] = 'Rows note stored';
    $f->save([$block]);
    $author = new User([
        'username' => 'editabilityempty' . StringHelper::randomString(6),
        'email' => StringHelper::randomString(8) . '@example.test',
        'active' => true,
        'pending' => false,
    ]);
    expect(Craft::$app->getElements()->saveElement($author))->toBeTrue();

    // The Block has rows, so the form shows the field as editable and the edit is kept.
    $saved = editabilityPostDocument($f->reload(), $f->field, $author, $admin, function(array $document) use ($placement) {
        $document['content'][0]['attrs']['fieldSlots'][$placement->uid] = 'Rows note changed';

        return $document;
    });

    expect($saved->getFieldValue($f->field->handle)->toArray()['content'][0]['attrs']['fieldSlots'][$placement->uid])
        ->toBe('Rows note changed');
});
