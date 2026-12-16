<?php

declare(strict_types=1);

use craft\elements\Asset;
use craft\elements\Entry;
use craft\errors\InvalidSubpathException;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Assets;
use craft\helpers\ElementHelper;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use Tests\Support\Fixtures\AssetSpikeFixture;
use Tests\Support\Fixtures\MatrixSupportFixture;
use verbb\vizy\elements\MatrixAnchor;
use verbb\vizy\Vizy;

beforeEach(function() {
    AssetSpikeFixture::ensureAdminUser();
});

/** Adds an Assets field with an upload location to the rows of a Matrix field inside a block. */
function matrixRowUploadFixture(string $subpath, bool $restricted, ?string $subfolder = null): array
{
    $f = new MatrixSupportFixture();
    $files = AssetSpikeFixture::assetsField($subpath);

    if ($restricted) {
        $files->restrictLocation = true;
        $files->restrictedLocationSource = $files->defaultUploadLocationSource;
        $files->restrictedLocationSubpath = $subpath;
        // Only the restricted settings apply, so a different default shows which one was matched.
        $files->defaultUploadLocationSubpath = 'unused';

        if ($subfolder !== null) {
            $files->allowSubfolders = true;
            $files->restrictedDefaultUploadSubpath = $subfolder;
        }

        expect(Craft::$app->getFields()->saveField($files))->toBeTrue();
    }

    $layout = new FieldLayout(['uid' => StringHelper::UUID(), 'type' => Entry::class]);
    $layout->setTabs([new FieldLayoutTab([
        'uid' => StringHelper::UUID(), 'layout' => $layout, 'name' => 'Content',
        'elements' => [new CustomField($f->text), new CustomField($files)],
    ])]);
    $f->rowType->setFieldLayout($layout);
    expect(Craft::$app->getEntries()->saveEntryType($f->rowType))->toBeTrue();
    Craft::$app->getFields()->refreshFields();
    $f->owner->slug = 'upload-' . strtolower(StringHelper::randomString(8));

    return [$f, $files];
}

function matrixRowUploadPayload(MatrixSupportFixture $f, Assets $files, Asset $asset): array
{
    $payload = $f->payload(['With a file']);
    $payload['entries'][array_key_first($payload['entries'])]['fields'][$files->handle] = [$asset->id];

    return $payload;
}

function matrixRowAssetFolder(Asset $asset): ?string
{
    return Asset::find()->id($asset->id)->status(null)->one()?->getFolder()->path;
}

it('files uploads in Matrix rows by the entry the block belongs to', function(bool $restricted) {
    [$f, $files] = matrixRowUploadFixture('r/{rootOwner.slug}', $restricted);
    $asset = AssetSpikeFixture::createTempAsset('row.txt');
    $owner = $f->save([$f->block(StringHelper::UUID(), matrixRowUploadPayload($f, $files, $asset))]);

    expect(AssetSpikeFixture::isTempAsset($asset))->toBeFalse()
        ->and(matrixRowAssetFolder($asset))->toBe("r/{$owner->slug}/");
})->with(['default location' => false, 'restricted location' => true]);

it('leaves files in Matrix rows where they are until a draft is published', function() {
    $admin = AssetSpikeFixture::ensureAdminUser();
    [$f, $files] = matrixRowUploadFixture('r/{rootOwner.slug}', true);
    $uid = StringHelper::UUID();
    $asset = AssetSpikeFixture::createTempAsset('draft.txt');
    $owner = $f->save([$f->block($uid, $f->payload(['Live']))]);
    $draft = Craft::$app->getDrafts()->createDraft($owner, $admin->id, 'Row upload');
    $draft = $f->save([$f->block($uid, matrixRowUploadPayload($f, $files, $asset))], $f->reload($draft));

    expect(AssetSpikeFixture::isTempAsset($asset))->toBeTrue();

    Craft::$app->getDrafts()->applyDraft($f->reload($draft));
    $rows = $f->rows($uid, $owner);

    expect(matrixRowAssetFolder($asset))->toBe("r/{$owner->slug}/")
        ->and($rows)->toHaveCount(1)
        ->and($rows[0]->getFieldValue($files->handle)->ids())->toBe([$asset->id]);
});

