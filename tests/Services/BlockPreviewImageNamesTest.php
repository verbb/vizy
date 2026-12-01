<?php

declare(strict_types=1);

use craft\helpers\FileHelper;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use Tests\Support\WebControllerHarness;
use verbb\vizy\controllers\BlockTypesController;
use verbb\vizy\elements\Block;
use verbb\vizy\models\BlockType;
use verbb\vizy\services\BlockTypes;
use verbb\vizy\Vizy;
use yii\web\Response;

afterEach(function() {
    WebControllerHarness::endWebRequest();
});

/**
 * Points the preview images folder at a temporary one holding the given files.
 */
function withPreviewImageFiles(array $files, Closure $callback): mixed
{
    $dir = Craft::$app->getPath()->getTempPath() . '/vizy-preview-names-' . StringHelper::UUID();
    $png = (string)base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');

    foreach ($files as $file) {
        FileHelper::createDirectory(dirname($dir . '/' . $file));
        file_put_contents($dir . '/' . $file, $png);
    }

    $settings = Vizy::$plugin->getSettings();
    $previous = $settings->blockPreviewImagesPath;
    $settings->blockPreviewImagesPath = $dir;
    Vizy::$plugin->getBlockPreviewImages()->resetCache();

    try {
        return $callback();
    } finally {
        $settings->blockPreviewImagesPath = $previous;
        Vizy::$plugin->getBlockPreviewImages()->resetCache();
        FileHelper::removeDirectory($dir);
    }
}

function storedPreviewImage(BlockType $type): mixed
{
    return Craft::$app->getProjectConfig()->get(BlockTypes::PROJECT_CONFIG_PATH . '.' . $type->uid . '.previewImage');
}

function savePreviewImageFromPost(BlockType $type, string $previewImage): Response
{
    $body = [
        'uid' => $type->uid,
        'name' => $type->name,
        'handle' => $type->handle,
        'previewImage' => $previewImage,
        'fieldLayout' => '',
    ];
    WebControllerHarness::beginWebRequest($body, 'vizy/block-types/save');

    try {
        Craft::$app->getRequest()->setIsCpRequest(true);
        $controller = new BlockTypesController('block-types', Vizy::$plugin);
        $controller->request = Craft::$app->getRequest();
        $controller->response = Craft::$app->getResponse();

        /** @var Response $response */
        $response = $controller->runAction('save');

        return $response;
    } finally {
        WebControllerHarness::endWebRequest();
    }
}

it('offers only preview images the plugin can store, whatever their extension’s case', function() {
    withPreviewImageFiles([
        'hero.png',
        // Not `Hero.PNG`, which is the same file on a case-insensitive file system.
        'Banner.PNG',
        'c038 hero.png',
        'c038(1).png',
        'marketing/promo.JPG',
        'Call to action/cta.png',
    ], static function(): void {
        $previews = Vizy::$plugin->getBlockPreviewImages();
        $values = array_column($previews->getCatalog(), 'value');

        expect($values)->toBe(['Banner.PNG', 'hero.png', 'marketing/promo.JPG']);

        // Everything listed can be previewed and saved.
        foreach ($values as $value) {
            expect($previews->resolveAbsolutePath($value))->not->toBeNull()
                ->and(BlockType::normalizePreviewImage($value))->toBe($value);
        }
    });
});

it('reports a preview image that can’t be stored instead of clearing the saved one', function() {
    $service = Vizy::$plugin->getBlockTypes();
    $type = new BlockType([
        'uid' => StringHelper::UUID(),
        'name' => 'Preview',
        'handle' => 'preview' . StringHelper::randomString(5),
        'previewImage' => 'hero.png',
    ]);
    $layout = new FieldLayout(['uid' => StringHelper::UUID(), 'type' => Block::class]);
    $layout->setTabs([]);
    $type->setFieldLayout($layout);

    expect($service->saveBlockType($type))->toBeTrue();

    try {
        withPreviewImageFiles(['hero.png', 'c038 hero.png', 'other.png'], static function() use ($service, $type): void {
            $response = savePreviewImageFromPost($type, 'c038 hero.png');

            expect($response->getStatusCode())->toBe(400)
                ->and($response->data['errors']['previewImage'][0] ?? null)->toContain('c038 hero.png')
                ->and(storedPreviewImage($type))->toBe('hero.png');

            // Valid choices and clearing the image still save.
            expect(savePreviewImageFromPost($type, '/other.png')->getStatusCode())->toBe(200)
                ->and(storedPreviewImage($type))->toBe('other.png')
                ->and(savePreviewImageFromPost($type, '')->getStatusCode())->toBe(200)
                ->and(storedPreviewImage($type))->toBeNull();
        });
    } finally {
        $service->deleteBlockType($service->getBlockTypeByUid($type->uid) ?? $type, true);
    }
});
