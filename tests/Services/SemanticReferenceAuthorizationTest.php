<?php

declare(strict_types=1);

use craft\elements\Entry;
use craft\elements\User;
use craft\fieldlayoutelements\CustomField;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use Tests\Support\Fixtures\AssetSpikeFixture;
use Tests\Support\Fixtures\VizyFixtureFactory;
use verbb\vizy\document\DocumentParser;
use verbb\vizy\document\InvalidDocumentException;
use verbb\vizy\document\VizyDocument;
use verbb\vizy\elements\Block;
use verbb\vizy\fields\VizyField;
use verbb\vizy\models\BlockType;

function semanticReferenceActor(array $permissions = []): User
{
    $actor = new User([
        'username' => 'semanticreference' . StringHelper::randomString(6),
        'email' => StringHelper::randomString(8) . '@example.test',
        'active' => true,
        'pending' => false,
    ]);
    $actor->newPassword = 'Testing1!';
    expect(Craft::$app->getElements()->saveElement($actor))->toBeTrue();

    Craft::$app->getUserPermissions()->reset();
    Craft::$app->getUserPermissions()->saveUserPermissions($actor->id, [
        'accessCp',
        'editSite:' . Craft::$app->getSites()->getPrimarySite()->uid,
        ...$permissions,
    ]);

    return $actor;
}

function semanticReferenceOwner(): Entry
{
    return new class([
        'title' => 'Semantic reference owner',
        'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
    ]) extends Entry {
        public mixed $testFieldValue = null;

        public function getFieldValue(string $fieldHandle): mixed
        {
            return $this->testFieldValue;
        }
    };
}

function semanticReferenceDocument(VizyField $field, Entry $owner, array $content): VizyDocument
{
    return (new DocumentParser())->parse([
        'type' => 'doc',
        'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
        'content' => $content,
    ], $owner, $field);
}

function semanticReferenceAsset(string $filename = 'private-reference.txt'): array
{
    $asset = AssetSpikeFixture::createTempAsset($filename, 'private');
    $volume = AssetSpikeFixture::volume();
    $folder = Craft::$app->getAssets()->getRootFolderByVolumeId($volume->id);
    expect(Craft::$app->getAssets()->moveAsset($asset, $folder))->toBeTrue();

    return [$asset, $volume];
}

function semanticReferenceField(string $volumeUid): VizyField
{
    return new VizyField([
        'uid' => StringHelper::UUID(),
        'name' => 'Authorized references',
        'handle' => 'authorizedReferences' . StringHelper::randomString(6),
        'editorConfig' => 'standard',
        'availableVolumes' => [$volumeUid],
    ]);
}

beforeEach(function() {
    AssetSpikeFixture::ensureAdminUser();
});

afterEach(function() {
    AssetSpikeFixture::ensureAdminUser();
});

it('rejects a new semantic image reference the current author cannot view', function() {
    [$asset, $volume] = semanticReferenceAsset('forged-private-image.txt');
    $field = semanticReferenceField($volume->uid);
    $owner = semanticReferenceOwner();
    $owner->testFieldValue = semanticReferenceDocument($field, $owner, [[
        'type' => 'image',
        'attrs' => ['assetUid' => $asset->uid],
    ]]);

    Craft::$app->getUser()->setIdentity(semanticReferenceActor());
    $field->validateBlocks($owner);

    expect(implode(' ', $owner->getErrors($field->handle)))
        ->toContain('unavailable for this field or user');
});

it('allows an authorized author to add an asset from a configured volume', function() {
    [$asset, $volume] = semanticReferenceAsset('permitted-image.txt');
    $field = semanticReferenceField($volume->uid);
    $owner = semanticReferenceOwner();
    $owner->testFieldValue = semanticReferenceDocument($field, $owner, [[
        'type' => 'image',
        'attrs' => ['assetUid' => $asset->uid],
    ]]);
    $actor = semanticReferenceActor([
        "viewAssets:$volume->uid",
        "viewPeerAssets:$volume->uid",
    ]);

    Craft::$app->getUser()->setIdentity($actor);
    $field->validateBlocks($owner);

    expect($owner->getErrors($field->handle))->toBe([]);
});