it('resolves the root owner of Matrix rows through their anchor', function() {
    $admin = AssetSpikeFixture::ensureAdminUser();
    $f = new MatrixSupportFixture(nested: true);
    $uid = StringHelper::UUID();
    $inner = $f->payload(['Outer']);
    $key = array_key_first($inner['entries']);
    $inner['entries'][$key]['fields'][$f->nestedMatrix->handle] = [
        'entries' => ['new1' => ['type' => $f->innerType->handle, 'fields' => [$f->text->handle => 'Inner']]],
        'sortOrder' => ['new1'],
    ];
    $owner = $f->save([$f->block($uid, $inner)]);
    $revisionId = Craft::$app->getRevisions()->createRevision($owner, $admin->id, force: true);
    $revision = Entry::find()->id($revisionId)->revisions()->status(null)->one();
    $draft = $f->reload(Craft::$app->getDrafts()->createDraft($owner, $admin->id, 'Root owner'));

    $liveRow = $f->rows($uid, $owner)[0];
    $innerRow = $liveRow->getFieldValue($f->nestedMatrix->handle)->one();
    $draftRow = $f->rows($uid, $draft)[0];
    $revisionDocument = $revision->getFieldValue($f->field->handle);
    $revisionRow = $revisionDocument->blockElement($revisionDocument->findBlock($uid))->getFieldValue($f->matrix->handle)->one();

    expect($liveRow->getRootOwner()->id)->toBe($owner->id)
        ->and($innerRow->getRootOwner()->id)->toBe($owner->id)
        ->and(ElementHelper::isCanonical($liveRow))->toBeTrue()
        ->and($draftRow->getRootOwner()->id)->toBe($draft->id)
        ->and($draftRow->getRootOwner()->getIsDraft())->toBeTrue()
        ->and($revisionRow->getRootOwner()->id)->toBe($revision->id)
        ->and($revisionRow->getRootOwner()->getIsRevision())->toBeTrue()
        ->and($liveRow->getOwner())->toBeInstanceOf(MatrixAnchor::class)
        ->and(Vizy::$plugin->getAnchors()->getAnchor($owner, $f->field, $uid)->getRootOwner()->id)->toBe($owner->id);
});

it('keeps an anchor whose entry is gone as its own root owner', function() {
    $anchor = new MatrixAnchor();

    expect($anchor->getRootOwner())->toBe($anchor);
});

it('explains that Matrix rows in a block use rootOwner in upload locations', function(string $subpath, bool $restricted, ?string $subfolder, string $setting, string $resolved, string $suggestion) {
    [$f, $files] = matrixRowUploadFixture($subpath, $restricted, $subfolder);
    $asset = AssetSpikeFixture::createTempAsset('row.txt');

    expect(fn() => $f->save([$f->block(StringHelper::UUID(), matrixRowUploadPayload($f, $files, $asset))]))
        ->toThrow(InvalidSubpathException::class, "Matrix rows in a Vizy block can’t use “owner” in the Images Spike field’s {$setting} setting (“{$resolved}”). Use “rootOwner” instead, such as “{$suggestion}”.");
    expect(AssetSpikeFixture::isTempAsset($asset))->toBeTrue();
})->with([
    'default location' => ['r/{owner.slug}', false, null, 'Default Upload Location', 'r/{owner.slug}', 'r/{rootOwner.slug}'],
    'default location with slashes' => ['/r/{owner.slug}/', false, null, 'Default Upload Location', 'r/{owner.slug}', 'r/{rootOwner.slug}'],
    'owner chain' => ['r/{owner.owner.slug}', false, null, 'Default Upload Location', 'r/{owner.owner.slug}', 'r/{rootOwner.slug}'],
    'restricted location' => ['r/{owner.slug}', true, null, 'Asset Location', 'r/{owner.slug}', 'r/{rootOwner.slug}'],
    'restricted location with subfolder' => ['r', true, '{owner.slug}', 'Default Upload Location', 'r/{owner.slug}', 'r/{rootOwner.slug}'],
    'Twig tag' => ['r/{{ owner.title|lower }}', false, null, 'Default Upload Location', 'r/{{ owner.title|lower }}', 'r/{{ rootOwner.title|lower }}'],
]);

it('keeps Craft’s error for upload locations that don’t use owner in a block', function() {
    [$f, $files] = matrixRowUploadFixture('r/{rootOwner.missingAttribute}', false);
    $asset = AssetSpikeFixture::createTempAsset('row.txt');

    expect(fn() => $f->save([$f->block(StringHelper::UUID(), matrixRowUploadPayload($f, $files, $asset))]))
        ->toThrow(InvalidSubpathException::class, 'The Images Spike field’s Default Upload Location setting has an invalid subpath (“r/{rootOwner.missingAttribute}”).');
});
