<?php
/*
 * SPDX-FileCopyrightText: 2026 Thomas Vincent <thomasvincent@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * This file is part of plugin_casc, a plugin for Cacti.
 * https://github.com/somethingwithproof/plugin_casc
 *
 * This program is free software; you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the Free
 * Software Foundation; either version 2 of the License, or (at your option)
 * any later version.
 *
 * This program is distributed in the hope that it will be useful, but WITHOUT
 * ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or
 * FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for
 * more details.
 */

declare(strict_types=1);

namespace Somethingwithproof\Casc\Tests\Unit;

use Somethingwithproof\Casc\Codec\CascCodec;
use Somethingwithproof\Casc\Engine\CascService;
use Somethingwithproof\Casc\Extension\PluginProviderDescriptor;
use Somethingwithproof\Casc\Extension\ProviderRegistry;
use Somethingwithproof\Casc\Metrics\CascMetricsCollector;
use Somethingwithproof\Casc\Repository\InMemoryStateRepository;
use Somethingwithproof\Casc\Secret\SecretResolver;
use Somethingwithproof\Casc\Settings;

beforeEach(function () {
		$this->tempDir             = sys_get_temp_dir() . '/casc_metrics_test_' . bin2hex(random_bytes(6));
		$GLOBALS['__casc_log']     = [];
		$GLOBALS['__casc_mock']    = [];
		$GLOBALS['__casc_options'] = [];
		mkdir($this->tempDir, 0700, true);
	});

afterEach(function () {
		$GLOBALS['__casc_mock']    = [];
		$GLOBALS['__casc_options'] = [];

		if ($this->tempDir !== '' && is_dir($this->tempDir)) {
			foreach (glob($this->tempDir . '/*') ?: [] as $file) {
				@unlink($file);
			}
			@rmdir($this->tempDir);
		}
	});

it('collect emits expected metrics with zero secrets', function () {
		$repo     = new InMemoryStateRepository();
		$registry = new ProviderRegistry();
		$registry->register(new PluginProviderDescriptor(
			'smokeping',
			'1',
			static fn (array $o): array => [],
			static fn (array $c): array => [],
			static fn (array $c, array $o): array => [],
			static fn (array $c, string $h, array $o): array => ['ok' => true]
		));

		$service  = new CascService($repo, new SecretResolver(), $registry);
		$baseline = $this->tempDir . '/baseline.yaml';
		file_put_contents($baseline, <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
spec:
  settings:
    values:
      poller_interval: 60
  sites:
    - name: sjc1
      city: San Jose
YAML);

		$doc  = CascCodec::parse(CascCodec::YAML, (string) file_get_contents($baseline));
		$plan = $service->plan($doc, [], 'admin', true);

		$settings  = new Settings(['/run/cacti-secrets', '/etc/cacti/secrets'], $baseline, false);
		$collector = new CascMetricsCollector(
			static fn (): CascService => $service,
			static fn (): Settings => $settings
		);

		// Before apply: 1 provider, 2 drift items, 2 last plan actions, 0 apply ms, 0 errors, 2 secret dirs.
		$before = $collector->collect();
		expect($before['providers_registered'])->toBe(1);
		expect($before['drift_items'])->toBe(2);
		expect($before['last_plan_actions'])->toBe(2);
		expect($before['last_apply_ms'])->toBe(0);
		expect($before['validation_errors'])->toBe(0);
		expect($before['secret_dirs_configured'])->toBe(2);

		$lineBefore = $collector->collectFormatted();
		expect($lineBefore)->toBe('providers_registered:1 drift_items:2 last_plan_actions:2 last_apply_ms:0 validation_errors:0 secret_dirs_configured:2');
		expect($lineBefore)->not->toContain('/run/cacti-secrets');
		expect($lineBefore)->not->toContain($baseline);

		// Apply plan: drift drops to 0 and last_apply_ms is recorded in audit summary_json.
		$apply = $service->apply($doc, $plan->planHash, 'admin', 'cli');
		expect($apply->succeeded)->toBeTrue();

		$after = $collector->collect();
		expect($after['drift_items'])->toBe(0);
		expect($after['last_apply_ms'])->toBeInt();
		expect($after['last_apply_ms'])->toBeGreaterThanOrEqual(0);
		expect($collector->collectFormatted('providers_registered'))->toBe('1');
		expect($collector->collectFormatted('unknown_metric'))->toBe('U');
	});

