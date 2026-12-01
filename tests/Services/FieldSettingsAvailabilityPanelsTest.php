<?php

declare(strict_types=1);

use craft\elements\Entry;
use craft\elements\User;
use craft\elements\conditions\TitleConditionRule;
use Tests\Support\WebControllerHarness;
use verbb\vizy\controllers\FieldController;
use verbb\vizy\fields\VizyField;
use verbb\vizy\models\BlockType;
use verbb\vizy\services\BlockTypes;
use verbb\vizy\Vizy;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\MethodNotAllowedHttpException;
use yii\web\Response;

const AVAILABILITY_ALPHA = '61616161-6161-4161-8161-616161616161';
const AVAILABILITY_BETA = '62626262-6262-4262-8262-626262626262';
const AVAILABILITY_GAMMA = '63636363-6363-4363-8363-636363636363';
const AVAILABILITY_NAMESPACE = 'types[verbb\vizy\fields\VizyField]';

afterEach(function() {
    WebControllerHarness::endWebRequest();
});

/**
 * Runs the callback against a catalogue of three global Block Types, so the full suite's other
 * Block Types don't enter the count.
 */
function withAvailabilityCatalogue(Closure $callback): mixed
{
    $types = [];

    foreach ([AVAILABILITY_ALPHA => 'Alpha', AVAILABILITY_BETA => 'Beta', AVAILABILITY_GAMMA => 'Gamma'] as $uid => $name) {
        $type = new BlockType();
        $type->uid = $uid;
        $type->name = $name;
        $type->handle = strtolower($name);
        $types[$uid] = $type;
    }

    $original = Vizy::$plugin->getBlockTypes();
    $catalogue = new BlockTypes();
    (new ReflectionProperty($catalogue, 'all'))->setValue($catalogue, array_values($types));
    (new ReflectionProperty($catalogue, 'byUid'))->setValue($catalogue, $types);
    Vizy::$plugin->set('blockTypes', $catalogue);

    try {
        return $callback();
    } finally {
        Vizy::$plugin->set('blockTypes', $original);
    }
}

function availabilitySettingsField(): VizyField
{
    $condition = Entry::createCondition();
    $rule = new TitleConditionRule();
    $rule->value = 'Stored alpha rule';
    $condition->setConditionRules([$rule]);

    return new VizyField([
        'name' => 'Availability',
        'handle' => 'availabilityPanels',
        'blockTypePickerGroups' => [[
            'name' => 'Content',
            'blockTypeUids' => [AVAILABILITY_ALPHA],
        ]],
        'blockTypeAvailabilityConditions' => [
            AVAILABILITY_ALPHA => ['elementCondition' => $condition->getConfig()],
        ],
    ]);
}

function renderAvailabilitySettings(VizyField $field): string
{
    return WebControllerHarness::withWebRequest([], 'fields/edit', static fn(): string => Craft::$app->getView()->namespaceInputs(
        static fn(): string => (string)$field->getSettingsHtml(),
        AVAILABILITY_NAMESPACE,
    ));
}

/**
 * Craft gives each field wrapper a random ID, and the condition builder's action URL depends on the
 * harness request (CP or not, and the site state earlier tests leave). Everything else must match.
 */
function normalizeAvailabilityPanel(string $html): string
{
    $html = preg_replace('/\bfield\d+\b/', 'field', $html);

    return trim((string)preg_replace('/hx-post="[^"]*"/', 'hx-post=""', $html));
}

function runAvailabilityPanel(array $body, string $method = 'POST', bool $ensureAdmin = true): Response
{
    WebControllerHarness::beginWebRequest($body, 'vizy/field/availability-panel', $ensureAdmin);

    try {
        $_SERVER['REQUEST_METHOD'] = $method;
        Craft::$app->getRequest()->setIsCpRequest(true);
        $controller = new FieldController('field', Vizy::$plugin);
        $controller->request = Craft::$app->getRequest();
        $controller->response = Craft::$app->getResponse();

        /** @var Response $response */
        $response = $controller->runAction('availability-panel');

        return $response;
    } finally {
        WebControllerHarness::endWebRequest();
    }
}

