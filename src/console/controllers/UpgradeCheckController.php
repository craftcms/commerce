<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\commerce\console\controllers;

use Craft;
use craft\commerce\utilities\Commerce6Ready;
use craft\console\Controller;
use craft\helpers\Console;
use craft\helpers\Json;
use yii\console\ExitCode;

/**
 * Reports what needs to be fixed or updated before upgrading to Commerce 6.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.8.0
 */
class UpgradeCheckController extends Controller
{
    /**
     * @var bool Whether to output the report as JSON.
     */
    public bool $asJson = false;

    /**
     * @inheritdoc
     */
    public function options($actionID): array
    {
        $options = parent::options($actionID);
        $options[] = 'asJson';
        return $options;
    }

    /**
     * @inheritdoc
     */
    public function optionAliases(): array
    {
        $aliases = parent::optionAliases();
        $aliases['j'] = 'asJson';
        return $aliases;
    }

    /**
     * Lists what needs to be fixed or updated before upgrading to Commerce 6.
     *
     * Exits with a non-zero code when any check needs attention.
     *
     * @return int
     */
    public function actionIndex(): int
    {
        $checks = Commerce6Ready::checks();
        $manualChecks = Commerce6Ready::manualChecks();
        $failing = array_values(array_filter($checks, fn(array $check) => !$check['ready']));
        $exitCode = empty($failing) ? ExitCode::OK : ExitCode::UNSPECIFIED_ERROR;

        if ($this->asJson) {
            // Give every item the same keys, so consumers don't need to check for them
            foreach ($checks as &$check) {
                $check['items'] = array_map(fn(array $item) => $item + ['url' => null, 'info' => null, 'group' => null], $check['items']);
            }
            unset($check);

            $this->stdout(Json::encode([
                'ready' => empty($failing),
                'checks' => $checks,
                'manualChecks' => $manualChecks,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL);

            return $exitCode;
        }

        $passing = array_filter($checks, fn(array $check) => $check['ready']);

        $this->stdout(PHP_EOL);
        if ($failing) {
            $this->stdout(Craft::t('commerce', '{count, number} of {total, number} checks need attention', ['count' => count($failing), 'total' => count($checks)]) . PHP_EOL, Console::FG_YELLOW, Console::BOLD);
            $this->stdout(Craft::t('commerce', 'Fix these before you upgrade to Commerce 6.') . PHP_EOL . PHP_EOL);
        } else {
            $this->stdout(Craft::t('commerce', 'This site is ready for Commerce 6') . PHP_EOL, Console::FG_GREEN, Console::BOLD);
            $this->stdout(Craft::t('commerce', 'All {total, number} checks pass. Review the items below before you upgrade.', ['total' => count($checks)]) . PHP_EOL . PHP_EOL);
        }

        foreach ([...$failing, ...$passing] as $check) {
            $this->outputCheck($check);
        }

        $this->stdout(Craft::t('commerce', 'Can’t be checked automatically') . PHP_EOL, Console::BOLD);
        foreach ($manualChecks as $note) {
            $this->stdout("  - $note" . PHP_EOL);
        }
        $this->stdout(PHP_EOL);

        return $exitCode;
    }

    private function outputCheck(array $check): void
    {
        if ($check['ready']) {
            $this->stdout('✓ ', Console::FG_GREEN, Console::BOLD);
            $this->stdout($check['label'] . PHP_EOL . PHP_EOL, Console::BOLD);
            return;
        }

        $this->stdout('✗ ', Console::FG_YELLOW, Console::BOLD);
        $this->stdout($check['label'], Console::BOLD);
        $this->stdout(' (' . ($check['items']
            ? Craft::t('commerce', '{count, number} to fix', ['count' => count($check['items'])])
            : Craft::t('commerce', 'Needs attention')) . ')' . PHP_EOL, Console::FG_YELLOW);
        $this->stdout('  ' . $this->markdownToAnsi($check['instructions']) . PHP_EOL);

        $groups = [];
        foreach ($check['items'] as $item) {
            $groups[$item['group'] ?? ''][] = $item;
        }

        foreach ($groups as $group => $items) {
            $this->stdout(PHP_EOL);
            if ($group !== '') {
                $this->stdout("  $group" . PHP_EOL, Console::FG_GREY);
            }
            foreach ($items as $item) {
                $this->stdout("  - {$item['label']}" . PHP_EOL);
                if (!empty($item['info'])) {
                    $this->stdout("    {$item['info']}" . PHP_EOL, Console::FG_CYAN);
                }
                if (!empty($item['url'])) {
                    $this->stdout("    {$item['url']}" . PHP_EOL, Console::FG_GREY);
                }
            }
        }

        $this->stdout(PHP_EOL);
    }
}
