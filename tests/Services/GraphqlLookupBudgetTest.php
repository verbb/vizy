<?php

declare(strict_types=1);

use craft\elements\Entry;
use craft\helpers\Gql as GqlHelper;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use Tests\Support\Fixtures\AssetSpikeFixture;
use Tests\Support\Fixtures\VizyFixtureFactory;
use Tests\Support\Performance\QueryProfiler;
use verbb\vizy\document\VizyDocument;
use verbb\vizy\gql\GqlHelpers;

it('looks up each GraphQL link and image target once per query rather than per occurrence', function() {
    $field = VizyFixtureFactory::vizyField();
    $target = VizyFixtureFactory::entry('Repeated GraphQL target ' . StringHelper::randomString(6));
    $asset = AssetSpikeFixture::createTempAsset('repeated-gql.txt', 'repeated');
    $volume = AssetSpikeFixture::volume();
    $folder = Craft::$app->getAssets()->getRootFolderByVolumeId($volume->id);
    expect(Craft::$app->getAssets()->moveAsset($asset, $folder))->toBeTrue();
    AssetSpikeFixture::ensureAdminUser();

    $mark = ['type' => 'link', 'attrs' => ['type' => 'entry', 'targetUid' => $target->uid, 'siteMode' => 'current']];
    $owner = static function(int $count) use ($mark, $asset): Entry {
        $content = [];

        for ($i = 0; $i < $count; $i++) {
            $content[] = ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Link', 'marks' => [$mark]]]];
            $content[] = ['type' => 'image', 'attrs' => ['assetUid' => $asset->uid, 'siteMode' => 'current']];
        }

        return VizyFixtureFactory::entry("Repeated GraphQL links {$count} " . StringHelper::randomString(6), Json::encode([
            'type' => 'doc',
            'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
            'content' => $content,
        ]));
    };
    $one = $owner(1);
    $ten = $owner(10);

    $ownerType = Entry::gqlTypeName($one->getType());
    $linkType = GqlHelpers::markTypeName('link');
    $imageType = GqlHelpers::nodeTypeName('image');
    $query = static fn(Entry $entry): string => <<<GQL
        {
          entries(id: {$entry->id}) {
            ... on {$ownerType} {
              {$field->handle} {
                nodes {
                  ... on {$imageType} { asset { id } }
                  children { marks { ... on {$linkType} { url element { id } } } }
                }
              }
            }
          }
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
    $schema = GqlHelper::createFullAccessSchema();
    $execute = static function(Entry $entry) use ($gql, $schema, $query): array {
        $result = $gql->executeQuery($schema, $query($entry), debugMode: true);
        expect($result['errors'] ?? [])->toBe([], json_encode($result));

        return $result;
    };
    $values = static function(array $result) use ($field): array {
        $values = [];

        foreach ($result['data']['entries'][0][$field->handle]['nodes'] as $node) {
            $values[] = $node['asset']['id'] ?? $node['children'][0]['marks'][0] ?? null;
        }

        return $values;
    };

    try {
        // Warm the schema and other per-request caches, so both profiles measure only the lookups.
        $execute($one);
        $oneProfile = QueryProfiler::profile(static fn() => $execute($one));
        $result = null;
        $tenProfile = QueryProfiler::profile(static function() use ($execute, $ten, &$result) {
            return $result = $execute($ten);
        });
        fwrite(STDERR, "\nRepeated GraphQL lookups: " . json_encode(['one' => $oneProfile, 'ten' => $tenProfile]) . "\n");

        $link = ['url' => $target->getUrl(), 'element' => ['id' => (string)$target->id]];
        expect($values($result))->toBe(array_merge(...array_fill(0, 10, [$link, (string)$asset->id])))
            ->and($tenProfile['queries'])->toBeLessThanOrEqual($oneProfile['queries']);

        // Each query looks its targets up again, so a target that changes between queries isn't stale.
        $target->enabled = false;
        expect(Craft::$app->getElements()->saveElement($target))->toBeTrue();
        expect($values($execute($one)))->toBe([['url' => null, 'element' => null], (string)$asset->id]);
    } finally {
        $general->enableGraphqlCaching = $caching;
        $gql->flushCaches();
    }
});