it('grandfathers counted historical references but checks copied occurrences', function() {
    [$asset, $volume] = semanticReferenceAsset('historical-image.txt');
    $field = semanticReferenceField(StringHelper::UUID());
    $owner = semanticReferenceOwner();
    $image = [
        'type' => 'image',
        'attrs' => ['assetUid' => $asset->uid],
    ];
    $baseline = semanticReferenceDocument($field, $owner, [$image]);

    Craft::$app->getUser()->setIdentity(semanticReferenceActor());
    $owner->testFieldValue = semanticReferenceDocument($field, $owner, [$image]);
    $field->validateBlocks($owner, $baseline);
    expect($owner->getErrors($field->handle))->toBe([]);

    $owner->testFieldValue = semanticReferenceDocument($field, $owner, [$image, $image]);
    $field->validateBlocks($owner, $baseline);
    expect(implode(' ', $owner->getErrors($field->handle)))
        ->toContain('unavailable for this field or user');
});

it('keeps a historical link grandfathered when formatting splits its text', function() {
    $field = semanticReferenceField(StringHelper::UUID());
    $owner = semanticReferenceOwner();
    $siteId = Craft::$app->getSites()->getPrimarySite()->id;
    $link = ['type' => 'link', 'attrs' => [
        'type' => 'url',
        'value' => "https://example.test/report.pdf#asset:2147483646@$siteId:url",
        'siteMode' => 'current',
        'newWindow' => true,
    ]];
    $paragraph = static fn(array $content) => ['type' => 'paragraph', 'content' => $content];
    $baseline = semanticReferenceDocument($field, $owner, [$paragraph([
        ['type' => 'text', 'text' => 'Read the report', 'marks' => [$link]],
    ])]);
    $split = $paragraph([
        ['type' => 'text', 'text' => 'Read the ', 'marks' => [$link]],
        ['type' => 'text', 'text' => 'report', 'marks' => [$link, ['type' => 'italic']]],
    ]);

    Craft::$app->getUser()->setIdentity(semanticReferenceActor());
    $owner->testFieldValue = semanticReferenceDocument($field, $owner, [$split]);
    $field->validateBlocks($owner, $baseline);
    expect($owner->getErrors($field->handle))->toBe([]);

    $owner->testFieldValue = semanticReferenceDocument($field, $owner, [$split, $paragraph([
        ['type' => 'text', 'text' => 'Copied report', 'marks' => [$link]],
    ])]);
    $field->validateBlocks($owner, $baseline);
    expect(implode(' ', $owner->getErrors($field->handle)))
        ->toContain('unavailable for this field or user');
});

it('keeps a historical link grandfathered when an inline node splits its text', function(Closure $atom) {
    $target = VizyFixtureFactory::entry('Trashed split link target');
    $other = VizyFixtureFactory::entry('Trashed other link target');
    expect(Craft::$app->getElements()->deleteElement($target))->toBeTrue()
        ->and(Craft::$app->getElements()->deleteElement($other))->toBeTrue();
    $field = semanticReferenceField(StringHelper::UUID());
    $owner = semanticReferenceOwner();
    $link = ['type' => 'link', 'attrs' => ['type' => 'entry', 'targetUid' => $target->uid, 'siteMode' => 'current']];
    $otherLink = ['type' => 'link', 'attrs' => ['type' => 'entry', 'targetUid' => $other->uid, 'siteMode' => 'current']];
    $text = static fn(string $text, array $marks = []) => ['type' => 'text', 'text' => $text, ...($marks ? ['marks' => $marks] : [])];
    $paragraph = static fn(array $content) => ['type' => 'paragraph', 'content' => $content];
    $baseline = semanticReferenceDocument($field, $owner, [$paragraph([
        $text('Read the report', [$link]),
        $text(' today.'),
    ])]);
    $errors = function(array $content) use ($field, $owner, $baseline): string {
        // Each footnote reference needs its definition.
        $definitions = [];

        foreach ($content as $block) {
            foreach ($block['content'] ?? [] as $inline) {
                if ($inline['type'] === 'footnoteReference') {
                    $definitions[] = [
                        'type' => 'footnoteItem',
                        'attrs' => ['footnoteUid' => $inline['attrs']['footnoteUid']],
                        'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Source']]]],
                    ];
                }
            }
        }

        if ($definitions) {
            $content[] = ['type' => 'footnoteList', 'content' => $definitions];
        }

        $owner->clearErrors();
        $owner->testFieldValue = semanticReferenceDocument($field, $owner, $content);
        $field->validateBlocks($owner, $baseline);

        return implode(' ', $owner->getErrors($field->handle));
    };

    Craft::$app->getUser()->setIdentity(semanticReferenceActor());

    // Shift+Enter, the Footnote button and the Emoji picker insert their node without the link mark.
    expect($errors([$paragraph([$text('Read the ', [$link]), $atom(), $text('report', [$link]), $text(' today.')])]))
        ->not->toContain('unavailable')
        ->and($errors([$paragraph([$text('Read the ', [$link]), $atom(), $atom(), $text('report', [$link])])]))
        ->not->toContain('unavailable');

    // A second link to the same element is still new, wherever it is.
    expect($errors([$paragraph([$text('Read the report', [$link]), $text(' and '), $atom(), $text('again', [$link])])]))
        ->toContain('unavailable')
        ->and($errors([$paragraph([$text('Read the report', [$link])]), $paragraph([$atom(), $text('Copied', [$link])])]))
        ->toContain('unavailable')
        ->and($errors([$paragraph([$text('Read the report', [$link]), $atom(), $text('elsewhere', [$otherLink])])]))
        ->toContain('unavailable');
})->with([
    'a line break' => [fn() => ['type' => 'hardBreak']],
    'an emoji' => [fn() => ['type' => 'emoji', 'attrs' => ['name' => 'smile', 'emoji' => '😄']]],
    'a footnote' => [fn() => ['type' => 'footnoteReference', 'attrs' => ['footnoteUid' => StringHelper::UUID(), 'fallbackText' => 'Source']]],
]);