it('renders availability conditions only for Block Types the field uses', function() {
    $html = withAvailabilityCatalogue(static fn(): string => renderAvailabilitySettings(availabilitySettingsField()));

    expect(substr_count($html, 'data-vizy-block-availability-panel='))->toBe(1)
        ->and($html)->toContain('data-vizy-block-availability-panel="' . AVAILABILITY_ALPHA . '"')
        ->and($html)->not->toContain('data-vizy-block-availability-panel="' . AVAILABILITY_BETA . '"')
        // The stored rule is still rendered, so saving the form keeps it.
        ->and($html)->toContain('Stored alpha rule')
        // Every Block Type can still be picked, and its panel is fetched from this namespace.
        ->and($html)->toContain(AVAILABILITY_GAMMA)
        ->and(preg_match('/data-availability-namespace="([^"]*)"/', $html, $match))->toBe(1)
        ->and(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5))->toBe(AVAILABILITY_NAMESPACE);
});

it('renders the availability conditions for a Block Type picked before the field is saved', function() {
    [$response, $eager] = withAvailabilityCatalogue(static function(): array {
        $response = runAvailabilityPanel(['uid' => AVAILABILITY_BETA, 'namespace' => AVAILABILITY_NAMESPACE]);

        // The same Block Type once the field uses it, rendered with the settings page.
        $field = availabilitySettingsField();
        $field->blockTypePickerGroups[0]['blockTypeUids'][] = AVAILABILITY_BETA;
        $page = renderAvailabilitySettings($field);
        preg_match('/<pk-dialog\b[^>]*data-vizy-block-availability-panel="' . AVAILABILITY_BETA . '".*?<\/pk-dialog>/s', $page, $match);

        return [$response, $match[0] ?? null];
    });
    $html = (string)$response->data['html'];

    expect($response->data)->toHaveKeys(['html', 'headHtml', 'bodyHtml'])
        ->and($html)->toContain('data-vizy-block-availability-panel="' . AVAILABILITY_BETA . '"')
        ->and($html)->toContain('label="Beta availability"')
        ->and($html)->toContain('name="types[verbb\vizy\fields\VizyField][blockTypeAvailabilityConditions][' . AVAILABILITY_BETA . '][elementCondition]')
        ->and($html)->toContain('name="types[verbb\vizy\fields\VizyField][blockTypeAvailabilityConditions][' . AVAILABILITY_BETA . '][userCondition]')
        // Craft's builder scripts come back separately, for the page to run once the panel is in.
        ->and((string)$response->data['bodyHtml'])->toContain('htmx.process')
        ->and($eager)->not->toBeNull()
        ->and(normalizeAvailabilityPanel($html))->toBe(normalizeAvailabilityPanel((string)$eager));
});

it('refuses availability panels for unknown Block Types and unsafe namespaces', function() {
    withAvailabilityCatalogue(static function(): void {
        expect(fn() => runAvailabilityPanel(['uid' => '69696969-6969-4969-8969-696969696969', 'namespace' => AVAILABILITY_NAMESPACE]))
            ->toThrow(BadRequestHttpException::class)
            ->and(fn() => runAvailabilityPanel(['uid' => 'not-a-uid', 'namespace' => AVAILABILITY_NAMESPACE]))
            ->toThrow(BadRequestHttpException::class)
            ->and(fn() => runAvailabilityPanel(['uid' => AVAILABILITY_BETA, 'namespace' => 'types"><script>']))
            ->toThrow(BadRequestHttpException::class);
    });
});

it('only renders availability panels for an admin POST', function() {
    withAvailabilityCatalogue(static function(): void {
        expect(fn() => runAvailabilityPanel(['uid' => AVAILABILITY_BETA], 'GET'))
            ->toThrow(MethodNotAllowedHttpException::class);

        $admin = Craft::$app->getUser()->getIdentity();
        Craft::$app->getUser()->setIdentity(new User(['id' => 98769, 'admin' => false]));

        try {
            expect(fn() => runAvailabilityPanel(['uid' => AVAILABILITY_BETA], 'POST', false))
                ->toThrow(ForbiddenHttpException::class);
        } finally {
            Craft::$app->getUser()->setIdentity($admin);
        }
    });
});
