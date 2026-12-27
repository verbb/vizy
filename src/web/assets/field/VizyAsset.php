<?php
namespace verbb\vizy\web\assets\field;

use verbb\vizy\helpers\ViteManifest;

use Craft;
use craft\base\ElementInterface;
use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset;
use craft\web\View;

use verbb\base\web\assets\cp\CpAsset as VerbbCpAsset;

class VizyAsset extends AssetBundle
{
    // Public Methods
    // =========================================================================

    public function init(): void
    {
        $this->sourcePath = __DIR__ . '/dist/';

        $assets = ViteManifest::assets($this->sourcePath . 'manifest.json', 'field/src/ts/vizy.ts');

        $this->js = [$assets['js']];
        $this->css = $assets['css'];
        $this->jsOptions = ['type' => 'module'];

        $this->depends = [
            VerbbCpAsset::class,
            CpAsset::class,
        ];

        parent::init();
    }

    public function registerAssetFiles($view): void
    {
        parent::registerAssetFiles($view);

        if ($view instanceof View) {
            $this->_registerRefHandles($view);

            $view->registerTranslations('vizy', [
                'Link to the current site',
                'Uploads completed.',
                'Images in this paste were omitted. Add them separately using an image-enabled field.',
                'This paste includes unresolved Google Docs suggestions. Resolve them in Google Docs before copying the final text.',
                'Google Docs footnotes were omitted from this paste. Add them separately.',
                'Resolve tracked changes in Word before pasting into a plain-text field. Word’s plain text can include deleted revisions.',
                'Word cross-references were pasted as static text. Check their wording and recreate any links in Vizy.',
                'Word equations may be omitted or lose their structure in this paste. Check them against the source.',
                'Some files could not be uploaded. Your content is saved. Retry the uploads or contact your administrator.',
                'Files will finish uploading when you publish this draft.',
                'Your content is saved, but file uploads are still pending.',
                'Retry uploads',
                'Waiting for a pasted block to finish loading before saving.',
                'Characters: {count}',
                'Characters: {count} / {limit}',
                'Words: {count}',
                'Text style',
                'Text colour',
                'Background colour',
                'Font family',
                'Font size',
                'Line height',
                'Default',
                'Reset',
                'Cancel',
                'Apply',
                'Ruby text',
                'Annotation',
                'Enter the reading guide shown above the selected text.',
                'Remove',
                'Emoji',
                'Search emoji',
                'Emoji results',
                'No emoji found.',
                'Find and replace',
                'Find',
                'Replace with',
                'Match case',
                'Whole words',
                'Regular expression',
                '{current} of {total}',
                'No matches.',
                'This replacement exceeds the field’s character limit. Use shorter replacement text.',
                'Previous',
                'Next',
                'Replace',
                'Replace all',
                'Close',
            ]);
        }
    }


    // Private Methods
    // =========================================================================

    private function _registerRefHandles(View $view): void
    {
        $refHandles = [];

        foreach (Craft::$app->getElements()->getAllElementTypes() as $elementType) {
            if ($elementType::isLocalized() && ($refHandle = $elementType::refHandle()) !== null) {
                $refHandles[] = $refHandle;
            }
        }

        $view->registerJsWithVars(fn($refHandles) => <<<JS
            window.VizyLocalizedRefHandles = $refHandles;
        JS, [$refHandles], View::POS_END);
    }
}
