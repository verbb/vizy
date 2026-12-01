<?php

declare(strict_types=1);

use craft\controllers\McpController;
use craft\elements\Entry;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Dropdown;
use craft\fields\Lightswitch;
use craft\fields\Money;
use craft\fields\Number;
use craft\fields\PlainText;
use craft\fields\conditions\NumberFieldConditionRule;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use Tests\Support\Fixtures\AssetSpikeFixture;
use Tests\Support\WebControllerHarness;
use verbb\vizy\document\VizyDocument;
use verbb\vizy\elements\Block;
use verbb\vizy\fields\VizyField;
use verbb\vizy\models\BlockType;
use verbb\vizy\Vizy;

afterEach(function() {
    WebControllerHarness::endWebRequest();
});

/** An entry in a section of its own, so the field isn't added to the shared test entry type. */
function blockDefaultsOwner(VizyField $field, string $suffix): Entry
{
    $layout = new FieldLayout(['uid' => StringHelper::UUID(), 'type' => Entry::class]);
    $layout->setTabs([new FieldLayoutTab([
        'uid' => StringHelper::UUID(), 'layout' => $layout, 'name' => 'Content', 'elements' => [new CustomField($field)],
    ])]);
    $entryType = new EntryType(['name' => 'Page ' . $suffix, 'handle' => 'blockDefaultsPage' . $suffix]);
    $entryType->setFieldLayout($layout);
    expect(Craft::$app->getEntries()->saveEntryType($entryType))->toBeTrue();
    $section = new Section([
        'name' => 'Pages ' . $suffix, 'handle' => 'blockDefaultsPages' . $suffix,
        'type' => Section::TYPE_CHANNEL, 'enableVersioning' => false,
    ]);
    $section->setEntryTypes([$entryType]);
    $section->setSiteSettings(array_map(static fn($site) => new Section_SiteSettings([
        'siteId' => $site->id, 'enabledByDefault' => true, 'hasUrls' => false,
    ]), Craft::$app->getSites()->getAllSites()));
    expect(Craft::$app->getEntries()->saveSection($section))->toBeTrue();
    $owner = new Entry([
        'sectionId' => $section->id, 'typeId' => $entryType->id,
        'siteId' => Craft::$app->getSites()->getPrimarySite()->id, 'title' => 'Owner ' . $suffix,
    ]);
    expect(Craft::$app->getElements()->saveElement($owner))->toBeTrue(json_encode($owner->getErrors()));

    return Craft::$app->getElements()->getElementById($owner->id, Entry::class, $owner->siteId);
}

/**
 * A Block Type with Number, Money, Lightswitch and Dropdown fields that all have a Default Value, and a Notes
 * field shown only while the Number field is empty.
 */
