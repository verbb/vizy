<?php

declare(strict_types=1);

namespace Tests\Support\Performance;

use craft\helpers\Json;
use RuntimeException;
use Tests\Support\BootstrapTemplates;

/**
 * Structural Hosted Vizy metrics stay deterministic in CI. Wall-clock and
 * browser-memory figures remain profiling outputs because machine load and the
 * installed Craft field catalog make absolute thresholds misleading.
 */
final class HostedVizyBudgetMetrics
{
    /**
     * @return array{
     *   bytes:int,
     *   hostedEditors:int,
     *   bootstrapTemplates:int,
     *   bootstrapEditorCalls:int,
     *   manifestHashes:list<string>
     * }
     */
    public static function fromHtml(string $html): array
    {
        preg_match_all(
            '/<vizy-editor\b[^>]*\bdata-vizy-hosted(?:\s|=|>)/',
            $html,
            $hostedMatches,
        );
        $bootstrapBodies = BootstrapTemplates::all($html);

        $manifestHashes = [];
        foreach ($bootstrapBodies as $encoded) {
            $bootstrap = Json::decode((string)$encoded);
            $hash = $bootstrap['manifest']['hash'] ?? null;
            if (!is_string($hash) || $hash === '') {
                throw new RuntimeException('Hosted bootstrap is missing manifest.hash.');
            }
            $manifestHashes[] = $hash;
        }

        return [
            'bytes' => strlen($html),
            'hostedEditors' => count($hostedMatches[0] ?? []),
            'bootstrapTemplates' => count($bootstrapBodies),
            'bootstrapEditorCalls' => substr_count($html, 'bootstrapEditor('),
            'manifestHashes' => $manifestHashes,
        ];
    }
}
