<?php

declare(strict_types=1);

use craft\elements\User;
use craft\helpers\StringHelper;
use craft\models\GqlSchema;
use Tests\Support\Fixtures\AssetSpikeFixture;
use Tests\Support\Fixtures\VizyFixtureFactory;
use verbb\vizy\gql\GqlElementAccess;
use verbb\vizy\gql\GqlHelpers;
use verbb\vizy\gql\GqlMark;
use verbb\vizy\gql\types\generators\VizyNodeGenerator;

function schemaUserActor(array $permissions): User
{
    $user = new User([
        'username' => 'gqlschemauser' . StringHelper::randomString(6),
        'email' => StringHelper::randomString(8) . '@example.test',
        'active' => true,
        'pending' => false,
    ]);
    $user->newPassword = 'Testing1!';
    expect(Craft::$app->getElements()->saveElement($user))->toBeTrue();

    Craft::$app->getUserPermissions()->saveUserPermissions($user->id, [
        'accessCp',
        'editSite:' . Craft::$app->getSites()->getPrimarySite()->uid,
        ...$permissions,
    ]);
    Craft::$app->getUserPermissions()->reset();

    return $user;
}

it('limits GraphQL link and image lookups to elements a user-bound schema user can view', function() {
    if (!property_exists(GqlSchema::class, 'user')) {
        $this->markTestSkipped('User-bound GraphQL schemas need Craft 5.12 or later.');
    }

    // Neither the target entry nor the asset belongs to the API users.
    $target = VizyFixtureFactory::entry('Peer GraphQL target ' . StringHelper::randomString(6));
    $section = $target->getSection();
    $asset = AssetSpikeFixture::createTempAsset('peer-gql.txt', 'peer');
    $volume = AssetSpikeFixture::volume();
    $folder = Craft::$app->getAssets()->getRootFolderByVolumeId($volume->id);
    expect(Craft::$app->getAssets()->moveAsset($asset, $folder))->toBeTrue();
    $asset = Craft::$app->getAssets()->getAssetById($asset->id);

    $basePermissions = ["viewEntries:$section->uid", "viewAssets:$volume->uid"];
    $withoutPeers = schemaUserActor($basePermissions);
    $withPeers = schemaUserActor([...$basePermissions, "viewPeerEntries:$section->uid", "viewPeerAssets:$volume->uid"]);

    $mark = GqlMark::fromRaw(['type' => 'link', 'attrs' => [
        'type' => 'entry', 'targetUid' => $target->uid, 'siteMode' => 'current',
    ]]);
    $assetMark = GqlMark::fromRaw(['type' => 'link', 'attrs' => [
        'type' => 'asset', 'targetUid' => $asset->uid, 'siteMode' => 'current',
    ]]);
    $document = VizyFixtureFactory::document(json_encode([
        'type' => 'doc',
        'attrs' => ['schemaVersion' => \verbb\vizy\document\VizyDocument::CURRENT_SCHEMA_VERSION],
        'content' => [['type' => 'image', 'attrs' => ['assetUid' => $asset->uid, 'siteMode' => 'current']]],
    ]), $target);
    $imageNode = GqlHelpers::queryRootNodes($document, [])[0];
    $imageAsset = VizyNodeGenerator::generateType('image')->getField('asset')->resolveFn;
    $siteId = $target->siteId;
    $gql = Craft::$app->getGql();

    try {
        // The schema scope lets both users query the section and volume, as Craft's
        // own entries and assets queries would, but only one may view peers' elements.
        $gql->setActiveSchema($gql->getSchemaForUser($withoutPeers));
        expect(GqlElementAccess::allowsElement($target))->toBeFalse()
            ->and(GqlElementAccess::allowsElement($asset))->toBeFalse()
            ->and($mark->linkElement($siteId))->toBeNull()
            ->and($mark->linkUrl($siteId))->toBeNull()
            ->and($assetMark->linkElement($siteId))->toBeNull()
            ->and($imageAsset($imageNode))->toBeNull();

        $gql->setActiveSchema($gql->getSchemaForUser($withPeers));
        expect($mark->linkElement($siteId)?->id)->toBe($target->id)
            ->and($mark->linkUrl($siteId))->toBe($target->getUrl())
            ->and($assetMark->linkElement($siteId)?->id)->toBe($asset->id)
            ->and($imageAsset($imageNode)?->id)->toBe($asset->id);

        // Token and public schemas have no user, so the schema scope alone decides.
        $gql->setActiveSchema(new GqlSchema([
            'name' => 'Token schema ' . StringHelper::randomString(6),
            'scope' => [
                "sections.$section->uid:read",
                "volumes.$volume->uid:read",
                'sites.' . Craft::$app->getSites()->getSiteById($siteId)->uid . ':read',
            ],
        ]));
        expect($mark->linkElement($siteId)?->id)->toBe($target->id)
            ->and($assetMark->linkElement($siteId)?->id)->toBe($asset->id)
            ->and($imageAsset($imageNode)?->id)->toBe($asset->id);
    } finally {
        $gql->setActiveSchema(null);
        AssetSpikeFixture::ensureAdminUser();
    }
});
