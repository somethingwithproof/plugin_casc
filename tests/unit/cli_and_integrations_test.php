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

use Somethingwithproof\Casc\Cli\CliRunner;
use Somethingwithproof\Casc\Codec\YamlReader;
use Somethingwithproof\Casc\Engine\CascService;
use Somethingwithproof\Casc\Extension\ProviderRegistry;
use Somethingwithproof\Casc\Integration\ApiResources;
use Somethingwithproof\Casc\Integration\DoctorChecks;
use Somethingwithproof\Casc\Integration\McpAbilities;
use Somethingwithproof\Casc\Pages;
use Somethingwithproof\Casc\Repository\InMemoryStateRepository;
use Somethingwithproof\Casc\Schema;
use Somethingwithproof\Casc\Secret\SecretResolver;
use Somethingwithproof\Casc\Settings;

function wm_test_cli_and_integrations_test_assertValidDoctorDescriptor(array $check) {
		foreach (['id', 'plugin', 'category', 'title', 'status', 'message', 'details', 'remediation'] as $key) {
			expect($check)->toHaveKey($key);
		}

		expect($check['id'])->toBeString();
		expect($check['id'])->toStartWith('casc.');
		expect($check['id'])->toMatch('/\A[a-z0-9_.]{1,128}\z/');
		expect($check['plugin'])->toBe('casc');
		expect($check['category'])->toBe('CasC');
		expect($check['title'])->toBeString();
		expect(trim($check['title']))->not->toBe('');
		expect(strlen($check['title']))->toBeLessThanOrEqual(256);
		expect(['ok', 'warn', 'fail', 'info'])->toContain($check['status']);
		expect($check['message'])->toBeString();
		expect(trim($check['message']))->not->toBe('');
		expect(strlen($check['message']))->toBeLessThanOrEqual(2048);
		expect($check['details'])->toBeArray();
		expect(strlen(json_encode($check['details'], JSON_THROW_ON_ERROR)))->toBeLessThanOrEqual(16384);
		expect($check['remediation'])->toBeString();
		expect(strlen($check['remediation']))->toBeLessThanOrEqual(2048);
	}

function wm_test_cli_and_integrations_test_removeTree(string $path) {
		foreach (scandir($path) ?: [] as $entry) {
			if ($entry === '.' || $entry === '..') {
				continue;
			}

			$full = $path . '/' . $entry;

			if (is_link($full) || is_file($full)) {
				@chmod($full, 0600);
				@unlink($full);
			} elseif (is_dir($full)) {
				wm_test_cli_and_integrations_test_removeTree($full);
			}
		}

		@rmdir($path);
	}

beforeEach(function () {
		$this->tempDir          = sys_get_temp_dir() . '/casc_cli_test_' . bin2hex(random_bytes(6));
		$GLOBALS['__casc_mock'] = [];
		$GLOBALS['__casc_options'] = [];
		mkdir($this->tempDir, 0700, true);
	});

afterEach(function () {
		$GLOBALS['__casc_mock']    = [];
		$GLOBALS['__casc_options'] = [];

		if ($this->tempDir !== '' && is_dir($this->tempDir)) {
			wm_test_cli_and_integrations_test_removeTree($this->tempDir);
		}
	});

