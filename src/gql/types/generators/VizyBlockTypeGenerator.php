<?php
namespace verbb\vizy\gql\types\generators;

use verbb\vizy\Vizy;
use verbb\vizy\fields\VizyField;
use verbb\vizy\gql\GqlHelpers;
use verbb\vizy\gql\GqlNode;
use verbb\vizy\gql\interfaces\VizyBlockInterface;
use verbb\vizy\gql\types\VizyBlockType;
use verbb\vizy\models\BlockType;

use Craft;
use craft\gql\base\Generator;
use craft\gql\base\GeneratorInterface;
use craft\gql\base\SingleGeneratorInterface;
use craft\gql\GqlEntityRegistry;

use GraphQL\Type\Definition\ResolveInfo;

class VizyBlockTypeGenerator extends Generator implements GeneratorInterface, SingleGeneratorInterface
{
    // Static Methods
    // =========================================================================

    public static function generateTypes(mixed $context = null): array
    {
        if ($context instanceof VizyField) {
            $blockTypes = $context->getAllowedBlockTypes();
        } else {
            $blockTypes = Vizy::$plugin->getBlockTypes()->getAllBlockTypes();
        }

        $gqlTypes = [];

        foreach ($blockTypes as $blockType) {
            $type = static::generateType($blockType);
            $gqlTypes[$type->name] = $type;
        }

        return $gqlTypes;
    }

    public static function generateType(mixed $context): mixed
    {
        $typeName = GqlHelpers::blockTypeName($context);

        if ($entity = GqlEntityRegistry::getEntity($typeName)) {
            return $entity;
        }

        $layout = $context->getFieldLayout();
        $contentFields = $layout ? self::getContentFields($layout) : [];

        foreach ($contentFields as &$definition) {
            if (!is_array($definition) || !isset($definition['resolve'])) {
                continue;
            }

            $resolver = $definition['resolve'];
            $definition['resolve'] = static function(mixed $source, array $arguments, mixed $resolverContext, ResolveInfo $resolveInfo) use ($resolver): mixed {
                // Craft field resolvers expect the field-owning Element. Vizy's
                // GraphQL object is backed by a GqlNode, so hydrate the ephemeral
                // Block before delegating Matrix, Assets, Entries, and third-party
                // field resolvers. Fields without an explicit resolver continue
                // through VizyBlockType::resolve().
                if ($source instanceof GqlNode && ($block = $source->block()) !== null) {
                    $source = $source->document()->blockElement($block);
                }

                return call_user_func($resolver, $source, $arguments, $resolverContext, $resolveInfo);
            };
        }

        unset($definition);

        // A field whose handle is also a Vizy field name keeps the merge below, so
        // existing queries return what they always have, and is also exposed under
        // `_<handle>`, which can't collide because Craft handles start with a letter.
        $aliases = [];

        foreach ($contentFields as $handle => $definition) {
            if (in_array($handle, GqlHelpers::BLOCK_FIELD_NAMES, true)) {
                $aliases['_' . $handle] = self::_aliasDefinition((string)$handle, $definition);
                self::_deprecateCollision($context, (string)$handle);
            }
        }

        $fields = array_merge(VizyBlockInterface::getFieldDefinitions(), $contentFields, $aliases);
        $prepared = Craft::$app->getGql()->prepareFieldDefinitions($fields, $typeName);

        return GqlEntityRegistry::createEntity($typeName, new VizyBlockType([
            'name' => $typeName,
            'fields' => static fn() => $prepared,
        ]));
    }


    // Private Methods
    // =========================================================================

    private static function _aliasDefinition(string $handle, mixed $definition): array
    {
        $definition = is_array($definition) ? $definition : ['type' => $definition];
        $definition['name'] = '_' . $handle;

        if (isset($definition['resolve'])) {
            $resolver = $definition['resolve'];
            $definition['resolve'] = static function(mixed $source, array $arguments, mixed $resolverContext, ResolveInfo $resolveInfo) use ($resolver, $handle): mixed {
                // Craft field resolvers read the field's handle from the resolve info.
                $resolveInfo = clone $resolveInfo;
                $resolveInfo->fieldName = $handle;

                return call_user_func($resolver, $source, $arguments, $resolverContext, $resolveInfo);
            };
        }

        return $definition;
    }

    private static function _deprecateCollision(BlockType $blockType, string $handle): void
    {
        $key = "verbb\\vizy\\gql\\blockFieldHandle:{$blockType->uid}:{$handle}";

        // Schemas are built on every GraphQL request, so log each field at most once a day.
        if (!Craft::$app->getCache()->add('vizy:gqlHandleDeprecation:' . md5($key), true, 86400)) {
            return;
        }

        Craft::$app->getDeprecator()->log(
            $key,
            "The “{$handle}” field in the “{$blockType->name}” Block Type has the same handle as a Vizy GraphQL field, so GraphQL can return the wrong value for it. "
            . "Query it as `_{$handle}` instead, and change its handle in the Block Type’s field layout.",
        );
    }
}