function blockDefaultsFixture(): array
{
    $suffix = StringHelper::randomString(6);
    $quantity = new Number(['name' => 'Quantity', 'handle' => 'quantity' . $suffix, 'defaultValue' => 10]);
    expect(Craft::$app->getFields()->saveField($quantity))->toBeTrue();
    $price = new Money(['name' => 'Price', 'handle' => 'price' . $suffix, 'currency' => 'USD', 'defaultValue' => 1500]);
    expect(Craft::$app->getFields()->saveField($price))->toBeTrue();

    $featured = new Lightswitch(['name' => 'Featured', 'handle' => 'featured' . $suffix, 'default' => true]);
    expect(Craft::$app->getFields()->saveField($featured))->toBeTrue();
    $size = new Dropdown(['name' => 'Size', 'handle' => 'size' . $suffix, 'options' => [
        ['label' => 'Small', 'value' => 'small', 'default' => ''],
        ['label' => 'Large', 'value' => 'large', 'default' => '1'],
    ]]);
    expect(Craft::$app->getFields()->saveField($size))->toBeTrue();

    $notes = new PlainText(['name' => 'Notes', 'handle' => 'notes' . $suffix]);
    expect(Craft::$app->getFields()->saveField($notes))->toBeTrue();

    $type = new BlockType(['uid' => StringHelper::UUID(), 'name' => 'Item', 'handle' => 'item' . $suffix]);
    $layout = new FieldLayout(['uid' => StringHelper::UUID(), 'type' => Block::class]);
    $tab = new FieldLayoutTab(['uid' => StringHelper::UUID(), 'name' => 'Content', 'layout' => $layout]);
    $quantityPlacement = new CustomField($quantity);
    $quantityPlacement->uid = StringHelper::UUID();
    $pricePlacement = new CustomField($price);
    $pricePlacement->uid = StringHelper::UUID();
    $featuredPlacement = new CustomField($featured);
    $featuredPlacement->uid = StringHelper::UUID();
    $sizePlacement = new CustomField($size);
    $sizePlacement->uid = StringHelper::UUID();
    $notesPlacement = new CustomField($notes);
    $notesPlacement->uid = StringHelper::UUID();
    $tab->setElements([$quantityPlacement, $pricePlacement, $featuredPlacement, $sizePlacement, $notesPlacement]);
    $layout->setTabs([$tab]);
    $type->setFieldLayout($layout);
    expect(Vizy::$plugin->getBlockTypes()->saveBlockType($type))->toBeTrue();


    // Notes only shows while Quantity is empty.
    $type = Vizy::$plugin->getBlockTypes()->getBlockTypeByUid($type->uid);
    $layout = $type->getFieldLayout();
    $notesCondition = Block::createCondition();
    $notesCondition->setFieldLayouts([$layout]);
    $rule = new NumberFieldConditionRule();
    $rule->setFieldUid($quantity->uid);
    $rule->operator = 'empty';
    $notesCondition->setConditionRules([$rule]);
    $layout->getElementByUid($notesPlacement->uid)->setElementCondition($notesCondition);
    // Save the Block Type, as the CP does, so its project config keeps the condition.
    expect(Vizy::$plugin->getBlockTypes()->saveBlockType($type))->toBeTrue();
    (new ReflectionMethod(Vizy::$plugin->getBlockTypes(), '_resetCache'))->invoke(Vizy::$plugin->getBlockTypes());
    $type = Vizy::$plugin->getBlockTypes()->getBlockTypeByUid($type->uid);
    expect($type->getFieldLayout()->getElementByUid($notesPlacement->uid)->getElementCondition())->not->toBeNull();

    $field = new VizyField([
        'name' => 'Defaults Body',
        'handle' => 'defaultsBody' . $suffix,
        'editorConfig' => 'standard',
        'rootContentType' => VizyField::ROOT_CONTENT_RICH,
        'blockTypePickerGroups' => [['name' => 'Content', 'blockTypeUids' => [$type->uid]]],
    ]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    (new ReflectionMethod(Vizy::$plugin->getBlockTypes(), '_resetCache'))
        ->invoke(Vizy::$plugin->getBlockTypes());

    $owner = blockDefaultsOwner($field, $suffix);

    return compact('quantity', 'price', 'featured', 'size', 'notes', 'quantityPlacement', 'pricePlacement', 'featuredPlacement', 'sizePlacement', 'notesPlacement', 'type', 'field', 'owner');
}

function blockDefaultsSave(array $f, array $slots): Entry
{
    $owner = Craft::$app->getElements()->getElementById($f['owner']->id, Entry::class, $f['owner']->siteId);
    $owner->setFieldValue($f['field']->handle, [
        'type' => 'doc',
        'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
        'content' => [['type' => 'vizyBlock', 'attrs' => [
            'blockUid' => 'defaults-block',
            'blockTypeUid' => $f['type']->uid,
            'enabled' => true,
            'fieldSlots' => $slots,
        ]]],
    ]);
    expect(Craft::$app->getElements()->saveElement($owner))->toBeTrue(json_encode($owner->getErrors()));

    return Craft::$app->getElements()->getElementById($f['owner']->id, Entry::class, $f['owner']->siteId);
}

/** The stored slots and the values Twig, GraphQL and PHP read for the saved Block. */
function blockDefaultsRead(array $f, Entry $owner): array
{
    $document = $owner->getFieldValue($f['field']->handle);
    $block = $document->findBlock('defaults-block');
    $element = $document->blockElement($block);

    return [
        'stored' => [$block->rawFieldValue($f['quantityPlacement']->uid), $block->rawFieldValue($f['pricePlacement']->uid)],
        'read' => [$element->getFieldValue($f['quantity']->handle), $element->getFieldValue($f['price']->handle)?->getAmount()],
    ];
}

it('reads a cleared Block field with a Default Value as empty', function() {
    $f = blockDefaultsFixture();
    $owner = blockDefaultsSave($f, [$f['quantityPlacement']->uid => null, $f['pricePlacement']->uid => null]);

    expect(blockDefaultsRead($f, $owner))->toBe(['stored' => [null, null], 'read' => [null, null]]);
});

it('shows a cleared Block field with a Default Value as empty in the control panel', function() {
    $f = blockDefaultsFixture();
    $owner = blockDefaultsSave($f, [$f['quantityPlacement']->uid => null, $f['pricePlacement']->uid => null]);
    $block = $owner->getFieldValue($f['field']->handle)->toArray()['content'][0];
    WebControllerHarness::beginWebRequest();

    $context = Vizy::$plugin->getEditorContexts()->issue($owner, $f['field']);
    $result = Vizy::$plugin->getFieldLayoutForms()->renderInitial($context, $owner, $f['field'], $block, ['kind' => 'root']);
    expect($result['ok'])->toBeTrue(json_encode($result));
    expect(preg_match('/<input[^>]*name="[^"]*\[' . $f['quantity']->handle . '\]\[value\]"[^>]*>/', $result['data']['html'], $input))->toBe(1);

    expect($input[0])->not->toContain('value="10"');
});

it('still gives a new Block’s untouched fields their Default Value', function() {
    $f = blockDefaultsFixture();

    // A new Block's untouched fields aren't posted, and the first save stores their defaults.
    $owner = blockDefaultsSave($f, []);
    $read = blockDefaultsRead($f, $owner);

    expect($read['read'])->toBe([10, '1500'])
        ->and($read['stored'][0])->toBe(10);
});

it('still reads other field types’ empty slots as their Default Value', function() {
    $f = blockDefaultsFixture();

    // Only cleared Number, Money and Range fields read as empty. A `null` slot for other field types,
    // such as one upgraded from Vizy 3, keeps reading its default.
    $owner = blockDefaultsSave($f, [$f['featuredPlacement']->uid => null, $f['sizePlacement']->uid => null]);
    $document = $owner->getFieldValue($f['field']->handle);
    $block = $document->findBlock('defaults-block');
    $element = $document->blockElement($block);

    expect([$block->rawFieldValue($f['featuredPlacement']->uid), $block->rawFieldValue($f['sizePlacement']->uid)])->toBe([null, null])
        ->and($element->getFieldValue($f['featured']->handle))->toBeTrue()
        ->and($element->getFieldValue($f['size']->handle)->value)->toBe('large');
});

it('keeps an edit to a field shown only while a cleared Number field is empty', function(string $route) {
    if ($route === 'mcp' && !interface_exists(\craft\base\McpOutputFieldInterface::class)) {
        $this->markTestSkipped('MCP saves need Craft 5.12.1 or later.');
    }

    $f = blockDefaultsFixture();
    $owner = blockDefaultsSave($f, [$f['quantityPlacement']->uid => null, $f['notesPlacement']->uid => 'Stored note']);
    $admin = AssetSpikeFixture::ensureAdminUser();
    $document = $owner->getFieldValue($f['field']->handle)->toArray();
    $document['content'][0]['attrs']['fieldSlots'][$f['notesPlacement']->uid] = 'Edited note';

    // The control panel shows Notes, because Quantity reads as empty. Saving must agree.
    if ($route === 'cp') {
        $document['attrs']['_storageToken'] = Vizy::$plugin->getContentVersions()->issue($owner, $f['field']);
        WebControllerHarness::beginWebRequest(['fields' => [$f['field']->handle => Json::encode($document)]]);

        try {
            $owner->setFieldValuesFromRequest('fields');
            expect(Craft::$app->getElements()->saveElement($owner))->toBeTrue(json_encode($owner->getErrors()));
        } finally {
            WebControllerHarness::endWebRequest();
        }
    } else {
        $controller = Craft::$app->controller;
        Craft::$app->controller = new McpController('mcp', Craft::$app);

        try {
            Craft::$app->get('mcp')->getElementAdapterRegistry()->find('entries')->update($owner, [], [$f['field']->handle => $document], $admin);
        } finally {
            Craft::$app->controller = $controller;
        }
    }

    Vizy::$plugin->getContentBaselines()->clear();
    $saved = Craft::$app->getElements()->getElementById($f['owner']->id, Entry::class, $f['owner']->siteId);
    $block = $saved->getFieldValue($f['field']->handle)->findBlock('defaults-block');

    expect($block->rawFieldValue($f['notesPlacement']->uid))->toBe('Edited note')
        ->and($block->rawFieldValue($f['quantityPlacement']->uid))->toBeNull();
})->with(['control panel' => ['cp'], 'MCP' => ['mcp']]);