it('cli export validate plan apply and drift lifecycle', function () {
		$repo                                      = new InMemoryStateRepository();
		$repo->hostTemplates[]                     = ['id' => 1, 'hash' => 'abcdef0123456789abcdef0123456789', 'name' => 'Linux Host', 'class' => ''];
		$repo->templateExports['host_template:1']  = '<cacti><hash_020102abcdef0123456789abcdef0123456789><name>Linux Host</name></hash_020102abcdef0123456789abcdef0123456789></cacti>';

		$service = new CascService($repo, new SecretResolver());
		$cli     = new CliRunner($service);

		// Help and unknown command handling.
		$helpRes = $cli->run(['--help']);
		expect($helpRes['exitCode'])->toBe(0);
		expect($helpRes['stdout'])->toContain('usage:');

		$badCmd = $cli->run(['bogus']);
		expect($badCmd['exitCode'])->toBe(1);
		expect($badCmd['stderr'])->toContain('Unknown command');

		$badOpt = $cli->run(['export', '--format']);
		expect($badOpt['exitCode'])->toBe(1);
		expect($badOpt['stderr'])->toContain('requires a value');

		$badPos = $cli->run(['export', 'positional']);
		expect($badPos['exitCode'])->toBe(1);

		$badFmt = $cli->run(['export', '--format=toml']);
		expect($badFmt['exitCode'])->toBe(1);

		// Export to stdout.
		$stdoutExp = $cli->run(['export', '--format=yaml']);
		expect($stdoutExp['exitCode'])->toBe(0);
		expect($stdoutExp['stdout'])->toContain('apiVersion: cacti.net/v1alpha1');

		// Export with split templates.
		$exportPath = $this->tempDir . '/exported.yaml';
		$tplDir     = $this->tempDir . '/templates';
		$expRes     = $cli->run(['export', '--format=yaml', '--output=' . $exportPath, '--split-templates=' . $tplDir]);

		expect($expRes['exitCode'])->toBe(0);
		expect($exportPath)->toBeFile();
		expect($tplDir . '/linux_host.xml')->toBeFile();

		// Validate exported manifest.
		$valRes = $cli->run(['validate', '--file=' . $exportPath]);
		expect($valRes['exitCode'])->toBe(0);

		// Write desired manifest with a new site and setting.
		$desiredPath = $this->tempDir . '/desired.yaml';
		file_put_contents($desiredPath, <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
metadata:
  name: lab
spec:
  settings:
    values:
      poller_interval: 60
  sites:
    - name: lab-west
      city: Seattle
YAML);

		// Plan returns exit 2 when changes are planned and prints planHash in JSON.
		$planRes = $cli->run(['plan', '--file=' . $desiredPath, '--format=json']);
		expect($planRes['exitCode'])->toBe(2);

		/** @var array{planHash: string, counts: array{create: int}} $planJson */
		$planJson = json_decode($planRes['stdout'], true, 512, JSON_THROW_ON_ERROR);
		expect($planJson['counts']['create'])->toBe(2);
		expect($planJson['planHash'])->toMatch('/^[a-f0-9]{64}$/');

		// Plan text format & unsupported format error.
		$planTextRes = $cli->run(['plan', '--file', $desiredPath, '--format=text', '--prune=sites']);
		expect($planTextRes['exitCode'])->toBe(2);
		expect($cli->run(['plan', '--file=' . $desiredPath, '--format=csv'])['exitCode'])->toBe(1);

		// Drift (nagios) returns exit 1 (WARNING) before apply; JSON drift returns exit 2.
		$driftBefore = $cli->run(['drift', '--file=' . $desiredPath, '--format=nagios']);
		expect($driftBefore['exitCode'])->toBe(1);
		expect($driftBefore['stdout'])->toStartWith('CASC WARNING -');

		$driftJsonBefore = $cli->run(['drift', '--file=' . $desiredPath, '--format=json']);
		expect($driftJsonBefore['exitCode'])->toBe(2);
		expect($cli->run(['drift', '--file=' . $desiredPath, '--format=csv'])['exitCode'])->toBe(1);

		// Apply without --confirm is refused.
		$applyNoConfirm = $cli->run(['apply', '--file=' . $desiredPath]);
		expect($applyNoConfirm['exitCode'])->toBe(1);

		// Apply with confirmed plan hash succeeds.
		$applyOk = $cli->run(['apply', '--file=' . $desiredPath, '--confirm=' . $planJson['planHash']]);
		expect($applyOk['exitCode'])->toBe(0);

		// Drift (nagios) returns exit 0 (OK) after apply.
		$driftAfter = $cli->run(['drift', '--file=' . $desiredPath, '--format=nagios']);
		expect($driftAfter['exitCode'])->toBe(0);
		expect($driftAfter['stdout'])->toStartWith('CASC OK -');

		// Missing file in nagios drift returns exit 3 (UNKNOWN) and JSON returns exit 1.
		$driftUnknown = $cli->run(['drift', '--file=' . $this->tempDir . '/nope.yaml', '--format=nagios']);
		expect($driftUnknown['exitCode'])->toBe(3);
		expect($driftUnknown['stdout'])->toStartWith('CASC UNKNOWN -');
		expect($cli->run(['drift', '--file=' . $this->tempDir . '/nope.yaml', '--format=json'])['exitCode'])->toBe(1);
	});