it('collect handles missing baseline parse errors validation errors and exceptions', function () {
		$repo    = new InMemoryStateRepository();
		$service = new CascService($repo, new SecretResolver());

		// No baseline configured -> 0 drift, 0 validation errors.
		$emptyCollector = new CascMetricsCollector(
			static fn (): CascService => $service,
			static fn (): Settings => new Settings([], '', false)
		);
		expect($emptyCollector->collectFormatted())->toBe('providers_registered:0 drift_items:0 last_plan_actions:0 last_apply_ms:0 validation_errors:0 secret_dirs_configured:0');

		// Missing baseline file -> drift_items:U validation_errors:U while unaffected metrics remain numeric.
		$missingPath      = $this->tempDir . '/missing.yaml';
		$missingCollector = new CascMetricsCollector(
			static fn (): CascService => $service,
			static fn (): Settings => new Settings(['/run/secrets'], $missingPath, false)
		);
		$missing = $missingCollector->collect();
		expect($missing['drift_items'])->toBe('U');
		expect($missing['validation_errors'])->toBe('U');
		expect($missing['secret_dirs_configured'])->toBe(1);
		expect($missing['providers_registered'])->toBe(0);

		// Corrupt baseline syntax -> drift_items:U, validation_errors >= 1.
		$badSyntax = $this->tempDir . '/corrupt.yaml';
		file_put_contents($badSyntax, "apiVersion: wrong\nkind: Invalid\n");
		$corruptCollector = new CascMetricsCollector(
			static fn (): CascService => $service,
			static fn (): Settings => new Settings([], $badSyntax, false)
		);
		$corrupt = $corruptCollector->collect();
		expect($corrupt['drift_items'])->toBe('U');
		expect((int) $corrupt['validation_errors'])->toBeGreaterThanOrEqual(1);

		// Cross-parameter validation error -> drift_items:U, validation_errors >= 1.
		$invalidBaseline = $this->tempDir . '/invalid_snmp.yaml';
		file_put_contents($invalidBaseline, <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
spec:
  devices:
    - key: bad-v3
      hostname: 10.0.0.1
      description: Bad V3
      snmpVersion: 3
YAML);
		$invalidCollector = new CascMetricsCollector(
			static fn (): CascService => $service,
			static fn (): Settings => new Settings([], $invalidBaseline, false)
		);
		$invalid = $invalidCollector->collect();
		expect($invalid['drift_items'])->toBe('U');
		expect((int) $invalid['validation_errors'])->toBeGreaterThanOrEqual(1);

		// Unsupported PHP floor -> every field returns U.
		$oldPhpCollector = new CascMetricsCollector(
			static fn (): CascService => $service,
			static fn (): Settings => new Settings([], '', false),
			'8.1.34'
		);
		expect($oldPhpCollector->collectFormatted())->toBe('providers_registered:U drift_items:U last_plan_actions:U last_apply_ms:U validation_errors:U secret_dirs_configured:U');
		expect($oldPhpCollector->collectFormatted('providers_registered'))->toBe('U');

		// Exception during collection -> every field returns U and no secret leaks.
		$failingCollector = new CascMetricsCollector(
			static function (): CascService {
				throw new \RuntimeException('db connection lost: password=topsecret');
			},
			static fn (): Settings => new Settings([], '', false)
		);
		$failingLine = $failingCollector->collectFormatted();
		expect($failingLine)->toBe('providers_registered:U drift_items:U last_plan_actions:U last_apply_ms:U validation_errors:U secret_dirs_configured:U');
		expect($failingLine)->not->toContain('topsecret');
		expect($GLOBALS['__casc_log'])->not->toBeEmpty();
		expect($GLOBALS['__casc_log'][0]['message'])->not->toContain('topsecret');

		// Format sanitizes negative or non-integer values to U.
		$sanitized = CascMetricsCollector::format([
			'providers_registered'   => -5,
			'drift_items'            => 'malicious:secret',
			'last_plan_actions'      => 4,
			'last_apply_ms'          => 12,
			'validation_errors'      => 0,
			'secret_dirs_configured' => 1,
		]);
		expect($sanitized)->toBe('providers_registered:U drift_items:U last_plan_actions:4 last_apply_ms:12 validation_errors:0 secret_dirs_configured:1');
	});

it('script server entry point emits valid cacti telemetry line', function () {
		$GLOBALS['__casc_options']['casc_secret_dirs']   = '/run/secrets:/etc/cacti/secrets';
		$GLOBALS['__casc_options']['casc_baseline_file'] = '';

		$called_by_script_server = true;
		require_once dirname(__DIR__, 2) . '/scripts/ss_casc_stats.php';

		$all = ss_casc_stats();
		expect($all)->toMatch('/^providers_registered:0 drift_items:0 last_plan_actions:0 last_apply_ms:0 validation_errors:0 secret_dirs_configured:2$/');
		expect(ss_casc_stats('secret_dirs_configured'))->toBe('2');
		expect(ss_casc_stats('nonexistent_field'))->toBe('U');
	});
