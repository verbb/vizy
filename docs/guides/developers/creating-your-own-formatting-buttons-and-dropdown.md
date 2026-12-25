# Creating Your Own Formatting Buttons and Dropdown

The Formatting dropdown keeps headings, paragraphs, and similar choices behind
one toolbar button so the top row stays tidy. You can trim what’s in that menu,
and you can add your own options when a stock control isn’t enough.

Editor Configs name controls by id (`heading2`, `paragraph`, `bold`, and so on).
For custom formatting, define a node or mark and then place its control on the toolbar or register it as a member of Formatting. The Editor Config chooses controls; the type’s PHP definition controls its frontend HTML.

## The Stock Formatting Dropdown

Create `config/vizy/article.json` with the following content. This example enables heading levels 1–3 and places them in the Formatting dropdown with Paragraph and Blockquote. If you prefer the control-panel builder, make the same choices in **Settings → Vizy → Editor Configs**:

```json
{
    "label": "Article",
    "capabilities": {
        "nodes": ["heading", "paragraph", "blockquote"],
        "marks": ["bold", "italic", "link"]
    },
    "headings": {
        "levels": [1, 2, 3]
    },
    "toolbar": [
        "dropdown:formatting",
        "bold",
        "italic",
        "link"
    ],
    "dropdowns": {
        "formatting": [
            "heading1",
            "heading2",
            "heading3",
            "paragraph",
            "blockquote"
        ]
    }
}
```

`toolbar` places the Formatting menu beside Bold, Italic, and Link.
`dropdowns.formatting` trims and reorders what that menu contains. Heading
levels must also be allowed under `headings.levels`. See
[Configuration](docs:get-started/configuration).

Select the **Article** config on a Vizy field and save it. Open an entry using that field, then open Formatting to check its options. Apply a heading to a paragraph and save the entry. Reopen it to confirm the choice remains. Keep both `headings.levels` and `dropdowns.formatting` in sync when changing which heading levels the menu offers.

## Adding Your Own Formatting

A custom mark can give selected text a consistent HTML element that your stylesheet styles. Follow [Creating a Custom Mark from Scratch](docs:guides/developers/creating-a-custom-mark-from-scratch) to register an Abbreviation mark, enable it, and verify its HTML before adapting the example to your own formatting.

Once the mark’s control is available, add its ID to `toolbar` and keep its capability enabled.

To show the control inside Formatting instead, add its ID to that dropdown’s members with the `registerToolbarDropdowns` event. The `dropdowns` key in an Editor Config only trims or reorders the members a dropdown is registered with, so an ID that only appears there is left out. Register this listener from your module or plugin’s `init()` method:

```php
use verbb\vizy\events\RegisterToolbarDropdownsEvent;
use verbb\vizy\services\Extensions;
use yii\base\Event;

Event::on(Extensions::class, Extensions::EVENT_REGISTER_TOOLBAR_DROPDOWNS, function(RegisterToolbarDropdownsEvent $event) {
    foreach ($event->dropdowns as $key => $dropdown) {
        if ($dropdown['name'] === 'formatting') {
            $event->dropdowns[$key]['members'][] = 'abbr';
        }
    }
});
```

Configs that don’t set `dropdowns.formatting` then include Abbreviation in the menu. In a config that does, such as `article.json` above, add `abbr` to that list too. [Custom Toolbar Dropdowns](docs:developers/custom-toolbar-dropdowns) shows how to register a separate menu.

For changes to the HTML of an existing node or mark, use the rendering hooks in [Events](docs:developers/events#rendering-events); changing the editor’s appearance alone does not define its frontend rendering.

See [Modifying the Toolbar Buttons](docs:guides/developers/modifying-the-toolbar-buttons) for control placement.