it('mcp abilities and doctor checks contract mode list and run', function () {
		$repo     = new InMemoryStateRepository();
		$service  = new CascService($repo, new SecretResolver());
		$baseline = $this->tempDir . '/baseline.yaml';
		file_put_contents($baseline, "apiVersion: cacti.net/v1alpha1\nkind: CactiConfig\nspec:\n  sites:\n    - name: s1\n");

		$registered = [];
		$registrar  = new class ($registered) {
			/** @param array<string, array<string, mixed>> $registered */
			public function __construct(public array &$registered) {
			}

			/** @param array<string, mixed> $definition */
			public function register(string $id, array $definition): void {
				$this->registered[$id] = $definition;
			}
		};

		McpAbilities::register(
			$registrar,
			static fn (): CascService => $service,
			static fn (): string => $baseline,
			static fn (int $uid): bool => $uid === 1
		);

		expect($registered)->toHaveKey('casc-get-status');
		expect($registered)->toHaveKey('casc-check-drift');
		expect($registered['casc-check-drift']['annotations'])->toBe(['readOnly' => true, 'destructive' => false, 'idempotent' => true]);

		/** @var callable(int, \stdClass): array<string, mixed> $execStatus */
		$execStatus = $registered['casc-get-status']['execute'];
		$statusOut  = $execStatus(1, new \stdClass());
		expect($statusOut['baselineConfigured'])->toBeTrue();

		/** @var callable(int, \stdClass): array<string, mixed> $execDrift */
		$execDrift = $registered['casc-check-drift']['execute'];
		$driftOut  = $execDrift(1, new \stdClass());
		expect($driftOut['configured'])->toBeTrue();
		expect($driftOut['drifted'])->toBeTrue();
		expect($driftOut['create'])->toBe(1);

		// Doctor checks: mode=list must return metadata-only descriptors with status='info' without invoking factories.
		$factoryCalls = 0;
		$listChecks   = DoctorChecks::build(
			static function () use ($service, &$factoryCalls): CascService {
				$factoryCalls++;

				return $service;
			},
			static function () use (&$factoryCalls): Settings {
				$factoryCalls++;

				return new Settings([], '', false);
			},
			['mode' => 'list', 'plugin' => 'casc']
		);

		expect($factoryCalls)->toBe(0, 'mode=list must not execute runtime factories');
		expect($listChecks)->toHaveCount(3);

		$expectedIds = ['casc.secret_dirs', 'casc.baseline_drift', 'casc.plugin_providers'];
		$seenIds     = [];

		foreach ($listChecks as $check) {
			wm_test_cli_and_integrations_test_assertValidDoctorDescriptor($check);
			expect($check['status'])->toBe('info');
			$seenIds[] = $check['id'];
		}

		expect($seenIds)->toBe($expectedIds);

		// Doctor checks: mode=run executes checks and returns ok|warn|fail statuses.
		$secretDir = $this->tempDir;
		$runChecks = DoctorChecks::build(
			static fn (): CascService => $service,
			static fn (): Settings => new Settings([$secretDir], $baseline, false),
			['mode' => 'run', 'plugin' => 'casc']
		);

		expect($runChecks)->toHaveCount(3);
		$byId = [];

		foreach ($runChecks as $check) {
			wm_test_cli_and_integrations_test_assertValidDoctorDescriptor($check);
			$byId[$check['id']] = $check;
		}

		expect($byId['casc.secret_dirs']['status'])->toBe('ok');
		expect($byId['casc.baseline_drift']['status'])->toBe('warn');
		expect($byId['casc.baseline_drift']['remediation'])->not->toBe('');
		expect($byId['casc.plugin_providers']['status'])->toBe('ok');

		// Doctor checks: omitted context defaults safely to mode=run.
		$defaultChecks = DoctorChecks::build(
			static fn (): CascService => $service,
			static fn (): Settings => new Settings([], '', false)
		);
		expect($defaultChecks[0]['status'])->toBe('ok');
		expect($defaultChecks[1]['status'])->toBe('ok');
		expect($defaultChecks[2]['status'])->toBe('ok');
	});

