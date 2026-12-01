<?php

declare(strict_types=1);

use craft\elements\Entry;
use craft\helpers\Gql as GqlHelper;
use craft\helpers\Json;
use Tests\Support\Fixtures\VizyFixtureFactory;
use verbb\vizy\document\VizyDocument;
use verbb\vizy\gql\GqlHelpers;

it('resolves current-site GraphQL link URLs and elements in the queried entry’s site', function() {
    [$siteA, $siteB] = VizyFixtureFactory::ensureSites(2);
    $field = VizyFixtureFactory::vizyField();
    $section = VizyFixtureFactory::multisiteSection($field, 2, [$siteA, $siteB]);
    $target = VizyFixtureFactory::entryOnSite($section, $field, $siteA, 'Site link target', VizyFixtureFactory::paragraphDocument('Target'));

    // Give the target a different URI on the second site, so the two sites can't share a URL.
    $targetB = Entry::find()->id($target->id)->siteId($siteB->id)->status(null)->one();
    $targetB->slug = 'site-link-target-b-' . $target->id;
    expect(Craft::$app->getElements()->saveElement($targetB))->toBeTrue();

    $linkAttrs = ['type' => 'entry', 'targetUid' => $target->uid, 'siteMode' => 'current'];
    $owner = VizyFixtureFactory::entryOnSite($section, $field, $siteA, 'Site link owner', Json::encode([
        'type' => 'doc',
        'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
        'content' => [[
            'type' => 'paragraph',
            'content' => [[
                'type' => 'text',
                'text' => 'Target',
                'marks' => [['type' => 'link', 'attrs' => $linkAttrs]],
            ]],
        ]],
    ]));

    $ownerType = Entry::gqlTypeName($owner->getType());
    $linkType = GqlHelpers::markTypeName('link');
    $query = static fn(string $site): string => <<<GQL
        {
          entries(id: {$owner->id}, site: "{$site}") {
            siteId
            ... on {$ownerType} {
              {$field->handle} {
                nodes {
                  children {
                    marks {
                      ... on {$linkType} { url element { id siteId } }
                    }
                  }
                }
              }
            }
          }
        }
        GQL;
    $links = static function(array $result) use ($field): array {
        expect($result['errors'] ?? [])->toBe([], json_encode($result));

        return array_map(static fn(array $entry): array => [
            'siteId' => (int)$entry['siteId'],
            'mark' => $entry[$field->handle]['nodes'][0]['children'][0]['marks'][0],
        ], $result['data']['entries']);
    };

    $gql = Craft::$app->getGql();
    $general = Craft::$app->getConfig()->getGeneral();
    $caching = $general->enableGraphqlCaching;
    $general->enableGraphqlCaching = false;
    $gql->flushCaches();
    // Craft's flushCaches() keeps the field layout arguments an earlier test built, which
    // reference a QueryArgument type from the flushed registry and fail schema validation.
    (fn() => $this->_fieldArguments = [])->call($gql);
    $schema = GqlHelper::createFullAccessSchema();
    $expected = static fn(int $siteId): array => [
        'url' => Entry::find()->id($target->id)->siteId($siteId)->one()->getUrl(),
        'element' => ['id' => (string)$target->id, 'siteId' => $siteId],
    ];

    try {
        // The request runs on the primary site, but the queried content belongs to the second site.
        expect(Craft::$app->getSites()->getCurrentSite()->id)->toBe($siteA->id)
            ->and($expected($siteB->id)['url'])->not->toBe($expected($siteA->id)['url']);

        expect($links($gql->executeQuery($schema, $query($siteB->handle), debugMode: true)))->toBe([
            ['siteId' => $siteB->id, 'mark' => $expected($siteB->id)],
        ]);

        // Each site's copy of the content links to that site's copy of the target.
        $all = $links($gql->executeQuery($schema, $query('*'), debugMode: true));
        $bySite = array_column($all, 'mark', 'siteId');
        expect($bySite[$siteA->id] ?? null)->toBe($expected($siteA->id))
            ->and($bySite[$siteB->id] ?? null)->toBe($expected($siteB->id));

        // A target that is disabled on the request's site still resolves on the content's site.
        $targetA = Entry::find()->id($target->id)->siteId($siteA->id)->one();
        $targetA->enabledForSite = false;
        expect(Craft::$app->getElements()->saveElement($targetA))->toBeTrue();
        expect($links($gql->executeQuery($schema, $query($siteB->handle), debugMode: true)))->toBe([
            ['siteId' => $siteB->id, 'mark' => $expected($siteB->id)],
        ]);
    } finally {
        $general->enableGraphqlCaching = $caching;
        $gql->flushCaches();
    }
});
