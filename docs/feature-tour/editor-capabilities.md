# Editor Capabilities

An Editor Config separates what a Vizy document may contain from where its controls appear. **Capabilities** allow content such as headings, images, tables, and formatting marks. Adding a control to the toolbar or Bubble Menu enables the capability it requires, while a capability can remain allowed without a control so pasted and existing content is preserved.

Use the visual builder in **Settings → Vizy → Editor Configs** for normal configuration. The IDs on this page are useful when reviewing that setup or maintaining a JSON config under `config/vizy/`.

## Text Structure

Paragraphs and line breaks are always available in rich-text content. Other text structures must be enabled as capabilities before their controls can be placed.

| Feature | Capability ID | Control ID | Where It Appears |
| --- | --- | --- | --- |
| Paragraph | Always enabled | `paragraph` | Formatting dropdown |
| Heading | `heading` | `heading1`–`heading6` | Formatting dropdown; limited by configured heading levels |
| Quote | `blockquote` | `blockquote` | Formatting dropdown |
| Code block | `codeBlock` | `codeBlock` | Formatting dropdown; code is syntax-highlighted automatically |
| Bulleted list | `bulletList` | `bulletList` | Toolbar |
| Numbered list | `orderedList` | `orderedList` | Toolbar |
| Task list | `taskList` | `taskList` | Toolbar; each item has a check box |
| Details | `details` | `details` | Toolbar; inserts a summary with collapsible content |
| Horizontal rule | `horizontalRule` | `horizontalRule` | Toolbar |
| Line break | Always enabled | `hardBreak` | Toolbar |

The Formatting dropdown uses `dropdown:formatting`. Its standard roster contains Paragraph, the allowed heading levels, Quote, and Code Block. A config can trim or reorder that roster without changing which capabilities the document permits. These controls can’t be placed on the toolbar on their own, so Vizy leaves them out if a JSON config lists them under `toolbar`.

## Inline Formatting and Links

Inline capabilities apply formatting to selected text or insert an inline object at the caret. Formatting controls can appear in the toolbar or Bubble Menu; Emoji belongs on the toolbar.

| Feature | Capability and Control ID | Result |
| --- | --- | --- |
| Bold | `bold` | Strongly emphasised text |
| Italic | `italic` | Emphasised text |
| Underline | `underline` | Underlined text |
| Strikethrough | `strike` | Struck text |
| Subscript | `subscript` | Subscript text |
| Superscript | `superscript` | Superscript text |
| Inline code | `code` | Inline code text |
| Highlight | `highlight` | Highlighted text |
| Ruby text | `rubyText` | Pronunciation or annotation text displayed above the selected text |
| Emoji | `emoji` | A searchable emoji picker backed by TipTap's official dataset |
| Footnote | `footnoteReference` | A numbered reference paired with an editable definition |
| Link | `link` | A URL, email, telephone, SMS, Entry, Asset, or Category link |

`textStyle` enables four independently placeable toolbar controls backed by TipTap's official TextStyle extensions: **Font family**, **Font size**, **Text colour**, and **Line height**. The Text colour menu includes both text and highlight palettes. Add whichever controls the editor needs to its toolbar, using the IDs `fontFamily`, `fontSize`, `textColor`, and `lineHeight` in a JSON config.

`rubyText` opens an annotation dialog for the selected text. Use it for readings and short pronunciation guides; the rendered output uses semantic `<ruby>`, `<rb>`, and `<rt>` elements.

`footnoteReference` inserts a numbered reference at the caret and moves the cursor into its definition. Vizy keeps the reference and definition paired while you edit, renumbers notes from their order in the document, and gives copied notes new identities. Press **Command-Enter** on macOS or **Ctrl-Enter** on Windows and Linux while editing a definition to return to its reference.

The field’s **Link Dialog Fields** setting determines whether the Link dialog offers Link Text, New Window, Site, Title, and Classes. It applies wherever the Link control appears.

## Alignment

Alignment is an editor action rather than a separate content capability. Add `dropdown:alignment` to the toolbar, and use `dropdowns.alignment` to choose which of `alignLeft`, `alignCenter`, `alignRight`, and `alignJustify` its menu contains. These controls can’t be placed on the toolbar on their own. Alignment applies an attribute to the current paragraph or heading.

## Media and Embedded Content

| Feature | Capability and Control ID | Behaviour |
| --- | --- | --- |
| Image | `image` | Selects or uploads an image using the field’s Asset settings |
| Iframe | `iframe` | Inserts an iframe from a URL |
| Media embed | `mediaEmbed` | Inserts a YouTube or Vimeo player from a URL, with a safe link fallback for other providers |

