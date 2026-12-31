# Changelog

## Unreleased

### Fixed
- Fixed waiting Vizy jobs stopping the rest of Craft’s queue while Vizy is disabled. Those jobs now fail instead, and can be retried from the queue manager once Vizy is enabled again.
- Fixed code that’s deprecated in PHP 8.4 and later.

## 4.4.0 - 2026-12-28

### Changed

- Updated Plugin Kit to 2.6.2, Tiptap to 3.35.3 and the frontend build toolchain to Vite 8.4.6.

### Fixed
- Fixed list items being output with a paragraph inside them, such as `<li><p>Text</p></li>`, which Vizy 3 output as `<li>Text</li>`. Items with an aligned paragraph, or with other content such as a second paragraph or an image, keep their `<p>` tags. Stored content doesn’t change. Check any CSS that targets `li p`, and any paragraph template or event you rely on inside lists. ([#153](https://github.com/verbb/vizy/issues/153))
- Fixed “The Vizy content version belongs to another owner” when saving an existing element as a new one from its edit form, such as with “Save as a new event” in Solspace Calendar. The new element gets its own copy of any Matrix rows in blocks.
- Fixed blocks being left out when saving straight after pasting them, before their fields had loaded. A block that was cut and pasted was lost from the entry. Saving now waits up to 10 seconds for the block, and is cancelled if the field’s block limits stop it being pasted.

## 4.3.0 - 2026-12-19

### Changed
- Vizy no longer outputs a `style` attribute saved on its own nodes and marks. Content upgraded from Vizy 3 with a custom button that set `style` loses that styling on the front end, so use a class, a node or mark template, or the `modifyTag` event instead. Text styles, layouts and custom extensions aren’t affected.
- Vizy no longer outputs a `srcset` attribute saved on an image. One added by a node template or the `modifyTag` event still works.
- Improved the error when a Matrix row in a block can’t be saved because its Assets field uses `owner` in its upload location. It now suggests `rootOwner`, since a row’s owner in a block isn’t the top-level element. See [Matrix in Vizy Blocks](https://verbb.io/craft-plugins/vizy/docs/v4/developers/matrix-in-vizy-blocks#set-upload-locations-for-rows).
- Improved the performance of saving, publishing, duplicating and deleting entries with Matrix fields in blocks on sites with a lot of content. Vizy now searches stored content for other content that still uses a block’s Matrix rows a fixed number of times for each save, publish or delete, rather than once for each block.
- Improved the performance of GraphQL queries for long documents with many footnotes. A footnote’s `number` and `definition` no longer search the whole document for each footnote, and each node’s `html` no longer numbers the document’s footnotes again.

### Fixed
- Fixed Checkboxes and Multi-select fields inside blocks saving only the last selected option. The same problem affected fields that hold several values inside Matrix rows in a block, such as Entries and Assets fields, which lost all but the last value when anything in the row was edited.
- Fixed the order of Table field rows inside blocks not being saved.
- Fixed reverting to a revision, or publishing a draft, restoring the wrong Matrix rows in a block that had since been removed from the entry. The block came back with the rows it had when it was removed.
- Fixed an error when saving a block whose Matrix rows have an Assets field with `rootOwner` in its upload location, such as `{rootOwner.slug}`. Files restricted to a location are now only moved there once a draft is published, like other Matrix fields.
- Fixed an error when autosaving after switching an entry’s type, when the entry had a block with a Matrix field. Later edits then failed to save with “This content changed elsewhere”.
- Fixed Live Preview failing to save Vizy changes with “This Vizy content changed after it was opened” when the entry already had unsaved changes. The first autosave in Live Preview worked, but the next one was rejected, such as reordering blocks after adding one.
- Fixed fields upgraded from Vizy 3 failing to save with “New or changed node … is not enabled by Editor Config” when they contained an image that doesn’t match an asset, or other unsupported content that Vizy keeps unchanged.
- Fixed HTML imports losing the second and later readings of a ruby element that contains several, such as `<ruby>東<rt>とう</rt>京<rt>きょう</rt></ruby>`. Neighbouring characters with the same reading are still combined under one reading, which the import now reports.
- Fixed Craft’s search still matching a Vizy field’s replaced content, and not its restored content, after restoring the field with `vizy/recovery/restore`.
- Fixed restoring a Vizy field that had been cleared not keeping a recovery record of its empty state, so the restore couldn’t be undone.
- Fixed HTML imports splitting a link or other formatting that contains a line break in two.
- Fixed an Editor Config with the ID `new` opening the New Editor Config form instead of its settings.
- Fixed the first edit to a Matrix row in a block losing the values of fields the author can’t see or edit, or failing to save, when the row was inside another row’s Vizy field or Matrix field.
- Fixed entries failing to save in sections with versioning, create drafts or duplicate with “Matrix content for block … could not be resolved”, when a Matrix row in a block had its own Matrix field and an entry in it had a Vizy field with another Matrix block.
- Fixed disabled entries being lost from a Matrix field inside a Matrix row in a block when creating a draft, publishing, duplicating or restoring a revision.
- Fixed publishing a draft or duplicating an entry on multi-site installs replacing the translated content of entries in a Matrix field inside a Matrix row in a block with one site’s content.
- Fixed “Delete permanently” on an entry, and other hard deletes, leaving the Matrix rows in blocks of its drafts and revisions behind, where they still matched queries such as `relatedTo`.
- Fixed Matrix rows in blocks being left behind when Craft purges an entry from the trash, or when a block’s owner is otherwise removed without Vizy knowing. Craft’s garbage collection now permanently deletes Matrix rows in blocks whose entry or other owner no longer exists, including rows left behind by earlier versions. Rows that other content still refers to are kept. It starts the first time garbage collection runs after updating, which can be any request, and deletes up to 500 blocks’ rows at a time in a queue job, or directly when you run `php craft gc`. Back up your database before updating, because these rows can’t be restored once they’re deleted.
- Fixed images, asset links and Assets fields in blocks losing their asset when Craft merges two elements, such as when you move an asset into a folder that has a file with the same name and choose “Replace it”. A queue job now points Vizy content on every site, draft and revision at the element that remains, including links and relation fields in blocks that target merged entries, and content not yet saved since upgrading from Vizy 3. Content affected by a merge before this update isn’t repaired.
- Fixed images on another website being replaced by a local asset with the same file name in content upgraded from Vizy 3. An image URL now only matches an asset on the site’s own domains, its filesystems’ domains or a common CDN, or when the whole path is the same. Other images are kept as unsupported content with their original URL.
- Fixed content upgraded from Vizy 3 failing to load when it contained a block whose type or field was removed before the upgrade, or two blocks with the same ID. Blocks of a removed type are kept as unsupported content, values for removed fields are kept without being shown, and a repeated block gets its own ID. A repeated block that shares Matrix rows with the first is also kept as unsupported content.
- Fixed two low-severity content injection vulnerabilities.

### Security

- Updated the regular expression library used by Find and Replace to address a high-severity denial-of-service advisory. ([GHSA-gg6h-894w-4m9c](https://github.com/advisories/GHSA-gg6h-894w-4m9c))

## 4.2.0 - 2026-12-02

### Added
- Added support for Craft’s MCP server on Craft 5.12.1 or later. AI clients can read a Vizy field’s text, links and block field values, and save changes to it with Craft’s `elements_update` tool. See [MCP](https://verbb.io/craft-plugins/vizy/docs/v4/integrations/mcp).
- Added `_<handle>` GraphQL fields for Block Type fields whose handle is also a Vizy field name, such as `text` or `type`, which could return the wrong value. These fields log a deprecation warning, and new Block Type fields, including those saved through `BlockTypes::saveBlockType()`, can no longer use these handles.

### Changed
- Blocks whose Block Type template doesn’t exist are now skipped with a logged warning, as in Vizy 3, instead of the page failing to render. Templates passed to `render()` in the `blockTemplates` option must still exist.
- Improved rendering performance for content upgraded from Vizy 3 that links to the same entry, asset or category several times.
- The From Vizy review now compares the copy with what a CKEditor or Redactor field keeps after its HTML Purifier config, and lists content the field removes, such as unsupported embeds, details, task lists, layout columns, ruby text and footnote markup. Strict copies of that content now need `--allowLossy`, including content migrations generated before this release, which need regenerating with `--allowLossy` or `$strict = false`.
- The From Vizy review now notes when a copy to CKEditor or Redactor keeps links to entries, assets or categories as their current URLs, because the destination field doesn’t store them as references, so they won’t update if those URLs change.
- Improved the performance of the Vizy 3 upgrade on large sites. The snapshot it takes before upgrading now loads only the elements that use the upgraded fields.
- A Vizy field cleared of all content is now stored as empty, so `:empty:`, `:notempty:` and the “is empty” and “has a value” filters match it, as they do for Craft’s own fields. Fields cleared before this release need their entries resaved to match.
- Cleared Number, Money and Range fields inside blocks now stay empty, as they do on an entry, instead of showing their Default Value on the front end, in GraphQL and in the control panel. Templates that relied on the default appearing for one of these cleared fields will now get an empty value. Other field types are unchanged.
- Improved the performance of saving and autosaving Vizy content with images and blocks that have Assets fields, which looked up each asset several times per site.
- Improved the performance of the control panel and HTML imports on sites with many Block Types. Each Vizy editor no longer looks up every Block Type icon again when its editor settings are already loaded.
- Vizy no longer keeps content recovery records for drafts that Craft deletes after applying them, or for revisions it prunes, which can’t be restored. Updating removes existing automatic recovery records whose entry has been permanently deleted, including discarded drafts, and `vizy/recovery/prune` now removes them too. Records captured when an entry or draft is deleted are kept.
- Improved the performance of opening, saving and autosaving entries with Matrix fields inside Vizy blocks on large sites. Updating adds an index on element UIDs to the database, which on PostgreSQL briefly blocks writes to elements until the update finishes.

### Deprecated
- Deprecated `renderHtml()` and `renderNode()` on nodes from a Vizy field’s `all()` and `query()`. Use `render()` with node and mark templates instead.

### Fixed
- Fixed pages failing to render with a “Directory … not writable” warning on hosts where the `vendor` folder isn’t writable, when content had links or images. ([#397](https://github.com/verbb/vizy/issues/397))
- Fixed a low-severity content authorization vulnerability.
- Fixed JSON fields inside blocks changing a value that’s a JSON string, such as "1.10" saving as 1.1, or failing to save it with “must be valid JSON”. JSON text written to a JSON field in a block over PHP, MCP or Feed Me is now stored as written rather than decoded a second time.
- Fixed text such as `:smile:` or `Size:m:Blue` in Plain Text fields inside blocks being turned into emoji when saved. Block field values now store this text with its colons escaped, as Craft does.
- Fixed Date fields with Show Time Zone inside blocks losing their time zone when saved, including when saved over MCP. These values are now stored in the block’s field values as a date and time zone, as Craft stores them.
- Fixed a low-severity information disclosure vulnerability.
- Fixed GraphQL `url` and `element` values for links in multi-site content pointing to the linked element on the request’s site instead of the entry’s own site, or returning `null` when it wasn’t live there. Vizy fields on users and addresses, which are stored on the primary site, now resolve links there, as Twig does.
- Fixed GraphQL queries running a database query for every link and image in Vizy content, instead of once for each linked element.
- Fixed links and formatting being split around emoji and line breaks on the front end, and links made of only an emoji not rendering. A link that spans an emoji or a line break now renders as one link, as it shows in the editor. GraphQL `html` for these nodes now includes the link or formatting tags.
- Fixed SMS links not rendering on the front end or in GraphQL, including SMS links upgraded from Vizy 3. HTML imports and To Vizy conversions now keep SMS links instead of dropping them.
- Fixed unlisted Vimeo videos in Media Embeds not playing, because their private link hash was dropped. YouTube embeds now also keep their start time and playlist.
- Fixed entry revisions, and entries viewed by users who can’t edit them, failing to load in the control panel when a block’s Block Type template didn’t exist.
- Fixed copies from Vizy to Plain Text running table cells together and splicing each footnote into its sentence. Table cells are now separated with “|”, and footnotes are numbered and listed at the end.
- Fixed copies from Vizy to CKEditor or Redactor storing Craft’s temporary image transform URL for images using a transform, which stopped working once the transform index was cleared. Copies now generate the transform and store its final URL.
- Fixed To Vizy conversions always failing with “The planned field placements have changed” when the CKEditor or Redactor field was also used in a Block Type.
- Fixed content upgraded from Vizy 3 failing to load when an iframe’s URL started with “//”, had spaces around it, had no “https://” or was missing. Iframes with a URL that isn’t http or https are kept as unsupported content and no longer render.
- Fixed `vizy/content/fix-vizy-block-field-uids` not finding Blocks in content upgraded from Vizy 3, so it couldn’t repair values keyed by an old field UID. The command now reports values it skips, and never overwrites a value the Block already has.
- Fixed Vizy 3 editor configs with a “formatting” button but no “formatting” options losing the Formatting dropdown after the upgrade. The dropdown now shows Vizy 3’s default options, in the button’s position in the toolbar.
- Fixed Vizy 3 templates that render each node with `node.renderHtml()` from `all()` or `query()` showing nothing for those nodes, or failing in devMode.
- Fixed editing content upgraded from Vizy 3 removing image transforms, classes and data attributes added by Vizy 3 custom formatting, and table column widths, which changed how the content looked on the front end.
- Fixed entries failing to save with “A new or changed Vizy link references an element that is unavailable for this field or user” on multi-site installs, when a Vizy field linked to an entry in a section that isn’t enabled for every site. New `#entry:` links fixed to a site the entry isn’t in are now refused in the site being saved.
- Fixed entries failing to save with “A new or changed Vizy link references an element that is unavailable for this field or user” after adding a line break, footnote or emoji inside a link to an element the author can’t select, such as a deleted entry.
- Fixed copying or cutting and pasting text in a Vizy field losing links to entries, assets and categories, images, and the “Open in new window” setting on links. Pasted content now follows the field’s Editor Config, as pasted HTML does.
- Fixed footnotes that start with a quote, list, heading or code block becoming uneditable and rendering invalid HTML once saved. Content already affected becomes editable again.
- Fixed CKEditor and Redactor conversions and Feed Me imports turning lists into uneditable content when a list item started with a heading, code block, quote or nested list.
- Fixed headings at a level removed from a field’s Editor Config showing at a different level in the control panel, and edits to them failing to save.
- Fixed links to entries, assets and categories in CKEditor and Redactor content breaking when converting the field to Vizy or importing its HTML, such as with Feed Me. Links to other elements, such as Commerce products, are now kept as written so later support for them applies to imported content. GraphQL and MCP raw link attributes now show these reference tags as written.
- Fixed the space between two formatted words or links in list items, table cells, quotes and other blocks going missing when converting rich text fields to Vizy or importing HTML, such as “Phone: 123” becoming “Phone:123”.
- Fixed content after an unmatched closing tag, such as a stray `</div>`, being dropped when converting rich text fields to Vizy or importing HTML.
- Fixed the HTML importer removing images inside paragraphs, links and headings when an asset resolver mapped them to an asset. They’re now placed before or after the surrounding text.
- Fixed Feed Me imports clearing Vizy fields when a feed value was empty or missing and Set Empty Values was off. Feeds that relied on this to clear Vizy fields now need Set Empty Values turned on.
- Fixed a save on one site raising a false “This content changed elsewhere” conflict for an editor working on another site, when the Vizy field is translated for each site. Blocks with Matrix rows can still report a conflict from another site’s save.
- Fixed queue jobs, imports and console commands that save an entry more than once failing with “is not available for this entry or user” or “is not enabled by Editor Config” for blocks or content an earlier save had kept.
- Fixed Matrix entries duplicated or pasted inside a block losing the values of fields the author can’t see or edit, which Craft’s own Duplicate keeps.
- Fixed files uploaded into an Assets field in a block staying in the uploader’s temporary uploads, and not showing on the front end, when another user applied the draft they were uploaded in.
- Fixed applying a draft failing with “Matrix content for block … could not be resolved” after it was published, when the live entry had changed since the draft was made and a block had a Matrix field. Craft’s after-apply steps now run and the published entry’s uploads are finalised.
- Fixed a Vizy 4 Editor Config file in `config/vizy/` with an unknown icon or an unavailable extension loading with its icons, insertion settings and extensions reset and no warning. Only the invalid icon or extension is now left out, and a warning names the file and the problem.
- Fixed `craft up` and `project-config/apply` failing with a duplicate entry error when a deploy moved a Block Type handle from one Block Type to another, or swapped two Block Types’ handles. The update makes the Block Type handle index non-unique. Handles are still checked for uniqueness when Block Types are saved and deployed.
- Fixed the Block Type preview image picker offering images whose names have spaces or other characters, which showed a broken thumbnail and were cleared, along with any previous image, when the Block Type was saved. These images are no longer offered, a name that can’t be used shows a validation error, and images with upper-case extensions such as `.PNG` are now offered.
- Fixed the control panel using CPU continuously, and logging a ResizeObserver error every frame, after opening a slideout or Live Preview on a page with a Vizy field.
- Fixed adding and duplicating Blocks, and Block fields shown by a condition, failing in a control panel served over plain HTTP, such as a local `http://*.test` site. Adding layouts, pasting Word footnotes and adding Block groups in field settings failed there too.
- Fixed Save and add another on entries with a Vizy field showing “Changes could not be saved” after the entry had saved, and creating empty drafts. Saving these entries also shows Craft’s “Entry saved.” notice again and refreshes other tabs open on the entry.
- Fixed Vizy recording a content recovery record for every site each time a multi-site entry was saved, which slowed saves and left fewer whole earlier versions to restore.
- Fixed Vizy field settings loading slowly, and failing to save under PHP’s default `max_input_vars`, on sites with many Block Types. Availability conditions are now only included for the Block Types the field uses, and load when you open them for a newly added one.

## 4.1.1 - 2026-11-30

### Fixed
- Fixed a medium-severity cross-site request forgery vulnerability.

## 4.1.0 - 2026-11-29

### Fixed
- Fixed new entries not copying the content of translatable Vizy fields to their other sites like Vizy 3 did, which also stopped entries from being created when the field was required.
- Fixed every editor config failing to load, breaking all Vizy fields and the Editor Configs settings, when an editor config’s icon override pointed to a custom icon that had since been removed, or to a toolbar control from a plugin that’s no longer installed. The control now uses its default icon.
- Fixed pages failing to render with “Invalid transform handle” when content upgraded from Vizy 3 has an image using an image transform that has since been renamed or deleted. These images now use the field’s default transform or the original image.
- Fixed entries failing to restore from the trash when a Vizy block with a Matrix field had searchable fields, including when the Matrix field itself is searchable.
- Fixed field and tab conditions using entry or element rules not applying to blocks inside a nested Vizy field when saving, which let conditionally shown required fields be left blank.
- Fixed Vizy 3 upgrades failing on environments with `allowAdminChanges` disabled when a field used a custom editor config, even though the upgrade had already created that config in the project config files being deployed.
- Fixed the Vizy 3 upgrade, including `vizy/migrations/upgrade-from-v3` and `upgrade-analyze`, treating Vizy 4 fields without Block Types as Vizy 3 fields, which reset their Editor Config and switched Blocks fields to Combined when the upgrade was applied.
- Fixed the Vizy 3 upgrade missing the Block Types of Vizy fields inside Matrix blocks when upgrading directly from Craft 4.
- Fixed Vizy 3 editor configs losing their Line Break and Clear Format buttons after upgrading, and Table menus showing only Insert table or every table operation instead of the configured ones. These Vizy 3 IDs are now also reported as deprecated.
- Fixed plans saved from `vizy/migrations/upgrade-analyze` or `upgrade-from-v3 --dry-run` always failing `upgrade-dry-run` and `upgrade-apply` with a plan hash error.
- Fixed wrapper tags added through the `modifyTag` event closing in the wrong order, such as `<div><p>…</div></p>` for the documented paragraph wrapper example. Check any listener that returned different tags for closing tags to work around this.
- Fixed attributes added to a Table node, such as a class from the `modifyTag` event or a stored `class` or `id`, also being added to its `<tbody>`. ([#355](https://github.com/verbb/vizy/issues/355))
- Fixed `getBlockSummaries()->getSummary()` and `getSummaries()` throwing an error for blocks with an asset selected in an Assets field.
- Fixed entries with a Vizy field inside a Matrix row in a Vizy block failing to save, autosave, create drafts or duplicate when that Vizy field held a block with its own Matrix field.
- Fixed creating, publishing or duplicating a draft on multi-site installs replacing the translated content of Matrix rows in Vizy blocks with one site’s content.
- Fixed Matrix fields in Vizy blocks losing the values of fields an author can’t see or edit when the author edited their entries in a draft, or created a draft.
- Fixed duplicating, copying or cutting a Vizy block with a Matrix field leaving the copy’s Matrix field empty, and cutting and pasting such a block deleting its Matrix entries. A block whose Matrix entries can’t be copied safely now shows a message instead.
- Fixed pasting entries into a Matrix field inside a Vizy block saving them straight to the live entry, where they stayed after discarding changes. Pasted entries are now saved with the entry, and can also be pasted into blocks that haven’t been saved yet.
- Fixed content saved by console commands, queue jobs or imports losing the values of fields with editability or visibility conditions on Matrix entries in Vizy blocks, on Craft 5.12 or later.
- Fixed a medium-severity content authorization vulnerability.
- Fixed a low-severity content authorization vulnerability.

## 4.0.7 - 2026-11-24

### Added
- Added an empty state to the Block Types settings page, which explains what Block Types are for and offers a “New Block Type” button before any exist.

### Changed
- Warnings logged while converting Vizy 3 content, such as an image that doesn’t match an asset, now name the field, element and site they came from.
- The Vizy Support utility’s diagnostics now explain Vizy 3 images that couldn’t be matched to an asset, instead of suggesting a plugin or module is missing.
- Empty and error state headings in the block picker and the migration wizards now use sentence case without a full stop.

## 4.0.6 - 2026-11-21

### Fixed
- Fixed an “Invalid field handle” error when saving or updating search indexes for entries with searchable Matrix fields inside Vizy blocks, and that Matrix content not being indexed for search. ([#395](https://github.com/verbb/vizy/issues/395))
- Fixed formatted links rendering with the link as the innermost tag (such as `<strong><a>`) and splitting into several `<a>` tags when only part of their text was formatted. Marks now nest in their stored order and neighbouring text shares one tag, matching the editor and Vizy 3. Check any site CSS written against the 4.0 nesting.

## 4.0.5 - 2026-11-17

### Fixed
- Fixed entries failing to save with “A new or changed Vizy link references an element that is unavailable for this field or user.” after formatting part of an existing link’s text, when the link pointed to an element the author couldn’t select, such as a deleted asset in a Vizy 3 link.
- Fixed drafts showing “Files will finish uploading when you publish this draft.” when a block’s Assets field only held existing assets that wouldn’t be moved. ([#394](https://github.com/verbb/vizy/issues/394))

## 4.0.4 - 2026-11-14

### Fixed
- Fixed Block Types upgraded from Vizy 3 returning a 404 when edited from the Block Types settings page. ([#392](https://github.com/verbb/vizy/issues/392))
- Fixed Vizy 3 content failing to load with “could not resolve an Asset UID” when an image was pasted into the editor as a plain asset or CDN URL rather than selected from Assets.
- Fixed Vizy 3 content failing to load when an image doesn’t match any Asset. The image is now kept as unsupported content, so it shows as a placeholder in the editor and isn’t lost when the entry is saved.
- Fixed the block picker listing Block groups alphabetically instead of in the order set in the field’s settings. ([#391](https://github.com/verbb/vizy/issues/391))
- Fixed field instructions inside blocks using a line height too tight for Markdown, causing inline code to overlap neighbouring lines. ([#393](https://github.com/verbb/vizy/issues/393))

## 4.0.3 - 2026-11-10

### Fixed
- Fixed Vizy 3 editor config conversion disabling built-in content types, formatting, and heading levels when their toolbar controls were absent, leaving existing content unsupported in the editor.
- Fixed Vizy 3 content failing to load with “Malformed legacy node” when it contained null child nodes or child nodes without a type, which Vizy 3 skipped. Skipped nodes are now logged, and table cells, lists and blockquotes left empty remain editable.
- Fixed Vizy 3 content conversion retaining empty text nodes, rejecting sparse child lists, and wrapping nested lists inside paragraphs.
- Fixed Vizy 3 link conversion losing titles and classes, and legacy Craft reference links with URL suffixes or brace syntax failing to resolve.
- Fixed Vizy 3 image conversion rejecting encoded or brace-style asset references and losing transforms stored in reference suffixes.

## 4.0.2 - 2026-11-05

### Added
- Added a Vizy Support utility that creates a support report in a guided flow. Press Start, go to the page with the problem, make it happen, then press Done to review a plain-language summary and copy or download the report. Nothing is sent automatically, and content can be left out before sharing.
- Added a “Vizy Support” user permission for the new utility.

### Fixed
- Fixed autosave failing with “The Vizy content version belongs to another owner” on entries with a Vizy field inside a Matrix row in a Vizy block, which left edits unsaved until the entry was saved.
- Fixed deprecation warnings when loading Vizy 3 field settings during upgrades.
- Fixed converted Vizy 3 editor configs omitting text styles, leaving existing span-formatted text unsupported in the editor.
- Fixed previously upgraded, unchanged editor configs missing text styles by restoring support automatically during updates.

## 4.0.1 - 2026-11-01

### Fixed
- Fixed editor JavaScript loading twice when Craft’s `buildId` setting is configured.
- Fixed the Emoji picker exposing duplicate dialogs to assistive technology.
- Fixed Vizy 3 upgrades failing when fields selected JSON editor config files, including when retrying a failed upgrade.
- Fixed Vizy 3 upgrades failing when a Block Type reused the same Craft field with different placement handles.
- Fixed upgrades losing editor configs named `Default.json` or using uppercase letters, spaces, dots, numeric names, or `standard.json`.
- Fixed migrated images disappearing on sites added after the asset was created, and preserved explicit image site references.
- Fixed content conversion failing when Craft created revisions referencing legacy Matrix anchors.
- Fixed the rich-text field migration wizards creating a database backup when “Create a database backup” was unchecked.

## 4.0.0 - 2026-10-28

> {warning} Before upgrading to Vizy 4, review the [Upgrading from v3](https://verbb.io/craft-plugins/vizy/docs/v4/get-started/upgrading-from-v3) guide for breaking changes and required migration steps.

### Added
- Added named Editor Configs, managed in the control panel or as JSON files in `config/vizy/`, with visual builders for content capabilities, toolbars, dropdowns, Bubble Menus, and insertion controls. ([#183](https://github.com/verbb/vizy/issues/183))
- Added shared Project Config-backed Block Types with reusable Craft field layouts, icons, colours, preview images, summaries, grouping, and per-field availability. ([#60](https://github.com/verbb/vizy/issues/60), [#222](https://github.com/verbb/vizy/issues/222), [#261](https://github.com/verbb/vizy/issues/261), [#271](https://github.com/verbb/vizy/issues/271))
- Added toolbar, gutter, and slash insertion for Blocks, with configurable list and grid pickers, a default display, and optional search. ([#296](https://github.com/verbb/vizy/issues/296), [#330](https://github.com/verbb/vizy/issues/330), [#360](https://github.com/verbb/vizy/issues/360), [#341](https://github.com/verbb/vizy/issues/341))
- Added responsive Layout and Column nodes with configurable presets, wrapping, resizing, reordering, and GraphQL support. ([#72](https://github.com/verbb/vizy/issues/72))
- Added Hosted Vizy Editors with independent Editor Configs and support for up to five levels of nested Vizy fields on Block Type layouts. ([#45](https://github.com/verbb/vizy/issues/45), [#125](https://github.com/verbb/vizy/issues/125))
- Added native footnotes with editable definitions, automatic numbering, keyboard navigation, accessible frontend HTML, GraphQL support, and migration from Verbb Footnotes markup. ([#303](https://github.com/verbb/vizy/issues/303))
- Added native Emoji, Find and Replace, Ruby text, task lists, collapsible details, and syntax highlighting for code blocks. ([#204](https://github.com/verbb/vizy/discussions/204))
- Added Font family, Font size, Text colour, highlight colour, and Line height controls. ([#201](https://github.com/verbb/vizy/discussions/201))
- Added Character Count, Placeholder, and Typography behaviour extensions, plus automatic list-boundary keyboard handling. ([#204](https://github.com/verbb/vizy/discussions/204))
- Added Craft Entry and current-user conditions for field-local Block Type availability, plus Entry-aware field and tab conditions inside Blocks. ([#178](https://github.com/verbb/vizy/issues/178))
- Added native Craft element-card previews and automatic collapsed Block summaries from nested Vizy content. ([#332](https://github.com/verbb/vizy/issues/332), [#140](https://github.com/verbb/vizy/issues/140))
- Added a visual icon designer for Editor Config toolbar, dropdown, and Bubble Menu controls. ([#342](https://github.com/verbb/vizy/issues/342))
- Added control-panel wizards and console commands for converting between Vizy and CKEditor, Redactor, or Plain Text fields, with conversion previews, recovery data, and generated deployment migrations. See [Migrating Rich-Text Fields](https://verbb.io/craft-plugins/vizy/docs/v4/user-guides/migrating-rich-text-fields). ([#288](https://github.com/verbb/vizy/issues/288))
- Added content recovery records and commands to restore saved documents and their nested Matrix content across sites. See [Content Recovery](https://verbb.io/craft-plugins/vizy/docs/v4/developers/content-recovery).
- Added concurrent-edit conflict handling that preserves unsaved changes and offers saved-version review and an unsaved-content download.
- Added a structural GraphQL API for documents, nodes, marks, layouts, Blocks, and generated Block Type fields, with filtering, ordering, limits, rendered HTML, and raw data access. ([#52](https://github.com/verbb/vizy/issues/52), [#124](https://github.com/verbb/vizy/issues/124), [#129](https://github.com/verbb/vizy/issues/129))
- Added PHP and JavaScript extension APIs for registering TipTap nodes, marks, behaviour modules, toolbar controls, dropdowns, and rendering behaviour. ([#93](https://github.com/verbb/vizy/issues/93), [#137](https://github.com/verbb/vizy/issues/137))
- Added `EditorManifests::EVENT_MODIFY_EDITOR_CONFIG` for field-scoped runtime configuration changes.
- Added custom boolean Link attributes that modules can register in the Link dialog, with optional `rel`, `class`, or `data-*` output mappings. ([#257](https://github.com/verbb/vizy/issues/257))
- Added Twig template partials for built-in and custom node and mark types, configured by convention or per render. ([#29](https://github.com/verbb/vizy/issues/29), [#212](https://github.com/verbb/vizy/issues/212), [#291](https://github.com/verbb/vizy/issues/291), [#298](https://github.com/verbb/vizy/issues/298))
- Added `block.owner` to Block Type templates for access to the Craft element containing the Vizy field. ([#285](https://github.com/verbb/vizy/issues/285))
- Added a raw content API for inspecting and migrating embedded field values, with placement identities, explicit changes, dry runs, and caller-owned transactions. ([#313](https://github.com/verbb/vizy/issues/313), [#371](https://github.com/verbb/vizy/issues/371))
- Added an HTML importer API that respects the field’s content schema, reports conversion losses, and supports strict conversion, asset resolution, and custom nodes and marks. ([#142](https://github.com/verbb/vizy/issues/142))
- Added Feed Me support for canonical Vizy documents and mappings from HTML elements to custom Blocks, including nested field values and matching or creating assets from image attributes. ([#251](https://github.com/verbb/vizy/issues/251))

### Changed
- Vizy now requires Craft CMS 5.9 or later.
- Rebuilt the editor on TipTap 3 and Plugin Kit, with accessible toolbar controls and Bubble Menus. Integrations that mounted Vue components or targeted the legacy editor DOM must migrate to the Extensions APIs.
- Vizy field values are now immutable `VizyDocument` objects backed by versioned canonical JSON. Render fields explicitly with `render()`; use `query()`, `all()`, `blocks()`, `content()`, or `traverse()` for structured access.
- Block definitions are now global Block Types referenced by UID instead of field-owned definitions. Craft’s plugin migrations convert existing field configuration and content through a resumable, verified upgrade.
- Block Type templates now receive field values through the `block` variable.
- The GraphQL contract now uses structural `VizyDocument`, `Vizy*` node and mark types, and UID-qualified generated Block types. Existing Vizy 3 fragments and JSON-encoded `where` arguments must be updated.
- Editor integrations now use named Editor Configs and the Extensions registry instead of per-field inline configuration or Vizy 3 plugin registration hooks.
- Matrix fields inside Vizy now use Inline Blocks so edits follow the containing entry’s save and draft workflow. Other Matrix display modes retain their configured appearance outside Vizy.
- Asset uploads and nested field values are finalised with the owning element save, with recoverable status for deferred or failed uploads.
- Improved Word and Google Docs pasting to preserve supported formatting, lists, tables, and footnotes according to the field’s Editor Config, with warnings when content or formatting cannot be retained. ([#134](https://github.com/verbb/vizy/issues/134))
- Feed Me HTML mappings now use the field’s Editor Config, report conversion losses, and can require lossless conversion. See [Importing with Feed Me](https://verbb.io/craft-plugins/vizy/docs/v4/user-guides/importing-with-feed-me). ([#289](https://github.com/verbb/vizy/issues/289))
- Search indexing now includes document text, image details, link values, Block fields, and nested Vizy content.
- Rewrote the documentation for field setup, authoring, rendering, querying, GraphQL, extensions, and upgrading from Vizy 3. ([#283](https://github.com/verbb/vizy/issues/283))

### Fixed
- Fixed a moderate-severity cross-site scripting vulnerability in Tiptap ([GHSA-cp6q-959q-f8rh](https://github.com/advisories/GHSA-cp6q-959q-f8rh)).
- Fixed duplicated entries and repeated field placements sharing or losing Matrix content inside Vizy Blocks. ([#376](https://github.com/verbb/vizy/issues/376))
- Fixed Matrix validation checking saved rows instead of submitted changes, and preserved pending Matrix edits when an entry fails validation.
- Fixed removed Vizy Blocks leaving their Matrix content active. Restoring a removed Block restores its owned content.
- Fixed Craft field merges leaving Block Type layouts pointed at deleted fields, which could remove embedded values on a later save. ([#346](https://github.com/verbb/vizy/issues/346))
- Fixed Craft field and tab conditions inside Blocks not updating as sibling field values change. ([#64](https://github.com/verbb/vizy/issues/64), [#233](https://github.com/verbb/vizy/issues/233))
- Fixed Entry fields inside Blocks resolving relations against the wrong site in multi-site installs. ([#319](https://github.com/verbb/vizy/issues/319))
- Fixed custom-field conditions on Matrix entry queries inside Blocks. ([#309](https://github.com/verbb/vizy/issues/309))
- Fixed JSON fields inside Blocks failing to load or persist, and JSON-looking Plain Text values being decoded as arrays. ([#352](https://github.com/verbb/vizy/issues/352))
- Fixed unsupported TipTap nodes blanking the editor or appearing to lose content. Legacy `list_item` nodes are repaired and other unsupported content is visibly preserved. ([#231](https://github.com/verbb/vizy/issues/231))
- Fixed private asset volumes being omitted from field settings and asset pickers, including support for image editing and transform previews when originals have no public URL. ([#256](https://github.com/verbb/vizy/issues/256))
- Fixed custom Entry sources being omitted from link pickers and restricted sources being shown. ([#226](https://github.com/verbb/vizy/issues/226))
- Fixed link insertion at an empty caret, schemeless `www.` URLs, and plain email addresses being stored without `mailto:`. ([#262](https://github.com/verbb/vizy/issues/262), [#290](https://github.com/verbb/vizy/issues/290), [#238](https://github.com/verbb/vizy/issues/238))

### Deprecated
- Deprecated `VizyDocument::getField()`, `getRawNodes()`, `renderHtml()`, and `renderStaticHtml()`; use `field()`, `content().nodes()`, and `render()`.
- Deprecated the GraphQL `rawNodes` and `renderHtml` aliases; use `raw` or node `raw`, and `renderedHtml`.
- Deprecated legacy editor toolbar tokens that can be converted to Vizy 4 Editor Config controls.
- Deprecated `EVENT_DEFINE_VIZY_CONFIG`, `EVENT_MODIFY_PURIFIER_CONFIG`, `registerPlugin()`, and the `Craft.Vizy.Config` JavaScript API. These compatibility surfaces no longer configure the editor; use named Editor Configs, `EditorManifests::EVENT_MODIFY_EDITOR_CONFIG`, and the Extensions APIs.

### Removed
- Removed the Vizy 3 `NodeCollection` field-value contract, string-cast rendering, typed GraphQL tree, and field-local Block Type ownership.
- Removed `Content::modifyFieldContent()`; integrations should use `captureFieldLocations()` and `modifyFieldValues()` from the raw content API.
- Removed non-empty attribute-map configuration from `renderHtml()` and `renderStaticHtml()`; use node render events or Block templates to customise output.
- Removed the unused `recursiveFieldCount` setting and the ability for a Vizy field save to modify global Block Type schema as a side effect.

## 3.2.16 - 2026-10-17

### Fixed
- Fixed custom fields being incorrectly identified in the field layout designer.

## 3.2.15 - 2026-10-09

### Fixed
- Fixed a high-severity input validation vulnerability. ([GHSA-4595-7fjw-r3jh](https://github.com/advisories/GHSA-4595-7fjw-r3jh))

## 3.2.14 - 2026-10-07

### Changed
- Require Verbb Base 3.0.20 or later so shared control-panel layouts use the current asset bundle namespace. ([verbb-base#3](https://github.com/verbb/verbb-base/issues/3))

## 3.2.13 - 2026-10-05

### Fixed
- Avoid Verbb Base deprecation warnings by using its current control-panel asset bundle namespace. ([verbb-base#3](https://github.com/verbb/verbb-base/issues/3))
- Fix saves failing when another nested-element provider has not yet persisted an owner revision during Matrix recovery traversal. ([#378](https://github.com/verbb/vizy/issues/378))

## 3.2.12 - 2026-10-02

### Changed
- Updated the required version of `verbb/base` to 3.0.19.

## 3.2.11 - 2026-09-30

### Changed
- Route plugin settings through the plugin’s authorized settings controller.

## 3.2.10 - 2026-09-23

### Added
- Add durable Matrix content recovery snapshots and console commands to inspect and restore individual snapshots.

### Fixed
- Preserve Matrix content before changes and deletions, retain detached anchors, and roll back writes when recovery snapshots cannot be recorded.
- Keep draft Matrix content independent until publication, avoid anchor writes during rendering, and preserve anchor ownership through trash and restore.
- Fix historical duplicated entries losing access to Matrix-in-Vizy content; recover surviving shared references on save/backfill into independent anchors, preserve source blocks during duplication, and roll back failed copies. ([#376](https://github.com/verbb/vizy/issues/376))
- Fix saves failing with an invalid field handle error when required Matrix fields inside Vizy blocks propagate across sites.

## 3.2.9 - 2026-09-20

### Fixed
- Fix duplicate Matrix rows being rendered in control-panel and front-end output when stored Craft 5 `sortOrder` data repeats an entry ID, or legacy MatrixAnchor migration creates multiple element rows with the same UID; heal both forms on save/backfill.
- Fix Matrix-in-Vizy save failures being masked by a logging `TypeError` when migrating or clearing nested Matrix content.

## 3.2.8 - 2026-09-13

### Fixed
- Fix entry saves failing with MySQL foreign key errors when Vizy blocks contain fields that persist to FK-backed content tables (e.g. Typed Link Field). #377
- Fix ElementEditor autosaving provisional drafts on load for Matrix-in-Vizy, kitchen-sink, and combo/Vizy-in-Vizy entries (form-level debounced FormObserver quiet, then rebaseline after all portal→JSON settles).

## 3.2.7 - 2026-09-04

### Added
- Include global sets (and Neo blocks when Neo is installed) in `vizy/anchors/backfill`, not only entries. #364
- Add `--drafts` to `vizy/anchors/backfill` (off by default — drafts share canonical MatrixAnchors). #364
- Print site list, site scope, draft mode, and site-row count semantics from `vizy/anchors/backfill`. #364
- Detect Matrix-in-nested-Vizy during `vizy/anchors/backfill` so Vizy-in-Vizy Matrix JSON is not silently skipped. #364
- Add PHPUnit source-invariant tests for backfill multi-site / draft / propagate regressions (`composer test`).

### Fixed
- Fix `vizy/anchors/backfill` only inspecting the primary site on a full sweep (default to `site('*')`, and print the site scope so a dry-run “0 to save” can’t be read as all sites clean). #364
- Fix `vizy/anchors/backfill` including drafts by default (could overwrite live nested Matrix via shared canonical anchors). #364
- Fix `vizy/anchors/backfill` propagating while already sweeping `site('*')` (save with `propagate=false`). #364

## 3.2.6 - 2026-08-29

### Added
- Add `--site` to `vizy/anchors/backfill` for multi-site targeting. #364
- Log info when Vizy skips or discards block definitions (nesting depth limit, missing field layout), so CP “Unable to parse block definition” cases are visible in `storage/logs`. #364

### Fixed
- Fix MatrixAnchor FK failures when Matrix lives inside nested Vizy (synthetic Block `rand()` ids were used as `parentOwnerId`). #364
- Fix `vizy/anchors/backfill --elementId=` finding 0 rows on multi-site installs (use `site('*')` unless `--site=` is set). #364
- Fix nested Vizy fields showing “Unable to parse block definition” after enough sibling instances on the same entry (recursive depth counter never decremented). #364
- Fix ElementEditor detecting unsaved changes on load by not stamping `matrixAnchorUid: null` onto blocks that never had an anchor, and by not wiping stored block field values when a nested field fails to render in the portal (e.g. missing field type). #364
- Fix ElementEditor autosaving a provisional draft on load when portal sync rewrote empty nested fields (`[]` / `"[]"` → `""`) and when portals attach (pause FormObserver only around portal DOM moves; strip `vizyData` from serializeForm). #364
- Fix `UnsupportedSiteException` when enabling an entry for a new site in a section using “custom” propagation (MatrixAnchor now derives its supported sites from the owner element being saved, including unpropagated sites).

## 3.2.5 - 2026-08-20

### Added
- Add `--verbose`/`-v` and `--dry-run` to `vizy/anchors/backfill`, with field usage, nesting, and plugin context on failures. #364

### Fixed
- Fix `vizy/anchors/backfill` throwing `InvalidFieldException` when a Vizy field isn’t present on an element’s field layout. #364
- Fix `vizy/anchors/backfill` to resave like Craft’s `resave/*` commands (preserve `dateUpdated`, skip search-index updates). #364
- Fix Matrix-in-Vizy content loss when migrating legacy JSON onto MatrixAnchor (`layoutElement` null during nested save). #364
- Fix Matrix-in-Vizy saves to keep JSON until nested entries have successfully persisted on the anchor. #364
- Fix MatrixAnchor GC deleting live nested content when a draft/revision save runs `gcOrphans`. #364
- Fix empty Craft 5 Matrix payloads wiping nested Matrix-in-Vizy content during saves. #364
- Fix Matrix field NestedElementManager rebinding for layout-resolved fields (avoid `unset(_entryManager)` / Yii `__set`). #364
- Fix MatrixAnchor GC deleting per-site Vizy blocks during multi-site propagation (union block IDs across owner sites). #373 #364
- Fix Vizy-in-Vizy blocks rendering as empty/unparsed in the CP when nested inside outer Vizy block portals. #364

## 3.2.4 - 2026-08-10

### Fixed
- Fix Feed Me TypeError when Vizy field values are quoted plain text. #375.

## 3.2.3 - 2026-07-27

### Fixed
- Fix nested Matrix "+ New entry" 403 when the Vizy field sits inside a Neo (or other nested) block.
- Fix MatrixAnchor duplicate-key IntegrityException on multi-site saves when the anchor is missing a site the owner covers. #373.
- Fix Craft 5 upgrade migrations crashing when the `vizy_matrix_anchors` table hasn’t been created yet. #372.

## 3.2.2 - 2026-07-15

### Added
- Add guides to docs.

### Fixed
- Fix migration handling for some Vizy Block fields like Hyper and Typed Link fields in Hyper.
- Fix nested Matrix "+ New entry" 403 by resolving parent owner from MatrixAnchor ownerId.

## 3.2.1 - 2026-06-27

### Added
- Add `vizy/anchors/backfill` console command to proactively migrate Matrix+Vizy content.

### Fixed
- Fix performance issues with Matrix Anchor handling.
- Fix matrix anchor race condition in load-balanced environments.

## 3.2.0 - 2026-06-20

### Fixed
- Fix Craft 5 Matrix-in-Vizy persistence via MatrixAnchor elements and portal-to-JSON save sync.

## 3.1.8 - 2026-05-30

### Fixed
- Fix Matrix content filtering for malformed block values.
- Fix `vizy/content/fix-vizy-block-field-uids` not repairing nested Vizy block field content.

## 3.1.7 - 2026-05-10

### Fixed
- Fix an issue with Vizy Blocks containing a Table field not preserving sort order.

## 3.1.6 - 2026-04-30

### Changed
- Update `tiptap` and `qs` dependencies.

## 3.1.5 - 2026-04-11

### Added
- Add automatic “mailto” handling for links that are emails.

### Fixed
- Fix whitespace-only text nodes not preserving spaces between marks.

## 3.1.4 - 2026-03-24

### Fixed
- Fix an issue where blocktype definition could be lost when rendering Vizy fields.
- Fix Vizy Block preview not persisting on page reload.

## 3.1.3 - 2026-03-15

### Changed
- Refactor Vizy field bootstrapping to DOM auto-mount.

### Fixed
- Fix Vizy Block content not being consistently site-aware.
- Fix an error for CKEditor 5+ and other plugins using `registerScriptWithVars()`.

## 3.1.2 - 2026-03-03

### Added
- Add `vizy/content/fix-vizy-block-field-uids` console command to assist with some migration issues for missing field layout fields in Vizy Blocks.

### Fixed
- Fix Vizy Block’s not normalize content when stored with deprecated field handles.

## 3.1.1 - 2026-02-07

### Added
- Add support for importing Vizy Blocks for Feed Me feeds. Still requires constructing payload manually.
- Add support for Craft Content Block fields within Vizy Blocks.

## 3.1.0 - 2026-01-25

### Changed
- Revamp Vizy Block field rendering to use DOM portals, rather than within Vue/Tiptap directly.

### Fixed
- Fix Vizy Block’s containing selectize dropdowns not working correctly when moving blocks.

## 3.0.14 - 2026-01-23

### Added
- Add Link Settings to Vizy fields to allow control of what settings a Link button has access to.

### Fixed
- Fix handling of corrupted list items not being normalized properly.

## 3.0.13 - 2025-11-29

### Changed
- Improve content-encoding handling for special-characters, HTML content, emoji’s and more.

### Fixed
- Fix empty text nodes not being filtered out correctly.

## 3.0.12 - 2025-11-06

### Changed
- Improve change-detection checks for Vizy Blocks.

### Fixed
- Fix an issue for Vizy Blocks that contained relational fields, when the fields were eager-loaded.
- Fix an issue for Table nodes, where attributes set on `table` were also set on `tbody`.

## 3.0.11 - 2025-09-16

### Changed
- Update migration-mode check.

### Fixed
- Fix an error for some field content, that appeared JSON-like, but wasn’t error-handled gracefully.

## 3.0.10 - 2025-07-18

### Added
- Add support for programatically creating Vizy Block content with the Vizy Block Type handle.

### Fixed
- Fix extra-small lightswitch style.
- Fix an error migrating Vizy 1 content containing Vizy Block fields with `<iframe>` content.
- Fix Super Table migration from Craft 4 handling.

## 3.0.9 - 2025-05-20

### Changed
- Vizy Blocks now only validate enabled blocks.

### Fixed
- Fix an error with Live Preview and some buttons (link, iframe, image).
- Fix an error for some nodes by not normalizing raw content.

## 3.0.8 - 2025-05-01

### Added
- Add Vizy field context to block templates.
- Add Craft 5 content migration for Vizy fields that contained Super Table fields.

### Fixed
- Fix an error when changing field layout fields in Craft 5.7+.
- Fix lightswitch UI for Craft 5.7+.
- Fix collapsed Vizy block’s truncated text overflow.
- Fix a namespace issue for Vizy block fields.
- Fix an error when migrating content for prefixed databases.

## 3.0.7 - 2025-03-05

### Fixed
- Fix handling of some complex fields, where their content wasn’t being JSON-decoded.

## 3.0.6 - 2025-02-02

### Added
- Add `Node::EVENT_MODIFY_RENDERED_NODE` event to modify the fully rendered HTML of a node.
- Add back content migration for some fields to use (Hyper).

### Changed
- Disable Matrix, Neo and Super Table fields from being able to be included in Vizy blocks, until proper support has been added.
- Improve source map bundle size.
- Update icons to Font Awesome 6.
- Update the element selector window for element-based links to only show the site menu for multi-site installs.
- Refactor change-handling to better deal with Craft 5 ElementEditor updates and other fields.

### Fixed
- Fix an error with element select fields in Craft 5.6+ when used in a Vizy block.
- Fix Vizy Block settings icon alignment.
- Fix an error when handling Matrix blocks in Vizy blocks.
- Fix an error when creating new Vizy Blocks for Vizy fields.
- Fix `Db::prepareForJsonColumn` deprecation and handling.

## 3.0.5 - 2024-11-14

### Fixed
- Fix `listenForChanges` check to include certain elements (element fields) which would prevent click event detection.
- Fix an error when editing a Vizy field within another field’s layout, in the slide-out pane.
- Fix duplicate Bold extension registration for editor.
- Fix fixed toolbar not working in element editor slideout.
- Fix compatibility with Hyper 2.1.x.
- Fix a Craft 5.5+ incompatibility.

## 3.0.4 - 2024-10-09

### Added
- Add support for modifying nested nodes through Twig (for Table nodes).
- Add support for entry/category/asset custom sources when picking links.
- Add `vizyInput` as a callback parameter when registering custom extensions/buttons/commands in JavaScript.

### Changed
- Update custom-registered Vizy extension registration format.

### Fixed
- Fix an error when inserting links on non-multi site installs.
- Fix an error when trying to deserialize HTML content.
- Fix Vizy Block group name being incorrectly saved as uppercase.
- Fix custom-registered Vizy extensions being globally enabled for all Vizy fields.

## 3.0.3 - 2024-08-14

### Fixed
- Fix an issue with multiple Vizy editors with different formatting or table configs.
- Fix buttons styles not working correctly.

## 3.0.2 - 2024-08-11

### Fixed
- Fix some click events in Vizy Block fields not triggering change event listener.
- Fix an error when initializing Vizy fields multiple times.
- Fix incorrect field serialization when in live preview.
- Fix Live Preview detection.
- Fix compatibility with Hyper.

## 3.0.1 - 2024-07-21

### Added
- Add the ability to set links to current site, or specific site for element-based links.

### Changed
- Change change-detection mechanism incorrectly flagging changed JSON due to discrepancies with PHP vs JS JSON encoding.

### Fixed
- Fix an error when creating search indexes.
- Fix default site for Link nodes.
- Fix Image node URLs not being dynamics when non-transforms are selected.
- Fix default transform value for Image nodes.
- Fix change detection mechanism for Vizy Blocks.

## 3.0.0 - 2024-05-18

### Added
- Add the `Craft.Vizy.Config.registerTemplates()` JS function for custom extensions to render their own template in a Vizy field.

### Changed
- Now requires PHP `8.2.0+`.
- Now requires Craft `5.0.0+`.
- Update Vizy block header actions to use an ellipsis icon instead of a settings cog.
- Vizy block inner custom fields now save custom field content via the field’s `layoutElementUid` instead of their handle.

### Fixed
- Fix an error for Image nodes, where the `id` attribute didn’t reflect an Asset Element ID.
- Fix an error when saving Vizy blocks in some scenarios, where blocks incorrectly had an invalid ID.
- Fix content changes being detected for nested fields when there are none. In addition, Vizy fields only listen for changes to their content when interacted with.
- Fix field layout designer in settings not serializing changes correctly.

## 2.1.33 - 2026-08-10

### Fixed
- Fix Feed Me TypeError when Vizy field values are quoted plain text. #375.

## 2.1.32 - 2026-07-15

### Added
- Add guides to docs.

## 2.1.31 - 2026-05-10

### Fixed
- Fix an issue with Vizy Blocks containing a Table field not preserving sort order.

## 2.1.30 - 2026-04-29

### Changed
- Update `tiptap` and `qs` dependencies.

## 2.1.29 - 2025-09-16

### Changed
- Update migration-mode check.

## 2.1.28 - 2025-07-18

### Fixed
- Fix an error migrating Vizy 1 content containing Vizy Block fields with `<iframe>` content.

## 2.1.27 - 2025-05-20

### Changed
- Vizy Blocks now only validate enabled blocks.

## 2.1.26 - 2025-05-01

### Added
- Add support for `utf8mb4` encoded values.
- Add Vizy field context to block templates.

### Fixed
- Fix an error with Vizy blocks containing relation fields.
- Fix migration from Craft 3, where special characters and HTML entities weren’t being decoded and content not correctly sanitized.
- Fix an error when using relation fields like Assets in Vizy blocks.

## 2.1.25 - 2025-02-02

### Added
- Add `Node::EVENT_MODIFY_RENDERED_NODE` event to modify the fully rendered HTML of a node.

## 2.1.24 - 2024-11-14

### Fixed
- Fix `listenForChanges` check to include certain elements (element fields) which would prevent click event detection.

## 2.1.23 - 2024-10-09

### Added
- Add support for modifying nested nodes through Twig (for Table nodes).

### Fixed
- Fix an error when inserting links on non-multi site installs.
- Fix an error when trying to deserialize HTML content.
- Fix Vizy Block group name being incorrectly saved as uppercase.

## 2.1.22 - 2024-08-14

### Fixed
- Fix an issue with multiple Vizy editors with different formatting or table configs.
- Fix buttons styles not working correctly.

## 2.1.21 - 2024-08-11

### Fixed
- Fix some click events in Vizy Block fields not triggering change event listener.
- Fix an error when initializing Vizy fields multiple times.

## 2.1.20 - 2024-07-21

### Added
- Add the ability to set links to current site, or specific site for element-based links.

### Changed
- Change change-detection mechanism incorrectly flagging changed JSON due to discrepancies with PHP vs JS JSON encoding.

### Fixed
- Fix an error when creating search indexes.
- Fix default site for Link nodes.
- Fix Image node URLs not being dynamics when non-transforms are selected.
- Fix default transform value for Image nodes.
- Fix change detection mechanism for Vizy Blocks.

## 2.1.19 - 2024-04-29

### Changed
- Update Tiptap dependancies.

### Fixed
- Fix element owner checks.
- Fix content changes being detected for nested fields when there are none. In addition, Vizy fields only listen for changes to their content when interacted with.
- Fix an error when re-ordering Vizy blocks with Asset fields.

## 2.1.18 - 2024-04-10

### Added
- Add the `Craft.Vizy.Config.registerTemplates()` JS function for custom extensions to render their own template in a Vizy field.

### Fixed
- Fix an error for Image nodes, where the `id` attribute didn’t reflect an Asset Element ID.

## 2.1.17 - 2024-03-18

### Fixed
- Fix an error with content not saving when two Vizy fields with Block-only and Rich Text configs are present.

## 2.1.16 - 2024-02-29

### Changed
- Update Vue.js version for some compatibility fixes.
- Update all Tiptap dependencies for the latest and greatest features/fixes.

### Fixed
- Fix CKEditor issue when moving Vizy Blocks.
- Fix an error when importing Vizy content with Feed Me, when field content is empty.
- Fix YouTube live URLs for media embed function.
- Fix Selectize fields not working properly when re-ordering Vizy blocks when contained in a Matrix/Super Table field.
- Fix spacing of non-full-width fields in Vizy blocks.
- Fix text overflowing issue in editor when no newlines were present.

## 2.1.15 - 2024-01-30

### Fixed
- Fix inline JS scripts for some fields throwing fatal Vizy Block errors.
- Fix tooltip for Image nodes not appearing when clicking on, in some instances.
- Fix extra CSS and JS generated by block types not being extracted out for new blocks.
- Fix an error when clicking on a link to edit its setting, when wrapped in other nodes or marks.

## 2.1.14 - 2023-12-08

### Added
- Add `NodeInterface::contentNodes` for GraphQL node queries for getting nested content nodes/marks.

### Fixed
- Fix Vizy fields not saving when they contained a Neo field.
- Fix `NodeInterface::marks` to actually return the marks of a node.
- Fix an error for Hyper fields with element custom fields, not saving correctly.

## 2.1.13 - 2023-11-25

### Added
- Add console log for fatal Vizy block renders to assist with debugging.

### Fixed
- Fix fatal Vue errors when inline `<style>` tags were included in Vizy block field rendering.
- Fix error state for invalid Vizy blocks.
- Fix and improve click and mouse events inside a Vizy block, due to drag-handling from Tiptap.
- Fix an issue where fields in a Vizy block couldn’t be focused, due to a Craft 4.5.7 change.
- Fix an error with code block nodes escaping code content.

## 2.1.12 - 2023-10-25

### Added
- Add exception message to console when failing to render a Vizy block.

### Fixed
- Fix an error when outputting iframe content, in some cases.

## 2.1.11 - 2023-10-03

### Fixed
- Fix `HardBreak` (`<br>`) nodes being rendered twice.
- Fix an issue where some fields (Hyper) in Vizy blocks weren’t being serialized properly.

## 2.1.10 - 2023-09-25

### Added
- Add better handling for fatal errors when rendering Vizy blocks.

### Fixed
- Fix Table node inner node styles (links, lists, etc).
- Fix when using the Image Editor on an Image node, transforms not being generated.

## 2.1.9 - 2023-09-08

### Added
- Add normalization fix for incorrect `ListItem` schema format.
- Add `title` setting to Link nodes.

### Fixed
- Fix an issue with project config and other new fields.
- Fix using Hyper and Icon Picker fields in Vizy blocks.
- Fix `ListItem` normalization.
- Fix an error with node normalization.
- Switch `htmlEncode` for `AntiXSS` for better special character handling.
- Fix Table nodes’ rendering.
- Fix node normalization not completing correctly for nested nodes.
- Fix field not initializing correctly in Super Table or Matrix field settings.
- Fix `rel` output for links.
- Fix overlapping marks not producing the correct HTML output.

## 2.1.8 - 2023-08-10

### Fixed
- Fix rendering nested JS for Vizy fields.
- Revamp Vue component initialization for input and settings. Improves performance and edge-cases with Vizy fields nested in Matrix/Neo/Super Table and nested Vizy fields.
- Fix an issue where nested Vizy fields trigger an unload warning.
- Fix GQL schema for Nodes to generating correctly.
- Fix Super Table/Matrix/Neo nested combinations not rendering Vizy fields correctly.
- Fix an issue for neste Vizy fields, and `isNew` checks.
- Fix an issue where deeply-nested Vizy fields within Matrix or Super Table fields weren’t having their content set correctly.
- Fix lightswitch UI for Vizy blocks on Craft 4.4.16+.
- Fix “fresh” check for blocks, affecting some defaults for some fields (Button Box) saving over content.
- Fix the media embed node not displaying correctly when toggling the code editor.
- Fix `ListItem` nodes throwing an error when their content was `null`.

## 2.1.7 - 2023-07-11

### Added
- Add error class to Vizy Block tabs, when one of their fields has an error.

### Fixed
- Fix an error parsing empty table field nodes.
- Fix an error when Vizy Blocks contain a dismissable UI element tip.
- Fix Matrix-nested fields and spacing.

## 2.1.6 - 2023-05-27

### Fixed
- Fix new Vizy blocks not having their `isFresh` set for new fields.

## 2.1.5 - 2023-05-17

### Added
- Add `recursiveFieldCount` plugin setting.

### Fixed
- Fix an error when no blocktypes are defined for a blocktype group.
- Fix an issue when new nested Vizy fields would wipe out other fields’ unsaved draft content.
- Fix incorrectly hijacking click events inside Vizy blocks.
- Fix an error for Media Embed nodes when containing special characters in embed data HTML.

## 2.1.4 - 2023-05-03

### Changed
- Improve gap cursor between Vizy blocks.

### Fixed
- Fix an error when editing nested Vizy fields in element slide-outs.
- Fix an issue where nested Vizy fields (Vizy > Matrix > Vizy) weren’t working correctly.
- Fix iframe nodes not rendering correctly.

## 2.1.3 - 2023-04-24

### Changed
- Lower the font size of preview text for Vizy Blocks.
- Update all JS dependencies.

### Fixed
- Fix Vizy block preview text not using correct values for some field types.
- Fix an error when re-ordering certain Vizy blocks, containing nested Vizy fields.
- Fix collapse transition with nested Vizy fields and the editor toolbar.
- Fix dropdown fields used in Vizy blocks rendering incorrectly when moving.
- Fix incorrect Table handling for Feed Me.
- Fix Redactor fields in nested Vizy fields getting reset (removed) when they shouldn’t.

## 2.1.2 - 2023-04-20

### Fixed
- Fix being unable to select an image when no default transform was set for the field.

## 2.1.1 - 2023-04-19

### Added
- Add Table support for Feed Me.
- Command Palette commands can now be part of the Editor Config.

### Changed
- Command Palette commands now filter out any extensions that are included, but don't have a button enabled.

### Fixed
- Fix ul/ol items being invalid in the editor and saved incorrectly. May require any items added after `2.1.0` to be re-input.
- Fix some users not being able to link to assets.

## 2.1.0 - 2023-04-13

### Added
- Add the ability to provide your own buttons, commands and extensions.
- Add support for Editor Config custom buttons.
- Vizy fields can now be included recursively (up to 10 levels of the same field).
- Add Media Embed node.
- Add Table node.
- Add iFrame node.
- Add `TextStyle` mark for creating span elements related to text styles.
- Add “Editor Mode” field setting to control whether block-only, rich-text-only or combined.
- Add “Commands Palette” to make creating content super-speedy. Just start typing “/“ anywhere.
- Add “Block Type Picker Behaviour” field setting to control whether having the block-picker shown on click or hover.
- Add “Expand All” and “Collapse All” option to Vizy blocks.
- Add `data-block` and `data-type` attributes to Vizy blocks.
- Add `Ctrl/Cmd` + `K` as a keyboard shortcut to add new links.
- Add “Plain Text Paste” field setting.
- Add “Classes” setting to Link nodes.
- Add “Min Blocks” and “Max Blocks” settings to field.
- Add “Min Blocks” and “Max Blocks” settings to each Vizy block type.
- Add `LinkMarkInterface` for Link Marks for GraphQL queries.
- Add proper support for Marks in GraphQL queries.
- Add `Link::getLinkElement()`.
- Add the ability to set a default source for images uploaded to the field.
- Add keyboard accessibility to menu button dropdowns.
- Add the ability to set render variables on the node with `node.renderHtml(config)` or `node.renderNode(config)`.
- Add keyboard support to block type picker.
- Add better ghost image when dragging Vizy blocks.
- Add support for disabling max picked blocks from the block-picker.
- Double-clicking a Vizy block now toggles its collapsed state.
- Add `Node::normalizeNode` to allow nodes to be normalized from the database.
- Add `values` to `VizyBlockInterface` for GraphQL.

### Changed
- Now requires Craft 4.4+.
- Update all JS dependancies.
- Update Tiptap to 2.0.
- Remove Vizy block focus state (for now).
- Refactor nested Vizy fields to correctly render with Vue 3 compilation, fixing lots of pesky issues.
- Formatting buttons (headings, blockquote, etc) can now be included outside of the formatting dropdown.
- Ordered/Unordered Lists nodes now longer wrap content with Paragraph nodes.
- Refine heading styles in the editor.
- Update `NodeInterface::text` to return a textual representation (plain text) of any content for GraphQL.
- Modifying other Craft fields included in Vizy fields now correctly updates content when fields’ handles are changed.
- Improve visibility of dropcursor when dragging Vizy blocks.
- Speed up tippy overlays for snappier feedback.
- Change top-level Paragraph node button icon.
- Move asset-related field settings to hidden “advanced” area for brevity.
- Update text align buttons to show `isActive` state.
- Provide better handling of invalid Vizy blocks if they occur.

### Fixed
- Fix modified field status badge for Vizy block fields.
- Fix field triggering a changed value behaviour (saving a new draft) when no content has changed.
- Fix edit image modal alignment and overflow scrolling issues.
- Fix settings cog color for Vizy blocks.
- Fix tab overflow issue for Vizy blocks.
- Fix missing translations for block settings.
- Fix toolbar button alignment issue for icons.
- Fix Paragraph node button not working correctly.
- Fix node selection when hovering.
- Fix empty blocktype picker UI when no block types are available.
- Fix being able to copy/paste Vizy blocks into other fields (in a nested setup) that don’t support the same block types.
- Fix a JS error when trying to drag blocks between nested Vizy fields.
- Fix copying field handles when editing field content not working.
- Fix an issue where field layout fields may not be saved when adding quickly.
- Fix some HTML characters being stripped incorrectly due to LitEmoji processing.
- Fix node attributes like classes not always merging correctly with template-defined and config-defined.
- Fix nodes saving attributes with `null` values.
- Fix Paragraph empty checks when containing nested nodes/marks.
- Fix node serialization not working for nested nodes.
- Fix an error when invalid nodes were used (crashes editor).
- Fix some special HTML characters being stripped out of content.
- Fix accessibility for button modals.
- Fix menu bar items in dropdowns not showing their active state.
- Fix dropcursor glitches between Vizy blocks, and improve style.
- Fix an issue where saving Vizy fields inside Vizy Block field type settings weren’t always saved.
- Fix Redactor changes in Vizy blocks not having their content serialized correctly.
- Fix Table fields used in Vizy Blocks not saving correctly when rows in the table are deleted.
- Fix height of menu button options and scrollable container.

## 2.0.12 - 2023-02-27

### Fixed
- Fix an error when querying Vizy blocks with GraphQL.

## 2.0.11 - 2023-02-21

### Added
- Add support for Preparse plugin.
- Add content service to handle updating Vizy field content (mostly for [Hyper](https://github.com/verbb/hyper).
- Add `$_type` and `$_field` to Block. (thanks @leevigraham).
- Add the ability to set the initial number of rows for a field, to control its initial height.

### Changed
- Change Vizy field data to be stored in `vizyData` to prevent collisions with inner fields (which are not needed but can override Vizy serialized content).
- Only admins are now allowed to access plugin settings.
- `text` for nodes is now automatically run through the `raw` Twig filter to decode HTML special characters.

### Fixed
- Fix a GraphQL type error for VizyBlocks.
- Fix node types not appearing in the Explorer or Introspection for GraphQL.

## 2.0.10 - 2022-12-25

### Changed
- Link marks now automatically parse for reference tags in their `href`.

### Fixed
- Fix GraphQL queries throwing an error when fields aren’t initialized fully.
- Fix heading styles in editor.
- Fix an error importing via Feed Me, in some cases.

## 2.0.9 - 2022-11-09

### Fixed
- Fix Feed Me importing not supporting all node types (just plain text).
- Fix an error where field settings for a block’s field layout can be corrupted.

## 2.0.8 - 2022-10-23

### Fixed
- Fix handling of Vizy fields inside element slideouts, instead of block relationship fields when being edited.

## 2.0.7 - 2022-09-25

### Added
- Add support for entries conditions for Vizy fields.

### Changed
- Switch deprecated `ueberdosis/html-to-prosemirror` package to `ueberdosis/tiptap-php`.

### Fixed
- Fix Vizy blocks not being site-aware.
- Fix “Open link in new tab” not saving correctly for link nodes.
- Fix asset fields within Matrix/Super Table fields not moving from the temporary upload directory.
- Fix an error when propagating element fields’s content for un-translated Vizy/SuperTable/Inner fields.
- Fix an error when propagating Super Table rows for un-translated Vizy/SuperTable/Inner fields.
- Fix an error when propagating Matrix blocks for un-translated Vizy/Matrix/Inner fields.
- Fix importing nodes via Feed Me not working for some node types.

## 2.0.6 - 2022-08-11

### Fixed
- Fix Vizy node content being reset when inserting other nodes directly before it.
- Fix a field alignment issue in nested Vizy fields.
- Fix Vizy fields not initializing when switching entry types.
- Fix fields not working correctly in element slideouts, in some instances.

## 2.0.5 - 2022-08-09

### Fixed
- Fix GraphQL queries throwing an error when fields aren’t initialized fully.
- Fix blocktype picker not appearing in Live Preview.
- Fix potential error for blocktypes.
- Update Vizy loading for input to handle proper loading using Vite.

## 2.0.4 - 2022-07-06

### Fixed
- Fix an error when making GraphQL queries.

## 2.0.3 - 2022-07-02

### Added
- Add `vite-plugin-compression` to generate gzipped JS/CSS assets.
- Add better handling for JS scripts on-load, to prevent against missing JS execution in some cases. (thanks @khalwat).

### Changed
- Update CP template `content` block.

### Fixed
- Fix a GQL deprecation notice.
- Fix HMR not working when making changes to `vizy.js`.
- Fix updating Block Type template not working correctly.
- Fix en error when trying to limit “Available Volumes” or “Available Transforms”.
- Fix an error when rendering an entry revision for nested Vizy fields.

## 2.0.2 - 2022-06-04

### Fixed
- Fix an error with JS translations.
- Fix return types for `node.renderHtml()`.

## 2.0.1 - 2022-05-28

### Added
- Add changes/improvements from `1.0.14`.

### Fixed
- Fix `renderHtml()` not rendering HTML correctly.
- Fix JS initialization for input and settings.
- Fix field settings not initializing in some cases.

## 2.0.0 - 2022-05-05

### Added
- Add checks for registering events for performance.

### Changed
- Now requires PHP `8.0.2+`.
- Now requires Craft `4.0.0+`.
- Merge updates with version 1.0.13.
- Migrate to Vite and Vue 3 for performance.
- Rename base plugin methods.
- Replace deprecated `Craft.postActionRequest()` for JS.
- Improve field performance when editing in the control panel.

### Fixed
- Fix Craft `4.0.0` compatibilities.
- Fix link sources having duplicate sources.
- Fix a type error when trying to render empty HTML.
- Fix Vizy field settings not picking up field layout changes when edited.

### Removed
- Remove `cleanDeltas()`, which is no longer needed in Craft 4.

## 1.0.22 - 2022-12-25

### Fixed
- Fix GraphQL queries throwing an error when fields aren’t initialized fully.

## 1.0.21 - 2022-10-23

### Fixed
- Fix handling of Vizy fields inside element slideouts, instead of block relationship fields when being edited.

## 1.0.20 - 2022-09-25

### Fixed
- Fix an issue where nested Vizy fields in Matrix/Super Table/etc fields weren’t having their content serialized correctly.

## 1.0.19 - 2022-09-23

### Fixed
- Fix display issues with Vizy fields in Live Preview.
- Fix an overflow issue for small screens for the block picker.
- Fix a legacy error where in some cases blocks were missing their block type.
- Fix toggling field tabs not working correctly for nested Vizy fields.
- Fix legacy handling of `HtmlToProseMirror` package when importing content via Feed Me.

## 1.0.18 - 2022-08-11

### Changed
- Update all tiptap dependancies to latest beta versions.

### Fixed
- Fix Vizy node content being reset when inserting other nodes directly before it.

## 1.0.17 - 2022-08-09

### Fixed
- Fix blocktype picker not appearing in Live Preview.

## 1.0.16 - 2022-07-02

### Added
- Add `isRoot` for Vue component top-level fields.

### Changed
- Update all tiptap dependancies to latest beta versions.
- Exclude any falsey attributes for a node when rendering.
- Lower debounce time for watched Vizy Block field changes.
- Only clicking on the header of Vizy Blocks selects a block.

### Fixed
- Fix link nodes always including `target` and `rel` attributes.
- Fix newly created Vizy blocks not having the correct namespace in some instances.
- Fix JS not initializing correctly for complex Vizy fields and in combination with Neo/SuperTable/Matrix.
- Fix an error where delta values for other fields was being stripped out when including a Vizy field.
- Fix an error when saving nested Vizy fields with validation errors and blocks losing their content.
- Fix unload warning when no content has been changed.
- Fix Vizy Block field alignment of fields.
- Fix selected state issues on nested Vizy fields and Vizy blocks, and add support for “Escape” key to remove selected Vizy Block.
- Fix being unable to click properly between Vizy blocks to add a new node, and fix gap cursor alignment.
- Fix an overlay issue for nested Vizy fields when picking Vizy blocks.
- Fix multiple Redactor fields in a single Vizy block not working correctly.

## 1.0.15 - 2022-06-04

### Fixed
- Fix incorrectly encoding quotes for Vizy field content.

## 1.0.14 - 2022-05-28

### Added
- Add `VizyImageNodeInterface` and the ability to query `asset` on image nodes.
- Add `Image::getAsset()` for image nodes.
- Add caching for block type definitions for each field, to speed up rendering of large Vizy fields.
- Improve field performance when editing in the control panel.

### Fixed
- Fix being unable to remove the template path for a Vizy blocktype when editing the field settings.
- Remove HTMLPurifier due to performance issues, as we can rely on proper HTML encoding via `StringHelper::htmlEncode`.
- Fix double-encoding of HTML strings.
- Fix volumes not working for selecting images.

## 1.0.13 - 2022-04-13

### Added
- Add support for `limit`, `orderBy` and `where` arguments for GraphQL queries, when querying `nodes`.
- Add descriptions for all attributes for GraphQL.
- Add `vizyBlock.getCollapsed()`.
- Add `vizyBlock.id`.
- Add `Node::isEmpty()`.

### Changed
- Change field layout instruction text for Vizy field settings.
- GraphQL queries using `nodes` now only return enabled nodes.

### Fixed
- Fix `NodeCollection::isEmpty` not working correctly.

## 1.0.12 - 2022-03-17

### Fixed
- Fix nested node content being incorrectly stripped out due to HTML purifier.

## 1.0.11 - 2022-03-13

### Changed
- Improve node collection performance.
- Minor Vizy block performance improvements.

### Fixed
- Fix serializing nested Vizy fields not being arrays.
- Fix a potential XSS vulnerability, where HTML wasn’t correctly encoded.
- Fix an error when serializing nested Vizy fields, when generating search keywords.
- Fix rendering node collections in the control panel automatically when not needed.
- Fix Vizy Block nodes not rendering correctly for GraphQL queries.
- Fix an error when querying `nodes` or `rawNodes` for GraphQL queries.

## 1.0.10 - 2022-02-28

### Added
- Add support for emoji’s in Vizy field content.

### Fixed
- Fix field content not updating when editing raw HTML.
- Fix non-translatable Vizy field with inner translatable fields not having their content propagated correctly.
- Fix Matrix field sanitizing not working correctly for Vizy Blocks containing Matrix fields where their sub-field handles have changed.
- Fix related elements in Vizy block fields not having their appropriate site (inherited from the owner element) applied to the field.
- Fix Matrix field sanitizing not working correctly for Vizy Blocks containing Matrix fields where their sub-field handles have changed.
- Fix a compatibility issue with Redactor, showing extra line breaks incorrectly.
- Fix rendering content not reporting back correctly for `length` Twig filter, and no longer require the use of `raw` Twig filter.
- Fix displaying encoded html characters in some cases (pasting from Word).

## 1.0.9 - 2022-01-17

### Added
- Add support for Feed Me.

### Changed
- Bump axios from 0.21.1 to 0.21.2.

### Fixed
- Fix "Remove Empty Paragraphs" not working correctly when content has been pasted from Word, or contained `&nbsp;` characters.
- Fix Firefox text selection issue, when trying to select text within a Vizy block (input, textarea fields).
- Fix `gapcursor` tiptap utility not working correctly.
- Fix when fields only containing images, the field is considered empty.

## 1.0.8 - 2021-10-23

### Changed
- Update all tiptap dependancies to latest beta versions.

### Fixed
- Fix Redactor fields not working correct in a Vizy block.
- Fix editor losing focus when pressing toolbar buttons.
- Fix z-index overflow issue when showing the block type selector.
- Fix block type selector not allowing scrollable area when a lot of blocks are available.
- Fix Image nodes not having ref tags parsed correctly for transforms.
- Fix ref parsing logic for Link nodes.
- Fix an error thrown during search indexing, when a Vizy block contained an element select field (assets, entries, etc).

## 1.0.7 - 2021-09-09

### Fixed
- Fix content not saving correctly when editing via the element slideout.
- Fix editor toolbar not behaving as fixed when opening the element editor slideout.
- Fix links containing ref tags not being parsed properly.
- Fix including incorrect attributes (`id`, `uid`) when querying Vizy field nodes via GraphQL.

## 1.0.6 - 2021-08-29

### Added
- Add `subscript` and `superscript` buttons.

### Changed
- Update all tiptap dependancies to latest beta versions.

### Fixed
- Ensure each field's content is serialized properly when saving Vizy blocks.
- Fix Vizy blocks using `isolating`, causing issues with backspacing some other nodes (blockquote).
- Fix an error when trying to add a link with only numbers.
- Remove field modification indicator (from Craft) for Vizy block inner fields.
- Fix lack of `enabled` attribute for all nodes.
- Fix disabled Vizy blocks returned in `query()` when using `all()` to query nodes.
- Fix text align buttons not working, due to `@tiptap/core@2.0.0-beta.85` change.
- Fix numerous errors when creating multiple Vizy fields in Matrix and Super Table fields.

## 1.0.5 - 2021-08-02

### Changed
- Update all tiptap dependancies to latest beta versions.

### Fixed
- Fix nested Vizy fields not rendering when used inside a Matrix block (also inside a Vizy field).
- Fix focus styling when selecting a Vizy Block.
- Fix Vizy Block inner field validation (including Matrix).
- Fix brand-new static Super Table blocks in a Vizy block having their rows duplicated when moving the block.
- Fix when moving a Vizy block containing a Redactor field, it Redactor would be initialized multiple times.
- Fix field layout changed in a Super Table-nested Vizy field not applying when running `project-config/apply`.
- Fix field layout changed in a Matrix-nested Vizy field not applying when running `project-config/apply`.
- Fix multiple Vizy fields in Matrix/Super Table parent fields not saving correctly.

## 1.0.4 - 2021-07-21

### Added
- Add `text` and `rawNode` to NodeInterface for GraphQL.

### Fixed
- Fix an error when saving Vizy blocks containing Matrix fields with no blocks defined.
- Fix Vizy fields failing to validate Vizy blocks, when only Vizy blocks are present in the field.
- Fix `content`, `attrs`, `marks` and `text` GraphQL node properties not having the correct values.
- Fix image node, and other self-closing nodes not displaying correctly.
- Fix required Vizy fields not validating when no content is set for the field.

## 1.0.3 - 2021-06-22

### Added
- Add `defaultTransform` field setting.
- Add `defaultTransform` field setting.
- Add `availableTransforms` field setting.
- Add `availableVolumes` field setting.
- Add `showUnpermittedFiles` field setting.
- Add `showUnpermittedVolumes` field setting.
- Add `trimEmptyParagraphs` field setting to automatically trim any empty paragraphs in content.
- Add `serializeValue()` to all nodes, to control the values saved to the database.

### Changed
- Update all tiptap dependancies to latest beta versions.
- Update Vizy Node GraphQL interface name.

### Fixed
- Fix multiple nested marks (bold + underline, etc) rendering text twice.
- Fix Matrix blocks throwing an error if a block type field was deleted. (thanks @dyerc).
- Fix Vizy block type fields not saving when nested in a Super Table/Matrix field.
- Fix nested Vizy fields’ image nodes not working correctly.
- Fix GQL Vizy Block field aliases not working.
- Fix fixed toolbar buttons overlapping for nested Vizy fields.
- Fix nested list elements `ul`, `ol` not appearing correctly in the control panel editor.
- Fix Vizy Block fields not validating when saving an element.
- Fix `getMarkAttributes` tiptap deprecation.
- Fix asset fields in Vizy blocks not resolving to the correct volume/paths.
- Fix incorrectly parsing Twig template code in block fields.
- Fix Vizy fields not showing as empty for empty content.

## 1.0.2 - 2021-05-30

### Added
- Allow marks to use `merge` when using template-based config.
- Add `getOwner()` to Vizy Block element, to allow use of `owner` for block field settings.

### Changed
- Update all tiptap dependancies to latest beta versions.
- Remove duplicate Vue dependancy, causing some conflicts with other plugins using Vue.

### Fixed
- Fix incompatibility issues with [Inventory](https://github.com/doublesecretagency/craft-inventory) plugin.
- Fix an error when a block type’s tab contained only numbers.
- Fix orphaned layouts for deleted block types, or deleted Vizy fields.
- Fix field layout setting updates not being stored to project config (adding or removing field).
- Ensure general block type errors are show when saving a field fails.
- Fix multiple field layouts being created if a block type fails validation when saving the field settings.
- Fix unload warnings when no content has changed, when a field has nested Vizy fields.
- Fix nested Vizy fields and their toolbars not sticking when using `toolbarFixed`.
- Fix “add block” button not always appearing on a new line, depending on formatted text.
- Fix incomplete field data being saved when a Matrix (or similar) field contained a nested Matrix, when the owner element has unchanged block content.

## 1.0.1 - 2021-05-09

### Changed
- Allow Icons Path setting to use auto-suggest field.
- Refactor block inner field change detection to use `MutationObserver`. Should prove more reliable for variety of edge-cases.

### Fixed
- Fix search indexing not factoring in Vizy block inner fields, and nested Vizy fields.
- Fix documentation link for editor config in field settings.
- Fix an error when trying to populate block content for a block field that has been changed or removed.
- Fix Vizy block elements not having inner field normalisation occur with owner element.
- Fix an error when adding new block types to the field.
- Fix WYSIWYG styles being applied to nested block elements.
- Fix changes from Redactor not serializing when saving Vizy field content.
- Fix changes from Position and Colour Swatches plugins not serializing when saving Vizy field content.
- Fix a potential error when a field that was included in a block type was deleted.
- Fix changes from Tag fields not serializing when saving Vizy field content.
- Fix extensions not always getting initialized properly, when being contained in the formatting menu.

## 1.0.0 - 2021-04-30

- Initial release.
