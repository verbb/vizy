<?php
namespace verbb\vizy\integrations\mcp;

use craft\base\McpOutputFieldInterface;

// Craft 5.12.1 added MCP output for fields, after Vizy's minimum Craft version. Declaring
// the interface conditionally lets VizyField implement it without a fatal on older Craft,
// where this stays an empty marker and Craft serializes the field as it always has.
if (interface_exists(McpOutputFieldInterface::class)) {
    /**
     * @internal
     */
    interface McpOutputField extends McpOutputFieldInterface
    {
    }
} else {
    /**
     * @internal
     */
    interface McpOutputField
    {
    }
}