it('doctor checks warning and failure branches', function () {
		$repo     = new InMemoryStateRepository();
		$registry = new ProviderRegistry();
		$registry->dispatchHooks([
			['name' => 'broken', 'file' => '../evil.php', 'function' => 'nope'],
		]);
		$service = new CascService($repo, new SecretResolver(), $registry);

		$worldWritable = $this->tempDir . '/ww';
		mkdir($worldWritable, 0777);
		chmod($worldWritable, 0777);

		$symTarget = $this->tempDir . '/real';
		mkdir($symTarget, 0700);
		$symDir = $this->tempDir . '/sym';
		symlink($symTarget, $symDir);

		$missingDir = $this->tempDir . '/does_not_exist';

		// Broken manifest (parse failure -> status 'fail').
		$brokenBaseline = $this->tempDir . '/broken.yaml';
		file_put_contents($brokenBaseline, "apiVersion: wrong\nkind: Wrong\n");

		$checks = DoctorChecks::build(
			static fn (): CascService => $service,
			static fn (): Settings => new Settings([$missingDir, $symDir, $worldWritable], $brokenBaseline, false),
			['mode' => 'run', 'plugin' => 'casc']
		);

		foreach ($checks as $check) {
			wm_test_cli_and_integrations_test_assertValidDoctorDescriptor($check);
		}

		expect($checks[0]['status'])->toBe('warn');
		expect($checks[0]['message'])->toContain('Directory missing');
		expect($checks[0]['message'])->toContain('symlink');
		expect($checks[0]['message'])->toContain('world-writable');
		expect($checks[1]['status'])->toBe('fail');
		expect($checks[2]['status'])->toBe('warn');

		// Baseline with plan error -> status 'fail'.
		$errorBaseline = $this->tempDir . '/plan_error.yaml';
		file_put_contents($errorBaseline, "apiVersion: cacti.net/v1alpha1\nkind: CactiConfig\nspec:\n  devices:\n    - hostname: 10.0.0.1\n      description: Bad\n      site: missing-site\n");

		$planErrChecks = DoctorChecks::build(
			static fn (): CascService => $service,
			static fn (): Settings => new Settings([], $errorBaseline, false),
			['mode' => 'run']
		);
		expect($planErrChecks[1]['status'])->toBe('fail');

		// Unreadable/missing baseline -> status 'warn'.
		$missingBaseline       = $this->tempDir . '/missing.yaml';
		$missingBaselineChecks = DoctorChecks::build(
			static fn (): CascService => $service,
			static fn (): Settings => new Settings([], $missingBaseline, false),
			['mode' => 'run']
		);
		expect($missingBaselineChecks[1]['status'])->toBe('warn');

		// Clean matching baseline -> status 'ok'.
		$cleanBaseline = $this->tempDir . '/clean.yaml';
		file_put_contents($cleanBaseline, "apiVersion: cacti.net/v1alpha1\nkind: CactiConfig\nmetadata:\n  name: clean\n");
		$cleanChecks = DoctorChecks::build(
			static fn (): CascService => $service,
			static fn (): Settings => new Settings([], $cleanBaseline, false),
			['mode' => 'run']
		);
		expect($cleanChecks[1]['status'])->toBe('ok');
	});

