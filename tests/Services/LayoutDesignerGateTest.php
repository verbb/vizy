<?php

declare(strict_types=1);

use craft\elements\User;
use craft\helpers\Json;
use Tests\Support\WebControllerHarness;
use verbb\vizy\Vizy;
use verbb\vizy\controllers\FieldController;
use yii\web\ForbiddenHttpException;
use yii\web\MethodNotAllowedHttpException;
use yii\web\Response;

afterEach(function() {
    WebControllerHarness::endWebRequest();
});

function runLayoutDesigner(array $body, string $method = 'POST', bool $ensureAdmin = true): Response
{
    WebControllerHarness::beginWebRequest($body, 'vizy/field/layout-designer', $ensureAdmin);

    try {
        $_SERVER['REQUEST_METHOD'] = $method;
        Craft::$app->getRequest()->setIsCpRequest(true);
        $controller = new FieldController('field', Vizy::$plugin);
        $controller->request = Craft::$app->getRequest();
        $controller->response = Craft::$app->getResponse();

        /** @var Response $response */
        $response = $controller->runAction('layout-designer');

        return $response;
    } finally {
        WebControllerHarness::endWebRequest();
    }
}

it('renders the block type layout designer for an admin POST', function() {
    $response = runLayoutDesigner([
        'blockTypeId' => 'type-1',
        'layout' => Json::encode(['tabs' => []]),
    ]);

    expect($response->data)->toHaveKeys(['html', 'headHtml', 'footHtml'])
        ->and((string)$response->data['html'])->not->toBe('');
});

it('rejects the block type layout designer over GET', function() {
    expect(fn() => runLayoutDesigner(['blockTypeId' => 'type-1'], 'GET'))
        ->toThrow(MethodNotAllowedHttpException::class);
});

it('rejects the block type layout designer for non-admins', function() {
    $admin = Craft::$app->getUser()->getIdentity();
    Craft::$app->getUser()->setIdentity(new User(['id' => 98768, 'admin' => false]));

    try {
        expect(fn() => runLayoutDesigner(['blockTypeId' => 'type-1'], 'POST', false))
            ->toThrow(ForbiddenHttpException::class);
    } finally {
        Craft::$app->getUser()->setIdentity($admin);
    }
});
