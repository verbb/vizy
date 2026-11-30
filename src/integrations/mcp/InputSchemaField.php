<?php
namespace verbb\vizy\integrations\mcp;

use craft\base\InputSchemaFieldInterface;

// Craft 5.12.0 added input schemas for fields, after Vizy's minimum Craft version. Declaring
// the interface conditionally lets VizyField implement it without a fatal on older Craft,
// where this stays an empty marker.
if (interface_exists(InputSchemaFieldInterface::class)) {
    /**
     * @internal
     */
    interface InputSchemaField extends InputSchemaFieldInterface
    {
    }
} else {
    /**
     * @internal
     */
    interface InputSchemaField
    {
    }
}