Image controls follow the field’s upload location, allowed volumes, and available transforms. The transform chosen for an image only changes its preview in the editor. Vizy renders images with the field’s [Default Transform](docs:feature-tour/field-settings#asset-settings), or the original file when it has none. Iframe and media embed output is sanitised when rendered.

### Media Embeds

Enable the `mediaEmbed` capability and place its control in the toolbar to let editors paste a media URL. Vizy recognises the following URL formats:

| Provider | Supported URL Formats |
| --- | --- |
| YouTube | `youtube.com/watch?v=…`, `youtu.be/…`, `youtube.com/shorts/…`, and `youtube.com/embed/…` |
| Vimeo | `vimeo.com/…` and `vimeo.com/video/…` |

The scheme is optional when an editor enters the URL. Vizy normalises supported URLs to HTTPS, stores the source URL, and rebuilds the player from that URL for both the control-panel preview and frontend rendering. It does not fetch third-party oEmbed data during authoring.

Twitter/X and other providers are not converted into players. The editor shows an inert card containing the URL, and frontend rendering produces an encoded link. If stored content includes an oEmbed HTML payload, Vizy purifies it and permits iframe sources from YouTube and Vimeo only; scripts, event handlers, and other iframe hosts are removed.

Media Embed output does not use a Twig template. A module or plugin can wrap or replace its frontend HTML with the [`modifyRenderedNode` event](docs:developers/events#customising-media-embed-output). This changes rendered output, including GraphQL `renderedHtml`, but does not add a provider to the control-panel preview. A provider that needs its own authoring experience should be implemented as a [custom node](docs:guides/developers/creating-a-custom-node-from-scratch).

## Tables

Enable the `table` capability and place `dropdown:table` to insert and edit tables. Its standard menu includes inserting or deleting a table, adding or deleting rows and columns, merging or splitting cells, and toggling header rows, columns, or cells. These commands only appear when the Table capability is available, and editing commands become relevant when the cursor is inside a table.

Use `dropdowns.table` in a JSON config to trim or reorder the menu with these control IDs:

| Control ID | Command |
| --- | --- |
| `table` | Insert a table |
| `tableDelete` | Delete the table |
| `tableAddColumnBefore`, `tableAddColumnAfter` | Add a column before or after the current one |
| `tableDeleteColumn` | Delete the current column |
| `tableAddRowBefore`, `tableAddRowAfter` | Add a row before or after the current one |
| `tableDeleteRow` | Delete the current row |
| `tableMergeCells`, `tableSplitCell` | Merge the selected cells, or split a merged cell |
| `tableToggleHeaderColumn`, `tableToggleHeaderRow`, `tableToggleHeaderCell` | Turn a column, row, or cell into a header, or back again |

## Layouts

Enable and place `layout` to let editors arrange content in columns. The control opens the configured presets and wraps the selected content in a layout. Each preset uses a 12-column grid and can store when its columns should stack. The default stacking value is `small`; the site’s stylesheet decides which breakpoint that value represents.

Layouts describe content structure rather than frontend styling. Rendered layouts use a `.vizy-layout` wrapper and `.vizy-column` children; [Styling Layouts](docs:template-guides/styling-layouts) provides a complete CSS example.

## Vizy Blocks and Insertion Controls

`addBlock` opens the field’s configured Block Types from the toolbar. It is an editor action rather than a document capability because the Vizy block schema is governed by the field’s Editor Mode and Block Configuration.

The toolbar control is independent of `gutterInsert` and `slashInsert`. A config can provide any combination of the toolbar button, gutter `+`, and `/` menu. All enabled insertion surfaces use the same field-specific Block Type choices.

## History and Cleanup

`undo`, `redo`, and `clearFormatting` are editor actions that do not require capabilities. `separator` adds a visual divider between toolbar controls and can be used more than once.

## Editor Experience

The **Editor Experience** section controls interface and typing behaviour that does not change what the document may contain. These settings are separate from **Content Schema** and are not included in its content-type count.

| Setting | Configuration ID | Behaviour |
| --- | --- | --- |
| Show Character Count | `characterCount` | Shows live character and word totals below the editor. An optional character limit prevents further input once the limit is reached. |
| Show Placeholder | `placeholder` | Shows configurable prompt text while the editor is empty. |
| Smart Typography | `typography` | Converts common typed patterns such as straight quotes, three dots, and double hyphens into typographic characters. |

Find and Replace is configured as a toolbar control rather than an Editor Experience switch. Add `findAndReplace` to the toolbar to enable its extension and give authors access to searching, match navigation, and replacing one or all matches.

Behaviour-only extensions registered by plugins or modules appear under **Additional Behaviours**. Extensions that provide a toolbar or Bubble Menu control are enabled when that control is added instead of being listed twice.

List Keymap is loaded automatically when an Editor Config permits lists. It provides the expected Backspace and Delete behaviour around list-item boundaries, so it is not a separate setting.

Find and Replace works within the Vizy editor whose toolbar opened it. Its options include case-sensitive, whole-word, and regular-expression matching, and its temporary match highlights are cleared when the dialog closes.

Plugins and modules can register more nodes, marks, extensions, controls, and dropdowns. [Custom Extensions](docs:developers/custom-extensions) describes that registration contract and shows how to add an official TipTap extension.
