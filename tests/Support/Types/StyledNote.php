<?php
namespace Tests\Support\Types;

use verbb\vizy\base\Node;

/** A custom node that stores its own `style` attribute. */
class StyledNote extends Node
{
    public static ?string $type = 'styledNote';

    public static function moduleId(): string
    {
        return 'acme/node/styledNote';
    }

    public static function label(): string
    {
        return 'Styled Note';
    }

    public static function tag(): string|array|null
    {
        return 'aside';
    }
}
