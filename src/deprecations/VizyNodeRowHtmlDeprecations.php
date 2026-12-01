<?php
namespace verbb\vizy\deprecations;

use verbb\vizy\Vizy;

use Craft;

use Twig\Markup;

/**
 * Vizy 3's per-node render methods on the rows `VizyDocument::all()` and `query()` return.
 *
 * Vizy 3's Manual Render and Modular Templates docs render each row with `node.renderHtml()`.
 * Without these, Twig renders nothing for the row (or fails in devMode). Each method renders the
 * row through the document renderer, as GraphQL's node `html` does. Removed in Vizy 5.
 */
trait VizyNodeRowHtmlDeprecations
{
    // Public Methods
    // =========================================================================

    /**
     * Vizy 3's render config set node properties, which have no Vizy 4 equivalent, so it's ignored.
     *
     * @deprecated Use VizyDocument::render() with node and mark templates. Removed in Vizy 5.
     */
    public function renderHtml(array $config = []): Markup
    {
        $this->_warnNodeRowHtml('renderHtml');

        return Vizy::$plugin->getRenderer()->renderNode($this->document(), $this->toArray());
    }

    /**
     * @deprecated Use VizyDocument::render() with node and mark templates. Removed in Vizy 5.
     */
    public function renderNode(array $config = []): string
    {
        $this->_warnNodeRowHtml('renderNode');

        return (string)Vizy::$plugin->getRenderer()->renderNode($this->document(), $this->toArray());
    }


    // Private Methods
    // =========================================================================

    private function _warnNodeRowHtml(string $method): void
    {
        Craft::$app->getDeprecator()->log(
            static::class . '::' . $method,
            "Rendering a single node with {$method}() is deprecated. Use the field’s render() with node and mark templates. It will be removed in Vizy 5.",
        );
    }
}