it('debug info api resources and static schema contract', function () {
		$repo     = new InMemoryStateRepository();
		$service  = new CascService($repo, new SecretResolver());
		$baseline = $this->tempDir . '/base.yaml';
		file_put_contents($baseline, "apiVersion: cacti.net/v1alpha1\nkind: CactiConfig\n");

		$sections = DoctorChecks::debugInfo(
			static fn (): CascService => $service,
			static fn (): Settings => new Settings(['/run/secrets'], $baseline, false),
			'0.1.0'
		);

		expect($sections)->toHaveCount(1);
		$section = $sections[0];
		expect($section['id'])->toBe('casc.runtime');
		expect($section['plugin'])->toBe('casc');
		expect($section['label'])->toBe('CasC Runtime');
		expect($section['private'])->toBeFalse();
		expect($section['fields']['version']['value'])->toBe('0.1.0');
		expect($section['fields']['schema_version']['value'])->toBe((string) Schema::VERSION);
		expect($section['fields']['baseline_configured']['value'])->toBe('yes');
		expect($section['fields']['secret_dirs_count']['value'])->toBe(1);
		expect($section['fields']['registered_providers_count']['value'])->toBe(0);

		// Ensure no secret file paths leak in debug info JSON.
		$encoded = json_encode($sections, JSON_THROW_ON_ERROR);
		expect($encoded)->not->toContain('/run/secrets');

		// api_register_resources returns canonical plugin_rest descriptor referencing schema/casc.schema.yaml.
		$existing = [['plugin' => 'other', 'collection' => 'otherHealth', 'realm_read' => 'other_view.php', 'handlers' => ['list' => static fn (): array => []]]];
		$combined = ApiResources::register(
			$existing,
			static fn (): CascService => $service,
			static fn (): Settings => new Settings([], $baseline, false)
		);
		expect($combined)->toHaveCount(2);

		$cascResources = array_values(array_filter($combined, static fn (array $r): bool => ($r['plugin'] ?? '') === 'casc'));
		expect($cascResources)->toHaveCount(1);
		$res = $cascResources[0];
		expect($res['plugin'])->toBe('casc');
		expect($res['collection'])->toBe('cascStatus');
		expect((string) $res['collection'])->toMatch('/^[a-z][A-Za-z0-9]{2,63}$/');
		expect($res['realm_read'])->toBe('casc_view.php');
		expect($res['schema'])->toBe('schema/casc.schema.yaml');
		expect($res['handlers'])->toBeArray();
		expect($res['handlers']['list'] ?? null)->toBeCallable();
		expect($res['handlers']['get'] ?? null)->toBeCallable();

		$listed = ($res['handlers']['list'])([]);
		expect($listed)->toHaveCount(1);
		expect($listed[0]['id'])->toBe('summary');
		expect($listed[0]['baselineConfigured'])->toBeTrue();

		$fetched = ($res['handlers']['get'])('summary', []);
		expect($fetched)->toBeArray();
		expect($fetched['name'])->toBe('cascStatus/summary');

		$schemaEntry = ($res['handlers']['get'])('schema', []);
		expect($schemaEntry)->toBeArray();
		expect($schemaEntry['schema']['$schema'])->toBe('https://json-schema.org/draft/2020-12/schema');
		expect(($res['handlers']['get'])('unknown', []))->toBeNull();

		// Verify static schema/casc.schema.yaml parses cleanly and preserves strict config/state split.
		$schemaPath = dirname(__DIR__, 2) . '/schema/casc.schema.yaml';
		expect($schemaPath)->toBeFile();
		$raw = file_get_contents($schemaPath);
		expect($raw)->toBeString();
		$parsed = YamlReader::parse($raw);
		expect($parsed->data['plugin'])->toBe('casc');
		expect($parsed->data)->toHaveKey('config');
		expect($parsed->data)->toHaveKey('state');
		expect($parsed->data['config']['settings'])->toHaveKey('casc_secret_dirs');
		expect($parsed->data['config']['settings'])->toHaveKey('casc_baseline_file');
		expect($parsed->data['config']['settings'])->toHaveKey('casc_uninstall_keep_tables');
		expect($parsed->data['state']['tables'])->toHaveKey('plugin_casc_audit');
		expect($parsed->data['state']['tables'])->toHaveKey('plugin_casc_plan');
	});

it('realms hooks settings and schema metadata', function () {
		expect(Pages::realms())->toHaveCount(3);
		expect(Schema::HOOKS)->toHaveKey('abilities_register');
		expect(Schema::HOOKS)->toHaveKey('doctor_register_checks');
		expect(Schema::HOOKS)->toHaveKey('doctor_register_debug_info');
		expect(Schema::HOOKS)->toHaveKey('api_register_resources');
		expect(Schema::HOOKS)->toHaveKey('casc_describe_schema');
		expect(Schema::tables())->toHaveKey('plugin_casc_audit');
		expect(Schema::tables())->toHaveKey('plugin_casc_plan');

		$settings = Settings::fromRow([
			'casc_secret_dirs'           => '/run/secrets:/etc/cacti/secrets',
			'casc_baseline_file'         => '/etc/cacti/baseline.yaml',
			'casc_uninstall_keep_tables' => 'on',
		]);

		expect($settings->secretDirs)->toBe(['/run/secrets', '/etc/cacti/secrets']);
		expect($settings->baselineFile)->toBe('/etc/cacti/baseline.yaml');
		expect($settings->uninstallKeepTables)->toBeTrue();
	});