it('saves a line break inside a link to an unavailable entry and refuses a new link to it', function() {
    $target = VizyFixtureFactory::entry('Trashed saved link target');
    $field = VizyFixtureFactory::vizyField();
    $link = ['type' => 'link', 'attrs' => ['type' => 'entry', 'targetUid' => $target->uid, 'siteMode' => 'current']];
    $paragraph = static fn(array $content) => ['type' => 'paragraph', 'content' => $content];
    $document = static fn(array $content) => ['type' => 'doc', 'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION], 'content' => $content];
    $owner = VizyFixtureFactory::entry('Split link owner', json_encode($document([$paragraph([
        ['type' => 'text', 'text' => 'Read the report', 'marks' => [$link]],
    ])])));
    expect(Craft::$app->getElements()->deleteElement($target))->toBeTrue();
    $save = function(array $content) use ($owner, $field, $document): Entry {
        \verbb\vizy\Vizy::$plugin->getContentBaselines()->clear();
        $entry = Entry::find()->id($owner->id)->siteId($owner->siteId)->status(null)->one();
        $entry->setFieldValue($field->handle, $document($content));
        $entry->setScenario(Entry::SCENARIO_LIVE);
        Craft::$app->getElements()->saveElement($entry);

        return $entry;
    };
    $split = $paragraph([
        ['type' => 'text', 'text' => 'Read the ', 'marks' => [$link]],
        ['type' => 'hardBreak'],
        ['type' => 'text', 'text' => 'report', 'marks' => [$link]],
    ]);

    expect($save([$split])->getErrors())->toBe([]);

    $copied = $save([$split, $paragraph([['type' => 'text', 'text' => 'Copied report', 'marks' => [$link]]])]);
    expect(implode(' ', $copied->getErrors($field->handle)))->toContain('unavailable for this field or user');
});

it('requires each Asset permission override independently', function() {
    [$asset, $volume] = semanticReferenceAsset('override-image.txt');
    $field = semanticReferenceField($volume->uid);
    $owner = semanticReferenceOwner();
    $owner->testFieldValue = semanticReferenceDocument($field, $owner, [[
        'type' => 'image',
        'attrs' => ['assetUid' => $asset->uid],
    ]]);
    Craft::$app->getUser()->setIdentity(semanticReferenceActor());

    foreach ([[false, false], [true, false], [false, true]] as [$showVolumes, $showFiles]) {
        $owner->clearErrors();
        $field->showUnpermittedVolumes = $showVolumes;
        $field->showUnpermittedFiles = $showFiles;
        $field->validateBlocks($owner);
        expect($owner->getErrors($field->handle))->not->toBe([]);
    }

    $owner->clearErrors();
    $field->showUnpermittedVolumes = true;
    $field->showUnpermittedFiles = true;
    $field->validateBlocks($owner);
    expect($owner->getErrors($field->handle))->toBe([]);

    $owner->clearErrors();
    $field->availableVolumes = [StringHelper::UUID()];
    $field->validateBlocks($owner);
    expect($owner->getErrors($field->handle))->not->toBe([]);
});

it('checks semantic Asset links and legacy image ref tags', function(string $representation) {
    [$asset, $volume] = semanticReferenceAsset("linked-$representation.txt");
    $field = semanticReferenceField($volume->uid);
    $owner = semanticReferenceOwner();
    $baseline = null;

    if ($representation === 'mark') {
        $content = [[
            'type' => 'paragraph',
            'content' => [[
                'type' => 'text',
                'text' => 'Private link',
                'marks' => [[
                    'type' => 'link',
                    'attrs' => ['type' => 'asset', 'targetUid' => $asset->uid],
                ]],
            ]],
        ]];
    } else {
        $image = ['type' => 'image', 'attrs' => ['assetUid' => $asset->uid]];
        $baseline = semanticReferenceDocument($field, $owner, [$image]);
        $content = [$image];

        if ($representation === 'image-link') {
            $content[0]['attrs']['link'] = ['type' => 'asset', 'targetUid' => $asset->uid];
        } elseif ($representation === 'canonical-image-link-ref') {
            $target = VizyFixtureFactory::entry('Private canonical image link');
            $content[0]['attrs']['link'] = ['href' => sprintf('{entry:%s:url}', $target->getRef())];
        } elseif ($representation === 'canonical-class-ref') {
            $content[0]['attrs']['url'] = sprintf('{%s:%s:url}', craft\elements\Asset::class, $asset->id);
        } elseif ($representation === 'canonical-site-ref') {
            $content[0]['attrs']['url'] = sprintf(
                '{asset:%s@%s:url}',
                $asset->id,
                Craft::$app->getSites()->getPrimarySite()->handle,
            );
        } elseif ($representation === 'canonical-ref') {
            $target = VizyFixtureFactory::entry('Private canonical URL');
            $content[0]['attrs']['url'] = sprintf('{entry:%s:url}', $target->getRef());
        } else {
            $content[0]['attrs']['url'] = '#asset:' . $asset->id;
        }
    }

    $owner->testFieldValue = semanticReferenceDocument($field, $owner, $content);
    Craft::$app->getUser()->setIdentity(semanticReferenceActor());
    $field->validateBlocks($owner, $baseline);

    expect(implode(' ', $owner->getErrors($field->handle)))
        ->toContain('unavailable for this field or user');
})->with([
    'mark',
    'image-link',
    'legacy-ref',
    'canonical-ref',
    'canonical-image-link-ref',
    'canonical-class-ref',
    'canonical-site-ref',
]);

it('checks new Entry link targets against the current author', function() {
    $target = VizyFixtureFactory::entry('Private linked entry');
    $field = semanticReferenceField('*');
    $owner = semanticReferenceOwner();
    $owner->testFieldValue = semanticReferenceDocument($field, $owner, [[
        'type' => 'paragraph',
        'content' => [[
            'type' => 'text',
            'text' => 'Private entry',
            'marks' => [[
                'type' => 'link',
                'attrs' => ['type' => 'entry', 'targetUid' => $target->uid],
            ]],
        ]],
    ]]);

    Craft::$app->getUser()->setIdentity(semanticReferenceActor());
    $field->validateBlocks($owner);

    expect(implode(' ', $owner->getErrors($field->handle)))
        ->toContain('unavailable for this field or user');
});

it('checks Hosted references beneath disabled Blocks', function() {
    [$asset, $volume] = semanticReferenceAsset('disabled-hosted-image.txt');
    $nestedField = semanticReferenceField($volume->uid);
    expect(Craft::$app->getFields()->saveField($nestedField))->toBeTrue();

    $layout = new FieldLayout(['uid' => StringHelper::UUID(), 'type' => Block::class]);
    $tab = new FieldLayoutTab(['uid' => StringHelper::UUID(), 'name' => 'Content', 'layout' => $layout]);
    $placement = new CustomField($nestedField);
    $placement->uid = StringHelper::UUID();
    $tab->setElements([$placement]);
    $layout->setTabs([$tab]);
    $type = new BlockType([
        'uid' => StringHelper::UUID(),
        'name' => 'Disabled secure content',
        'handle' => 'disabledSecure' . StringHelper::randomString(6),
    ]);
    $type->setFieldLayout($layout);
    expect(verbb\vizy\Vizy::$plugin->getBlockTypes()->saveBlockType($type))->toBeTrue();
    $type = verbb\vizy\Vizy::$plugin->getBlockTypes()->getBlockTypeByUid($type->uid);

    $rootField = new VizyField([
        'uid' => StringHelper::UUID(),
        'name' => 'Root secure content',
        'handle' => 'rootSecure' . StringHelper::randomString(6),
        'editorConfig' => 'standard',
        'blockTypePickerGroups' => [['name' => 'Content', 'blockTypeUids' => [$type->uid]]],
    ]);
    $owner = semanticReferenceOwner();
    $owner->testFieldValue = semanticReferenceDocument($rootField, $owner, [[
        'type' => 'vizyBlock',
        'attrs' => [
            'blockUid' => StringHelper::UUID(),
            'blockTypeUid' => $type->uid,
            'enabled' => false,
            'fieldSlots' => [$placement->uid => [
                'type' => 'doc',
                'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
                'content' => [[
                    'type' => 'image',
                    'attrs' => ['assetUid' => $asset->uid],
                ]],
            ]],
        ],
    ]]);

    Craft::$app->getUser()->setIdentity(semanticReferenceActor());
    $rootField->validateBlocks($owner);

    expect(implode(' ', $owner->getErrors($rootField->handle)))
        ->toContain('unavailable for this field or user');
});

it('fails closed at database serialization when element validation is skipped', function() {
    [$asset, $volume] = semanticReferenceAsset('validation-disabled-image.txt');
    $field = semanticReferenceField($volume->uid);
    $owner = semanticReferenceOwner();
    $document = semanticReferenceDocument($field, $owner, [[
        'type' => 'image',
        'attrs' => ['assetUid' => $asset->uid],
    ]]);
    Craft::$app->getUser()->setIdentity(semanticReferenceActor());

    expect(fn() => $field->serializeValueForDb($document, $owner))
        ->toThrow(InvalidDocumentException::class, 'unavailable for this field or user');
});

it('preserves trusted console imports while enforcing configured volumes', function() {
    [$asset, $volume] = semanticReferenceAsset('trusted-console-image.txt');
    $field = semanticReferenceField($volume->uid);
    $owner = semanticReferenceOwner();
    $owner->testFieldValue = semanticReferenceDocument($field, $owner, [[
        'type' => 'image',
        'attrs' => ['assetUid' => $asset->uid],
    ]]);
    Craft::$app->getUser()->setIdentity(null);

    $field->validateBlocks($owner);
    expect($owner->getErrors($field->handle))->toBe([]);

    $owner->clearErrors();
    $field->availableVolumes = [StringHelper::UUID()];
    $field->validateBlocks($owner);
    expect($owner->getErrors($field->handle))->not->toBe([]);
});

it('resolves peer asset metadata only through a currently authorized field context', function() {
    [$asset, $volume] = semanticReferenceAsset('peer-picker.txt');
    $owner = \Tests\Support\Fixtures\VizyFixtureFactory::entry('Peer picker owner');
    $field = \Tests\Support\Fixtures\VizyFixtureFactory::vizyField();
    $original = $field->getSettings();
    $section = $owner->getSection();
    $actor = semanticReferenceActor(["viewEntries:$section->uid", "saveEntries:$section->uid", "viewAssets:$volume->uid"]);
    $owner->setAuthorIds([$actor->id]);
    expect(Craft::$app->getElements()->saveElement($owner))->toBeTrue();
    $field->availableVolumes = [$volume->uid];
    $field->showUnpermittedFiles = true;
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    Craft::$app->getUser()->setIdentity($actor);
    $token = \verbb\vizy\Vizy::$plugin->getEditorContexts()->issue($owner, $field)['token'];
    $request = static function(?string $context) use ($asset, $owner, $field) {
        // Console tests retain layout-held field clones between simulated requests.
        foreach ($owner->getFieldLayout()->getCustomFieldElements() as $placement) {
            if ($placement->getField()->uid === $field->uid) $placement->setField($field);
        }
        return \Tests\Support\WebControllerHarness::withWebRequest([
            'assetId' => $asset->id, 'siteId' => $asset->siteId, 'editorContextToken' => $context,
        ], 'vizy/assets/info', static function() {
            $controller = new \verbb\vizy\controllers\AssetsController('assets', \verbb\vizy\Vizy::$plugin);
            return $controller->actionInfo()->data;
        }, ensureAdmin: false);
    };
    try {
        expect(Craft::$app->getElements()->canView($asset))->toBeFalse();
        expect(fn() => $request(null))->toThrow(\yii\web\ForbiddenHttpException::class);
        expect(fn() => $request($token . 'tampered'))->toThrow(\yii\web\ForbiddenHttpException::class);
        expect($request($token)['uid'])->toBe($asset->uid);
        $options = \verbb\vizy\helpers\FieldImageOptions::forField($field);
        expect($options['showUnpermittedFiles'])->toBeTrue();
        $links = \verbb\vizy\helpers\FieldLinkOptions::forField($field, $owner);
        $assetOption = array_values(array_filter($links, static fn($option) => $option['refHandle'] === 'asset'))[0];
        expect($assetOption['criteria'])->toHaveKey('uploaderId', null);
        $document = ['content' => [['type' => 'image', 'attrs' => ['assetUid' => $asset->uid]]]];
        expect(\verbb\vizy\helpers\FieldImagePreviews::forDocument($document, (int)$asset->siteId, $field))->toHaveKey($asset->uid);
        $field->showUnpermittedFiles = false;
        expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
        expect(fn() => $request($token))->toThrow(\yii\web\ForbiddenHttpException::class);
        expect(\verbb\vizy\helpers\FieldImagePreviews::forDocument($document, (int)$asset->siteId, $field))->toBe([]);
        $field->showUnpermittedFiles = true;
        $field->availableVolumes = [];
        expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
        expect(fn() => $request($token))->toThrow(\yii\web\ForbiddenHttpException::class);
        $field->availableVolumes = [$volume->uid];
        expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
        Craft::$app->getUserPermissions()->saveUserPermissions($actor->id, ['accessCp', "viewEntries:$section->uid", "viewAssets:$volume->uid"]);
        Craft::$app->getUserPermissions()->reset();
        expect(fn() => $request($token))->toThrow(\yii\web\ForbiddenHttpException::class);
    } finally {
        AssetSpikeFixture::ensureAdminUser();
        $field->setAttributes($original, false);
        Craft::$app->getFields()->saveField($field);
    }
});


it('preserves restricted historical images during revision creation without trusting new copies', function() {
    [$asset, $volume] = semanticReferenceAsset('revision-history.txt');
    $field = VizyFixtureFactory::vizyField();
    $originalVolumes = $field->availableVolumes;
    $image = ['type' => 'image', 'attrs' => ['assetUid' => $asset->uid]];

    try {
        $field->availableVolumes = [$volume->uid];
        expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
        $document = json_decode(VizyFixtureFactory::paragraphDocument('Historical image'), true);
        $document['content'][] = $image;
        $owner = VizyFixtureFactory::entry('Restricted revision image', json_encode($document));
        $actor = semanticReferenceActor();
        Craft::$app->getUser()->setIdentity($actor);
        \verbb\vizy\Vizy::$plugin->getContentBaselines()->clear();

        $revisionId = Craft::$app->getRevisions()->createRevision($owner, $actor->id, force: true);
        $stored = Entry::find()->id($revisionId)->siteId($owner->siteId)->revisions()->status(null)->one();
        expect($stored->getFieldValue($field->handle)->toArray()['content'])
            ->toContain($image);

        $document['content'][] = $image;
        $owner->setFieldValue($field->handle, $document);
        \verbb\vizy\Vizy::$plugin->getContentBaselines()->clear();
        expect(fn() => Craft::$app->getRevisions()->createRevision($owner, $actor->id, force: true))
            ->toThrow(InvalidDocumentException::class);
    } finally {
        AssetSpikeFixture::ensureAdminUser();
        $field->availableVolumes = $originalVolumes;
        Craft::$app->getFields()->saveField($field);
    }
});
