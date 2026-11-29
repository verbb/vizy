<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use verbb\vizy\models\NodeCollection;

final class NodeConfigCleanseTest extends TestCase
{
    public function testEventAndBehaviorKeysAreRemoved(): void
    {
        $config = $this->_cleanseConfig([
            'type' => 'paragraph',
            'on init' => 'strlen',
            'as marker' => ['class' => 'yii\base\Behavior'],
            'content' => [['type' => 'text', 'text' => 'Hello']],
        ]);

        self::assertSame([
            'type' => 'paragraph',
            'content' => [['type' => 'text', 'text' => 'Hello']],
        ], $config);
    }

    public function testNestedValuesAreLeftAlone(): void
    {
        $node = [
            'type' => 'vizyBlock',
            'attrs' => [
                'id' => 'vizy-block-1',
                'values' => [
                    'content' => ['fields' => ['on note' => 'Kept', 'as label' => 'Kept']],
                ],
            ],
            'marks' => [['type' => 'bold']],
        ];

        self::assertSame($node, $this->_cleanseConfig($node));
        self::assertSame('text', $this->_cleanseConfig('text'));
    }

    private function _cleanseConfig(mixed $config): mixed
    {
        $collection = (new ReflectionClass(NodeCollection::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(NodeCollection::class, '_cleanseConfig');

        return $method->invoke($collection, $config);
    }
}
