<?php

declare(strict_types=1);

use GraphQL\Error\UserError;
use PHPUnit\Framework\TestCase;
use verbb\vizy\gql\types\NodeCollectionType;

final class GqlWhereConditionTest extends TestCase
{
    public function testCallbackConditionsAreRejected(): void
    {
        $conditions = [
            ['callback', 'strlen'],
            ['CallBack', 'strlen'],
            ['and', ['type' => 'paragraph'], ['callback', 'strlen']],
            ['or', ['not', ['callback', 'strlen']]],
        ];

        foreach ($conditions as $condition) {
            try {
                $this->_assertSafeWhereCondition($condition);
                self::fail('Expected a callback condition to be rejected.');
            } catch (UserError $e) {
                self::assertSame('Callback conditions are not available in GraphQL queries.', $e->getMessage());
            }
        }
    }

    public function testOrdinaryConditionsAreAllowed(): void
    {
        $conditions = [
            null,
            'paragraph',
            ['type' => 'paragraph'],
            ['in', 'type', ['paragraph', 'heading']],
            ['and', ['type' => 'paragraph'], ['like', 'text', 'callback']],
            ['not', ['type' => 'vizyBlock']],
        ];

        foreach ($conditions as $condition) {
            $this->_assertSafeWhereCondition($condition);
        }

        $this->addToAssertionCount(count($conditions));
    }

    private function _assertSafeWhereCondition(mixed $condition): void
    {
        $method = new ReflectionMethod(NodeCollectionType::class, '_assertSafeWhereCondition');
        $method->invoke(null, $condition);
    }
}
