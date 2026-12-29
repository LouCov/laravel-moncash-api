<?php

namespace LouCov\LaravelMonCashApi\Console;

use Illuminate\Console\Command;
use LouCov\LaravelMonCashApi\Authentication;
use LouCov\LaravelMonCashApi\Exceptions\MoncashException;
use LouCov\LaravelMonCashApi\Support\Config;

/**
 * Diagnose the MonCash configuration and gateway availability by requesting
 * a fresh OAuth access token. The token itself is never printed.
 */
class HealthCommand extends Command
{
    protected $signature = 'moncash:health
                            {--json : Output the result as JSON}';

    protected $description = 'Check the MonCash configuration and that the gateway issues an access token.';

    public function handle(Config $config, Authentication $auth): int
    {
        $report = [
            'environment'   => null,
            'api_base_url'  => null,
            'ok'            => false,
            'duration_ms'   => null,
            'error'         => null,
            'http_status'   => null,
            'retryable'     => null,
            'context'       => [],
            'warnings'      => [],
        ];

        $startedAt = hrtime(true);

        try {
            $report['environment'] = $config->environmentName();
            $report['api_base_url'] = $config->apiBaseUrl();

            if ($config->isSandbox() && $this->laravel->environment('production')) {
                $report['warnings'][] = 'Sandbox mode is enabled while APP_ENV=production.';
            }

            if ($config->needsSandboxMigration()) {
                $report['warnings'][] = 'Legacy MonCash configuration detected. Live requests are blocked.';
            }

            $config->assertEnvironmentIsAllowed();
            $config->redirectPrefix();
            $config->gatewayTimezone();
            $auth->probeAccessToken();
            $report['ok'] = true;
        } catch (MoncashException $e) {
            $report['error'] = $e->getMessage();
            $report['http_status'] = $e->statusCode();
            $report['retryable'] = $e->isRetryable();
            $report['context'] = $e->context();
        }

        $report['duration_ms'] = (int) round((hrtime(true) - $startedAt) / 1_000_000);

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return $report['ok'] ? self::SUCCESS : self::FAILURE;
        }

        $this->components->twoColumnDetail('Environment', (string) ($report['environment'] ?? '—'));
        $this->components->twoColumnDetail('API base URL', (string) ($report['api_base_url'] ?? '—'));
        $this->components->twoColumnDetail('Duration', $report['duration_ms'] . ' ms');

        foreach ($report['warnings'] as $warning) {
            $this->components->warn($warning);
        }

        if ($report['ok']) {
            $this->components->info('MonCash OAuth access token obtained successfully.');

            return self::SUCCESS;
        }

        $this->components->error('MonCash health check failed: ' . $report['error']);

        if ($report['http_status'] !== null) {
            $this->components->twoColumnDetail('HTTP status', (string) $report['http_status']);
        }

        $this->components->twoColumnDetail(
            'Likely cause',
            $report['retryable'] ? 'Gateway outage / network (retry later)' : 'Configuration or credentials',
        );

        if ($report['context'] !== []) {
            $this->line((string) json_encode($report['context'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }

        return self::FAILURE;
    }
}
