<?php

declare(strict_types=1);

use craft\elements\Entry;
use craft\helpers\Gql as GqlHelper;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\models\GqlSchema;
use Tests\Support\Fixtures\AssetSpikeFixture;
use Tests\Support\Fixtures\VizyFixtureFactory;
use verbb\vizy\document\VizyDocument;
use verbb\vizy\gql\GqlElementAccess;
use verbb\vizy\gql\GqlHelpers;

it('looks up link targets again after a mutation field changes them in the same operation', function() {
    AssetSpikeFixture::ensureAdminUser();
    $field = VizyFixtureFactory::vizyField();
    $target = VizyFixtureFactory::entry('Memo mutation target ' . StringHelper::randomString(6));
    $mark = ['type' => 'link', 'attrs' => ['type' => 'entry', 'targetUid' => $target->uid, 'siteMode' => 'current']];
    $owner = VizyFixtureFactory::entry('Memo mutation owner ' . StringHelper::randomString(6), Json::encode([
        'type' => 'doc',
        'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
        'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Link', 'marks' => [$mark]]]]],
    ]));

    $section = $owner->getSection()->handle;
    $type = $owner->getType()->handle;
    $typeName = Entry::gqlTypeName($owner->getType());
    $linkType = GqlHelpers::markTypeName('link');
    $links = "... on {$typeName} { {$field->handle} { nodes { children { marks { ... on {$linkType} { url } } } } } }";
    $query = <<<GQL
        mutation {
          before: save_{$section}_{$type}_Entry(id: {$owner->id}) { {$links} }
          disable: save_{$section}_{$type}_Entry(id: {$target->id}, enabled: false) { id }
          after: save_{$section}_{$type}_Entry(id: {$owner->id}) { {$links} }
        }
        GQL;

    $gql = Craft::$app->getGql();
    $general = Craft::$app->getConfig()->getGeneral();
    $caching = $general->enableGraphqlCaching;
    $general->enableGraphqlCaching = false;
    $gql->flushCaches();
    // Craft's flushCaches() keeps the field layout arguments an earlier test built, which
    // reference a QueryArgument type from the flushed registry and fail schema validation.
    (fn() => $this->_fieldArguments = [])->call($gql);

    try {
        $result = $gql->executeQuery(GqlHelper::createFullAccessSchema(), $query, debugMode: true);
        expect($result['errors'] ?? [])->toBe([], json_encode($result));
        $url = static fn(string $key): ?string => $result['data'][$key][$field->handle]['nodes'][0]['children'][0]['marks'][0]['url'];

        expect($url('before'))->toBe($target->getUrl())
            ->and($url('after'))->toBeNull();
    } finally {
        $general->enableGraphqlCaching = $caching;
        $gql->flushCaches();
    }
});

it('doesn’t reuse a lookup made under another schema while the memo is active', function() {
    $target = VizyFixtureFactory::entry('Memo schema target ' . StringHelper::randomString(6));
    $siteUid = Craft::$app->getSites()->getSiteById($target->siteId)->uid;
    $allowed = new GqlSchema([
        'uid' => StringHelper::UUID(), 'name' => 'Memo allowed',
        'scope' => ['sections.' . $target->getSection()->uid . ':read', "sites.{$siteUid}:read"],
    ]);
    $denied = new GqlSchema([
        'uid' => StringHelper::UUID(), 'name' => 'Memo denied',
        'scope' => ['sections.' . StringHelper::UUID() . ':read', "sites.{$siteUid}:read"],
    ]);
    $gql = Craft::$app->getGql();

    // As if a query started and never finished, such as after an exception outside webonyx.
    GqlElementAccess::beginQuery();

    try {
        $gql->setActiveSchema($allowed);
        expect(GqlElementAccess::elementByUid($target->uid, Entry::class, $target->siteId)?->id)->toBe($target->id);

        $gql->setActiveSchema($denied);
        expect(GqlElementAccess::elementByUid($target->uid, Entry::class, $target->siteId))->toBeNull();
    } finally {
        GqlElementAccess::endQuery();
        $gql->setActiveSchema(null);
    }
});
