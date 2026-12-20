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
use Somethingwithproof\Casc\Codec\CodecException;
use Somethingwithproof\Casc\Codec\XmlCodec;
use Somethingwithproof\Casc\Codec\YamlWriter;
use Somethingwithproof\Casc\Engine\CascService;
use Somethingwithproof\Casc\Engine\Plan;
use Somethingwithproof\Casc\Engine\PlanAction;
use Somethingwithproof\Casc\Extension\PluginProviderDescriptor;
use Somethingwithproof\Casc\Integration\McpAbilities;
use Somethingwithproof\Casc\Log;
use Somethingwithproof\Casc\Pages;
use Somethingwithproof\Casc\Repository\CactiStateRepository;
use Somethingwithproof\Casc\Repository\InMemoryStateRepository;
use Somethingwithproof\Casc\Schema;
use Somethingwithproof\Casc\Secret\SecretResolver;
use Somethingwithproof\Casc\Settings;
use Somethingwithproof\Casc\Ui\PagesRenderer;

if (!defined('wm_test_lifecycle_and_repository_coverage_test_SAVED_GLOBALS')) {
	define('wm_test_lifecycle_and_repository_coverage_test_SAVED_GLOBALS', [
		'__casc_log',
		'__casc_options',
		'__casc_mock',
		'menu',
		'tabs',
		'settings',
		'current_user',
		'user_auth_realm_filenames',
	]);
}

function casc_lifecycle_template_compiler(array $compilers): callable {
	return static fn (string $yaml, array $ctx): string => '<cacti/>';
}

beforeEach(function () {
		$this->savedGlobals = [];

		foreach (wm_test_lifecycle_and_repository_coverage_test_SAVED_GLOBALS as $key) {
			$exists                     = array_key_exists($key, $GLOBALS);
			$this->savedGlobals[$key]   = [
				'exists' => $exists,
				'value'  => $exists ? $GLOBALS[$key] : null,
			];
		}

		$this->hadSession   = isset($_SESSION);
		$this->savedSession = $this->hadSession ? $_SESSION : [];

		$GLOBALS['__casc_log']     = [];
		$GLOBALS['__casc_options'] = [];
		$GLOBALS['__casc_mock']    = [];
		$GLOBALS['menu']           = [];
		$GLOBALS['tabs']           = [];
		$GLOBALS['settings']       = [];
		$GLOBALS['current_user']   = ['enabled' => 'on'];
		$GLOBALS['user_auth_realm_filenames'] = [
			'casc_admin.php'    => 101,
			'casc_operator.php' => 102,
			'casc_view.php'     => 103,
		];
		$_SESSION = ['sess_user_id' => 1];
	});

afterEach(function () {
		foreach ($this->savedGlobals as $key => $snapshot) {
			if ($snapshot['exists']) {
				$GLOBALS[$key] = $snapshot['value'];
			} else {
				unset($GLOBALS[$key]);
			}
		}

		if ($this->hadSession) {
			$_SESSION = $this->savedSession;
		} else {
			unset($_SESSION);
		}
	});

it('schema migrate upgrade and uninstall paths', function () {
		$tablesCreated       = [];
		$executedSql         = [];
		$storedSchemaVersion = '0';
		$schemaVersionWrites = [];

		$GLOBALS['__casc_mock']['db_fetch_cell_prepared'] = static function (string $sql, array $params) use (&$tablesCreated, &$storedSchemaVersion): mixed {
			if (str_contains($sql, 'FROM settings WHERE name = ?')) {
				return $storedSchemaVersion;
			}

			if (str_contains($sql, 'information_schema.TABLES')) {
				return isset($tablesCreated[(string) ($params[0] ?? '')]) ? 1 : 0;
			}

			if (str_contains($sql, 'SELECT version FROM plugin_config')) {
				return '0.1.0';
			}

			if (str_contains($sql, 'SELECT status FROM plugin_config')) {
				return 1;
			}

			if (str_contains($sql, 'COUNT(DISTINCT hook)')) {
				return count(Schema::HOOKS);
			}

			if (str_contains($sql, 'FROM plugin_realms')) {
				return count(Pages::realms());
			}

			return 0;
		};

		$GLOBALS['__casc_mock']['api_plugin_db_table_create'] = static function (string $plugin, string $table, array $def) use (&$tablesCreated): bool {
			$tablesCreated[$table] = true;

			return true;
		};

		$GLOBALS['__casc_mock']['db_execute_prepared'] = static function (string $sql, array $params) use (&$executedSql, &$storedSchemaVersion, &$schemaVersionWrites): bool {
			$executedSql[] = $sql;

			if (str_contains($sql, 'REPLACE INTO settings') && ($params[0] ?? null) === 'casc_schema_version') {
				$storedSchemaVersion   = (string) ($params[1] ?? '0');
				$schemaVersionWrites[] = $storedSchemaVersion;
			} elseif (str_contains($sql, 'DELETE FROM settings WHERE name = ?') && ($params[0] ?? null) === 'casc_schema_version') {
				$storedSchemaVersion = '0';
			}

			return true;
		};

		$schema = new Schema(false);
		expect($schema->isCurrent())->toBeFalse();
		expect($schema->migrate())->toBeTrue();
		expect($schemaVersionWrites)->toBe([(string) Schema::VERSION]);
		expect($schema->isCurrent())->toBeTrue();
		expect($schema->pluginEnabled())->toBeTrue();
		expect($schema->hooksRegistered())->toBeTrue();
		expect($schema->recordedPluginVersion())->toBe('0.1.0');

		$schema->recordPluginVersion('0.1.0', 'Thomas Vincent', 'https://example.invalid');
		$schema->untrackTables();
		$schema->forgetVersion();

		expect($schema->isCurrent())->toBeFalse();
		expect($executedSql)->not->toBeEmpty();

		// Downgrade refusal when stored version > VERSION.
		$GLOBALS['__casc_mock']['db_fetch_cell_prepared'] = static fn (string $sql, array $params): mixed => 99;
		expect($schema->migrate())->toBeFalse();

		// Table creation failure path.
		$GLOBALS['__casc_mock']['db_fetch_cell_prepared'] = static fn (string $sql, array $params): mixed => 0;
		expect($schema->migrate())->toBeFalse();
	});

it('setup hooks lifecycle and realms', function () {
		$hooksRegistered  = [];
		$realmsRegistered = [];

		$GLOBALS['__casc_mock']['db_fetch_cell_prepared'] = static function (string $sql, array $params): mixed {
			if (str_contains($sql, 'FROM settings WHERE name = ?')) {
				return '1';
			}

			if (str_contains($sql, 'SELECT version FROM plugin_config')) {
				return '0.1.0';
			}

			if (str_contains($sql, 'SELECT status FROM plugin_config')) {
				return 1;
			}

			if (str_contains($sql, 'COUNT(DISTINCT hook)')) {
				return count(Schema::HOOKS);
			}

			if (str_contains($sql, 'FROM plugin_realms')) {
				return count(Pages::realms());
			}

			return 1;
		};

		$GLOBALS['__casc_mock']['api_plugin_register_hook'] = static function (string $plugin, string $hook, string $fn) use (&$hooksRegistered): bool {
			$hooksRegistered[$hook] = $fn;

			return true;
		};

		$GLOBALS['__casc_mock']['api_plugin_register_realm'] = static function (string $plugin, string $file, string $name) use (&$realmsRegistered): bool {
			$realmsRegistered[] = $file;

			return true;
		};

		expect(casc_php_supported())->toBeTrue();
		expect(casc_boot())->toBeTrue();
		expect(casc_refuse_unsupported_php())->toBeFalse();

		$version = plugin_casc_version();
		expect($version['name'])->toBe('casc');

		plugin_casc_install();
		expect(plugin_casc_check_config())->toBeTrue();
		expect(plugin_casc_upgrade())->toBeTrue();

		casc_setup_hooks();
		expect($hooksRegistered)->toBe(Schema::HOOKS);
		expect($realmsRegistered)->toHaveCount(3);

		// Uninstall keep vs drop tables: assert distinct DB effects for each mode.
		$uninstallCalls = [];
		$GLOBALS['__casc_mock']['db_execute_prepared'] = static function (string $sql, array $params) use (&$uninstallCalls): bool {
			$uninstallCalls[] = ['sql' => $sql, 'params' => $params];

			return true;
		};

		$GLOBALS['__casc_options']['casc_uninstall_keep_tables'] = 'on';
		plugin_casc_uninstall();
		$keepSql = array_column($uninstallCalls, 'sql');
		expect($keepSql)->toHaveCount(1);
		expect($keepSql[0])->toContain('DELETE FROM plugin_db_changes');
		expect(implode("\n", $keepSql))->not->toContain('DELETE FROM settings');

		$uninstallCalls = [];
		$GLOBALS['__casc_options']['casc_uninstall_keep_tables'] = '';
		plugin_casc_uninstall();
		$dropSql = array_column($uninstallCalls, 'sql');
		expect($dropSql)->toHaveCount(1);
		expect($dropSql[0])->toContain('DELETE FROM settings WHERE name = ?');
		expect($uninstallCalls[0]['params'])->toBe(['casc_schema_version']);
		expect(implode("\n", $dropSql))->not->toContain('plugin_db_changes');

		// Menu, settings, nav, and 3-tier realm inheritance.
		$GLOBALS['__casc_mock']['get_current_page'] = static fn (): string => 'settings.php';
		casc_config_arrays();
		casc_config_settings();
		expect($GLOBALS['tabs'])->toHaveKey('casc');
		expect($GLOBALS['settings'])->toHaveKey('casc');
		$nav = casc_draw_navigation_text([]);
		expect($nav)->toHaveKey('casc_admin.php:');

		// Admin inherits operator & view realms.
		$GLOBALS['__casc_mock']['get_current_page'] = static fn (): string => 'casc_view.php';
		$GLOBALS['__casc_mock']['is_realm_allowed'] = static fn (int $realm): bool => $realm === 101;
		expect(casc_page_allowed())->toBeTrue();
		expect(casc_page_start())->toBeTrue();

		// Operator inherits view realm.
		$GLOBALS['user_auth_realm_filenames']       = ['casc_admin.php' => 101, 'casc_operator.php' => 102, 'casc_view.php' => 103];
		$GLOBALS['__casc_mock']['is_realm_allowed'] = static fn (int $realm): bool => $realm === 102;
		expect(casc_page_allowed())->toBeTrue();

		// Unauthenticated session defers view/operator realm; always drain static $deferred.
		$savedPluginEnabled = $GLOBALS['__casc_mock']['api_plugin_is_enabled'] ?? null;
		$_SESSION           = [];

		try {
			casc_auth_alternate_realms();
			expect($GLOBALS['user_auth_realm_filenames']['casc_view.php'])->toBe(-1);
		} finally {
			$GLOBALS['__casc_mock']['api_plugin_is_enabled'] = static fn (): bool => false;
			casc_auth_alternate_realms();

			if ($savedPluginEnabled === null) {
				unset($GLOBALS['__casc_mock']['api_plugin_is_enabled']);
			} else {
				$GLOBALS['__casc_mock']['api_plugin_is_enabled'] = $savedPluginEnabled;
			}
		}

		// Disabled plugin renders fallback box.
		$GLOBALS['__casc_mock']['api_plugin_is_enabled'] = static fn (): bool => false;
		ob_start();
		$started = casc_page_start();
		$out     = ob_get_clean();
		expect($started)->toBeFalse();
		expect((string) $out)->toContain('not enabled');

		// Setup hook dispatchers.
		$GLOBALS['__casc_mock']['api_plugin_is_enabled'] = static fn (): bool => true;
		expect(casc_doctor_register_checks(['mode' => 'list', 'plugin' => 'casc']))->toHaveCount(3);
		expect(casc_doctor_register_debug_info([]))->toHaveCount(1);
		$apiResources = casc_api_register_resources([]);
		expect($apiResources)->toHaveCount(1);
		expect($apiResources[0]['plugin'])->toBe('casc');
		expect($apiResources[0]['collection'])->toBe('cascStatus');
		expect($apiResources[0]['realm_read'])->toBe('casc_view.php');
		expect($apiResources[0]['handlers'])->toBeArray();
		expect($apiResources[0]['handlers'])->toHaveKey('list');
		expect($apiResources[0]['handlers'])->toHaveKey('get');
		$liveSchema = casc_describe_schema([]);
		expect($liveSchema['$schema'])->toBe('https://json-schema.org/draft/2020-12/schema');

		// Abilities hook registration & userHasViewRealm.
		$registered = [];
		$registrar  = new class ($registered) {
			/** @param array<string, mixed> $registered */
			public function __construct(public array &$registered) {
			}

			/** @param array<string, mixed> $def */
			public function register(string $id, array $def): void {
				$this->registered[$id] = $def;
			}
		};
		casc_abilities_register($registrar);
		expect($registered)->toHaveKey('casc-get-status');

		$GLOBALS['__casc_mock']['db_fetch_cell_prepared'] = static fn (): int => 5;
		$GLOBALS['__casc_mock']['is_realm_allowed']       = static fn (int $realm, int $uid = 0): bool => $realm === 105 && $uid === 7;
		expect(McpAbilities::userHasViewRealm(7))->toBeTrue();
		expect(McpAbilities::userHasViewRealm(0))->toBeFalse();

		// Extension hook fetch with mock DB rows scoped to the requested hook.
		$GLOBALS['__casc_mock']['db_fetch_assoc_prepared'] = static function (string $sql, array $params): array {
			if (($params[0] ?? null) === 'casc_register_template_compilers') {
				return [
					['name' => 'yaml', 'file' => 'setup.php', 'function' => __NAMESPACE__ . '\\casc_lifecycle_template_compiler'],
				];
			}

			return [];
		};
		expect(casc_template_compilers())->toHaveCount(1);
		expect(casc_fetch_extension_hooks('casc_register_providers'))->toBe([]);
	});

it('failed site insert does not return astale id', function () {
		$GLOBALS['__casc_mock']['db_execute_prepared'] = static fn (): bool => false;
		expect(static function (): void {
			(new CactiStateRepository('/nonexistent/lib'))->saveSite(['name' => 'test-site']);
		})->toThrow(\RuntimeException::class, 'Cacti database write failed.');
	});

it('failed external link mutations throw', function () {
		$GLOBALS['__casc_mock']['db_execute_prepared'] = static fn (): bool => false;
		$repo = new CactiStateRepository('/nonexistent/lib');
		foreach ([fn () => $repo->saveExternalLink([]), fn () => $repo->saveExternalLink(['id' => 1]), fn () => $repo->deleteExternalLink(1)] as $write) {
			try {
				$write();
				$this->fail('External link write failure was ignored');
			} catch (\RuntimeException $error) {
				expect($error->getMessage())->toBe('Cacti database write failed.');
			}
		}
	});

it('realm deletion stops on first failure without retrying individual writes', function () {
		$writes = [];
		$GLOBALS['__casc_mock']['db_execute_prepared'] = static function (string $sql, array $params, bool $retry) use (&$writes): bool {
			$writes[] = [$sql, $params, $retry];
			return count($writes) === 1;
		};
		try {
			(new CactiStateRepository('/nonexistent/lib'))->deleteExternalLink(7);
			$this->fail('Expected realm cleanup failure');
		} catch (\RuntimeException $error) {
			expect($error->getMessage())->toBe('Cacti database write failed.');
		}
		expect($writes)->toBe([
			['DELETE FROM external_links WHERE id = ?', [7], false],
			['DELETE FROM user_auth_realm WHERE realm_id = ?', [10007], false],
		]);
	});

it('failed audit after rollback failure preserves original errors', function () {
		$service = casc_service();
		$doc = CascCodec::parse(CascCodec::YAML, "apiVersion: cacti.net/v1alpha1\nkind: CactiConfig\nspec:\n  sites:\n    - name: test-site\n");
		$plan = $service->plan($doc);
		$GLOBALS['__casc_mock']['db_execute_prepared'] = static fn (): bool => false;
		$GLOBALS['__casc_mock']['db_rollback_transaction'] = static fn (): bool => false;
		$result = $service->apply($doc, $plan->planHash);
		expect($result->succeeded)->toBeFalse();
		expect($result->auditId)->toBe(0);
		expect($result->applied)->toBe([]);
		expect($result->errors[0])->toContain('database write failed');
		expect($result->errors[0])->toContain('Unable to confirm rollback');
		expect($result->errors[1])->toBe('Could not record the apply audit.');
	});

it('replication skips loopback and attempts every remote after failures', function () {
		$GLOBALS['__casc_mock']['db_fetch_assoc_prepared'] = static fn (): array => [
			['id' => 2, 'dbhost' => 'localhost'], ['id' => 3, 'dbhost' => '127.0.0.1'],
			['id' => 4, 'dbhost' => 'a'], ['id' => 5, 'dbhost' => 'b'], ['id' => 6, 'dbhost' => 'c'],
		];
		$attempts = [];
		$GLOBALS['__casc_mock']['replicate_out'] = static function (int $id) use (&$attempts): bool {
			$attempts[] = $id;
			return match ($id) {
				4 => false,
				5 => throw new \RuntimeException('connection lost'),
				default => true,
			};
		};
		try {
			(new CactiStateRepository('/nonexistent/lib'))->triggerReplication();
			$this->fail('Expected remote poller failures');
		} catch (\RuntimeException $error) {
			expect($error->getMessage())->toBe('Replication failed for pollers 4, 5.');
		}
		expect($attempts)->toBe([4, 5, 6]);
	});

it('reconciliation uses the same trusted directory for template preview and import', function () {
		$dir = sys_get_temp_dir() . '/casc-template-' . bin2hex(random_bytes(8));
		mkdir($dir);
		$manifest = ['apiVersion' => 'cacti.net/v1alpha1', 'kind' => 'CactiConfig', 'spec' => ['templates' => [['path' => 'router.xml']]]];
		$xml = '<cacti><hash_0201020123456789abcdef0123456789abcdef><name>Router</name></hash_0201020123456789abcdef0123456789abcdef></cacti>';
		$imports = [];
		$GLOBALS['__casc_mock']['import_xml_data'] = static function (string $payload) use (&$imports): bool {
			$imports[] = $payload;
			return true;
		};
		try {
			expect(casc_reconcile_document($manifest, '', 'test', 'cli')['succeeded'])->toBeFalse();
			expect(casc_reconcile_document($manifest, '', 'test', 'cli', $dir)['succeeded'])->toBeFalse();
			file_put_contents($dir . '/router.xml', $xml);
			$preview = casc_reconcile_document($manifest, '', 'test', 'cli', $dir);
			expect($preview['succeeded'])->toBeTrue();
			$result = casc_reconcile_document($manifest, $preview['planHash'], 'test', 'cli', $dir);
			expect($result['succeeded'])->toBeTrue();
			expect($imports)->toBe([$xml]);
		} finally {
			if (is_file($dir . '/router.xml')) {
				unlink($dir . '/router.xml');
			}
			rmdir($dir);
		}
	});

it('cacti state repository crud and tree and replication paths', function () {
		$sqlLog       = [];
		$replicated   = [];
		$cacheUpdated = [];
		$repopulated  = false;
		$pluginOps    = [];
		$deviceSaved  = false;
		$deviceDel    = 0;

		$GLOBALS['__casc_mock']['db_execute_prepared'] = static function (string $sql, array $params) use (&$sqlLog): bool {
			$sqlLog[] = $sql;

			return true;
		};
		$GLOBALS['__casc_mock']['db_fetch_insert_id'] = static fn (): int => 42;
		$GLOBALS['__casc_mock']['replicate_out']      = static function (int $id, string $class) use (&$replicated): bool {
			$replicated[] = [$id, $class];

			return true;
		};
		$GLOBALS['__casc_mock']['update_poller_cache'] = static function (int $id) use (&$cacheUpdated): bool {
			$cacheUpdated[] = $id;

			return true;
		};
		$GLOBALS['__casc_mock']['repopulate_poller_cache'] = static function () use (&$repopulated): bool {
			$repopulated = true;

			return true;
		};
		$GLOBALS['__casc_mock']['api_device_save'] = static function (...$args) use (&$deviceSaved): int {
			$deviceSaved = true;

			return 11;
		};
		$GLOBALS['__casc_mock']['api_device_remove'] = static function (int $id) use (&$deviceDel): bool {
			$deviceDel = $id;

			return true;
		};
		$GLOBALS['__casc_mock']['api_plugin_install'] = static function (string $slug) use (&$pluginOps): bool {
			$pluginOps[] = 'install:' . $slug;

			return true;
		};
		$GLOBALS['__casc_mock']['api_plugin_enable'] = static function (string $slug) use (&$pluginOps): bool {
			$pluginOps[] = 'enable:' . $slug;

			return true;
		};
		$GLOBALS['__casc_mock']['api_plugin_disable'] = static function (string $slug) use (&$pluginOps): bool {
			$pluginOps[] = 'disable:' . $slug;

			return true;
		};
		$GLOBALS['__casc_mock']['get_item_xml'] = static fn (string $type, int $id, bool $followDeps): string => $followDeps ? '<cacti/>' : '';

		$GLOBALS['__casc_mock']['db_fetch_assoc_prepared'] = static function (string $sql, array $params): array {
			if (str_contains($sql, 'FROM poller WHERE id > 1')) {
				return [['id' => 2]];
			}

			if (str_contains($sql, 'FROM data_local')) {
				return [['id' => 99]];
			}

			if (str_contains($sql, 'FROM settings')) {
				return [['name' => 'poller_interval', 'value' => '300']];
			}

			if (str_contains($sql, 'FROM sites')) {
				return [['id' => 1, 'name' => 'sjc1', 'city' => 'San Jose']];
			}

			if (str_contains($sql, 'FROM external_links')) {
				return [['id' => 3, 'sortorder' => 10, 'enabled' => 'on', 'contentfile' => 'status/overview.php', 'title' => 'Status', 'style' => 'CONSOLE', 'extendedstyle' => '', 'refresh' => 60]];
			}

			if (str_contains($sql, 'FROM poller ORDER BY')) {
				return [['id' => 1, 'name' => 'Main Poller', 'hostname' => 'localhost']];
			}

			if (str_contains($sql, 'FROM host_template')) {
				return [['id' => 1, 'hash' => 'abc', 'name' => 'Linux', 'class' => '']];
			}

			if (str_contains($sql, 'FROM snmp_query')) {
				return [['id' => 2, 'hash' => 'def', 'name' => 'Interface Stats']];
			}

			if (str_contains($sql, 'FROM graph_templates')) {
				return [['id' => 3, 'hash' => 'ghi', 'name' => 'Uptime']];
			}

			if (str_contains($sql, 'FROM host WHERE deleted')) {
				return [['id' => 11, 'hostname' => '10.0.0.1', 'description' => 'Core']];
			}

			if (str_contains($sql, 'FROM host_snmp_query')) {
				return [['host_id' => 11, 'name' => 'Interface Stats']];
			}

			if (str_contains($sql, 'FROM host_graph')) {
				return [['host_id' => 11, 'name' => 'Uptime']];
			}

			if (str_contains($sql, 'FROM graph_tree ORDER BY')) {
				return [['id' => 7, 'name' => 'Default Tree', 'enabled' => 'on', 'sort_type' => 4]];
			}

			if (str_contains($sql, 'FROM graph_tree_items')) {
				return [
					['graph_tree_id' => 7, 'id' => 10, 'parent' => 0, 'position' => 1, 'title' => 'Edge', 'host_id' => 0, 'site_id' => 0, 'local_graph_id' => 0],
					['graph_tree_id' => 7, 'id' => 11, 'parent' => 10, 'position' => 1, 'title' => '', 'host_id' => 1, 'site_id' => 0, 'local_graph_id' => 0, 'host_external_id' => 'edge-1', 'host_hostname' => '10.0.0.1', 'host_description' => 'Edge'],
					['graph_tree_id' => 7, 'id' => 12, 'parent' => 10, 'position' => 2, 'title' => '', 'host_id' => 0, 'site_id' => 1, 'local_graph_id' => 0, 'site_name' => 'sjc1'],
					['graph_tree_id' => 7, 'id' => 13, 'parent' => 10, 'position' => 3, 'title' => '', 'host_id' => 0, 'site_id' => 0, 'local_graph_id' => 5],
				];
			}

			if (str_contains($sql, 'FROM plugin_config')) {
				return [['directory' => 'casc', 'name' => 'CasC', 'status' => 1, 'version' => '0.1.0']];
			}

			if (str_contains($sql, 'FROM plugin_casc_audit')) {
				return [['id' => 1, 'actor' => 'admin', 'status' => 'succeeded']];
			}

			if (str_contains($sql, 'FROM plugin_casc_plan')) {
				return [['plan_hash' => str_repeat('b', 64), 'created_at' => 1700000000, 'actor' => 'admin', 'manifest_sha256' => str_repeat('c', 64), 'action_count' => 3]];
			}

			return [];
		};

		$GLOBALS['__casc_mock']['db_fetch_cell_prepared'] = static function (string $sql, array $params): mixed {
			if (str_contains($sql, 'FROM data_source_profiles')) {
				return 1;
			}

			if (str_contains($sql, 'FROM host WHERE external_id')) {
				return ($params[0] ?? '') === 'edge-1' ? 11 : 0;
			}

			if (str_contains($sql, 'FROM host WHERE hostname')) {
				return 12;
			}

			if (str_contains($sql, 'FROM sites WHERE name')) {
				return 1;
			}

			return 0;
		};

		$repo = new CactiStateRepository('/nonexistent/lib', false);

		$repo->beginTransaction();
		$repo->commit();
		$repo->rollback();

		$repo->triggerReplication('all');
		expect($replicated)->toBe([[2, 'all']]);

		$repo->triggerPollerCacheUpdate(11);
		$repo->triggerPollerCacheUpdate(null);
		expect($cacheUpdated)->toBe([99]);
		expect($repopulated)->toBeTrue();

		expect($repo->getSettings())->toBe(['poller_interval' => '300']);
		$repo->setSetting('poller_interval', '60');
		$repo->deleteSetting('poller_interval');

		expect($repo->getSites())->toHaveCount(1);
		expect($repo->saveSite(['name' => 'new-site']))->toBe(42);
		expect($repo->saveSite(['id' => 5, 'name' => 'upd-site']))->toBe(5);
		$repo->deleteSite(5);

		expect($repo->getExternalLinks())->toHaveCount(1);
		expect($repo->saveExternalLink([
			'sortorder' => 10,
			'enabled' => 'on',
			'contentfile' => 'status/new.php',
			'title' => 'New',
			'style' => 'TAB',
			'extendedstyle' => '',
			'refresh' => null,
		]))->toBe(42);
		expect($repo->saveExternalLink([
			'id' => 3,
			'sortorder' => 11,
			'enabled' => '',
			'contentfile' => 'status/overview.php',
			'title' => 'Status',
			'style' => 'CONSOLE',
			'extendedstyle' => '',
			'refresh' => 0,
		]))->toBe(3);
		$repo->deleteExternalLink(3);
		expect(implode("\n", $sqlLog))->toContain('UPDATE external_links SET');
		expect(implode("\n", $sqlLog))->toContain('INSERT INTO external_links');
		expect(implode("\n", $sqlLog))->toContain('DELETE FROM external_links');

		expect($repo->getPollers())->toHaveCount(1);
		expect($repo->savePoller(['name' => 'remote']))->toBe(42);
		expect($repo->savePoller(['id' => 2, 'name' => 'remote']))->toBe(2);
		$repo->deletePoller(2);

		expect($repo->getHostTemplates())->toHaveCount(1);
		expect($repo->getDataQueries())->toHaveCount(1);
		expect($repo->getGraphTemplates())->toHaveCount(1);
		expect($repo->importTemplateXml('<cacti/>', 'System Default', false))->toBeTrue();
		expect($repo->importTemplatePackage('/tmp/pkg.xml.gz', 'System Default', true))->toBeTrue();
		expect($repo->exportTemplateXml('host_template', 1))->toBe('<cacti/>');

		$devices = $repo->getDevices();
		expect($devices)->toHaveCount(1);
		expect($devices[0]['data_queries'])->toBe(['Interface Stats']);
		expect($repo->saveDevice([
			'hostname'        => '10.0.0.1',
			'description'     => 'Core',
			'data_queries'    => ['Interface Stats'],
			'graph_templates' => ['Uptime'],
		]))->toBe(11);
		expect($deviceSaved)->toBeTrue();
		$sqlLog = [];
		expect($repo->saveDevice([
			'id'              => 11,
			'hostname'        => '10.0.0.1',
			'description'     => 'Core',
			'data_queries'    => [],
			'graph_templates' => [],
		]))->toBe(11);
		expect(implode("\n", $sqlLog))->toContain('DELETE FROM host_snmp_query WHERE host_id = ?');
		expect(implode("\n", $sqlLog))->toContain('DELETE FROM host_graph WHERE host_id = ?');

		// Unresolved association name must throw before deleting existing links.
		$sqlLog       = [];
		$threwUnknown = false;

		try {
			$repo->saveDevice([
				'id'              => 11,
				'hostname'        => '10.0.0.1',
				'description'     => 'Core',
				'graph_templates' => ['Nonexistent Template'],
			]);
		} catch (\RuntimeException $e) {
			$threwUnknown = str_contains($e->getMessage(), 'Unknown graph template');
		}

		expect($threwUnknown)->toBeTrue();
		expect(implode("\n", $sqlLog))->not->toContain('DELETE FROM host_graph');

		$repo->deleteDevice(11);
		expect($deviceDel)->toBe(11);

		$trees = $repo->getTrees();
		expect($trees)->toHaveCount(1);
		expect($trees[0]['items'][0]['header'])->toBe('Edge');
		expect($repo->saveTree([
			'name'  => 'New Tree',
			'items' => [
				[
					'header'   => 'Edge',
					'children' => [
						['device' => 'edge-1'],
						['device' => '10.0.0.2::Fallback'],
						['device' => 'missing-dev'],
						['site' => 'sjc1'],
					],
				],
			],
		]))->toBe(42);
		expect($repo->saveTree(['id' => 7, 'name' => 'Upd Tree', 'items' => []]))->toBe(7);
		$repo->deleteTree(7);

		expect($repo->getPlugins())->toHaveCount(1);
		$repo->setPluginEnabled('doctor', true);
		$repo->setPluginEnabled('doctor', false);
		expect($pluginOps)->toBe(['install:doctor', 'enable:doctor', 'disable:doctor']);

		expect($repo->recordAudit(['actor' => 'admin', 'plan_hash' => str_repeat('a', 64)]))->toBe(42);
		expect($repo->getRecentAudits(10))->toHaveCount(1);
		$repo->recordPlan(str_repeat('b', 64), 'admin', str_repeat('c', 64), 3, time());
		$latestPlan = $repo->getLatestPlan();
		expect($latestPlan)->not->toBeNull();
		expect($latestPlan['action_count'])->toBe(3);

		// Deleting primary poller id=1 must throw.
		expect(static function () use ($repo): void {
			$repo->deletePoller(1);
		})->toThrow(\RuntimeException::class);
	});

it('pages renderer log settings and codec edge cases', function () {
		Log::info('info msg');
		Log::warning('warn msg');
		Log::error('err msg');
		expect($GLOBALS['__casc_log'])->toHaveCount(3);

		expect(Settings::form())->toHaveKey('casc_secret_dirs');

		$provider = new PluginProviderDescriptor(
			'demo',
			'1',
			static fn (array $o): array => [],
			static fn (array $c): array => [],
			static fn (array $c, array $o): array => [],
			static fn (array $c, string $h, array $o): array => ['ok' => true]
		);

		$htmlEmpty = PagesRenderer::renderAuditAndProviders([], [], []);
		expect($htmlEmpty)->toContain('No CasC audit entries');

		$htmlFull = PagesRenderer::renderAuditAndProviders(
			[['occurred_at' => 1700000000, 'actor' => 'admin', 'source' => 'cli', 'action' => 'apply', 'status' => 'succeeded', 'plan_hash' => str_repeat('a', 64), 'created_count' => 1, 'updated_count' => 2, 'deleted_count' => 0]],
			[$provider],
			[['slug' => 'bad', 'phase' => 'register', 'reason' => 'boom']]
		);
		expect($htmlFull)->toContain('demo');
		expect($htmlFull)->toContain('Isolated Provider Faults');

		$plan = new Plan(
			str_repeat('a', 64),
			str_repeat('b', 64),
			[new PlanAction('sites', PlanAction::CREATE, 's1', 'Create site s1', ['city' => ['from' => null, 'to' => 'NYC']])]
		);

		$preview = PagesRenderer::renderPlanPreview($plan, ['Minor error'], true);
		expect($preview)->toContain('Apply Planned Changes');
		expect($preview)->toContain('Minor error');
		expect(PagesRenderer::renderPlanPreview(null, [], false))->toBe('');

		// Stream reading and format detection.
		$stream = fopen('php://memory', 'r+');
		expect($stream)->toBeResource();
		fwrite($stream, "<cacti-casc/>");
		rewind($stream);
		expect(CascCodec::readStream($stream))->toBe('<cacti-casc/>');
		fclose($stream);

		expect(CascCodec::detectFormatFromContent('  <cacti-casc/>'))->toBe(CascCodec::XML);
		expect(CascCodec::detectFormatFromContent('apiVersion: cacti.net/v1alpha1'))->toBe(CascCodec::YAML);
		expect(CascCodec::detectFormatFromPath('manifest.XML'))->toBe(CascCodec::XML);

		// XmlCodec and YamlWriter error guards.
		expect(static function (): void {
			YamlWriter::write([]);
		})->toThrow(CodecException::class);
	});

it('in memory update and prune across all core providers', function () {
		$repo = new InMemoryStateRepository();
		$repo->settings = [
			'poller_interval' => '300',
			'cron_interval'   => '300',
		];
		$repo->saveSite(['name' => 'sjc1', 'city' => 'Old City', 'latitude' => 10.0, 'longitude' => 20.0, 'zoom' => 5]);
		$repo->savePoller(['name' => 'remote1', 'hostname' => 'old.local', 'processes' => 1, 'threads' => 1, 'dbpass' => 'oldpass']);
		$repo->saveDevice([
			'external_id'          => 'edge-1',
			'hostname'             => '10.0.0.1',
			'description'          => 'Old Desc',
			'site_id'              => 1,
			'poller_id'            => 1,
			'host_template_id'     => 0,
			'snmp_version'         => 2,
			'snmp_community'       => 'oldcomm',
		]);
		$repo->saveDevice([
			'external_id' => 'old-dev',
			'hostname'    => '10.0.0.99',
			'description' => 'To Prune',
			'poller_id'   => 1,
			'site_id'     => 0,
		]);
		$repo->saveTree(['name' => 'Tree1', 'enabled' => 'on', 'sort_type' => 1, 'items' => [['header' => 'Old']]]);
		$repo->saveTree(['name' => 'OldTree', 'enabled' => 'on', 'sort_type' => 1, 'items' => []]);
		$repo->setPluginEnabled('doctor', true);

		$secrets = new SecretResolver([], static fn (string $k): string|false => 'newsecret');
		$service = new CascService($repo, $secrets);

		$yaml = <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
spec:
  settings:
    allowlistMode: strict
    values:
      poller_interval: 60
  sites:
    - name: sjc1
      city: New City
      latitude: 37.3
      longitude: -121.8
      zoom: 12
  pollers:
    - name: Main Poller
      hostname: localhost
    - name: remote1
      hostname: new.local
      processes: 4
      threads: 8
      disabled: true
      dbpass: 'env:NEW_PASS'
  devices:
    - key: edge-1
      hostname: 10.0.0.1
      description: New Desc
      site: sjc1
      poller: remote1
      disabled: true
      snmpVersion: 2
      snmpCommunity: 'env:NEW_COMM'
  trees:
    - name: Tree1
      enabled: false
      sortType: alpha
      items:
        - header: New
  plugins:
    installed:
      - slug: doctor
        enabled: false
YAML;

		$doc  = CascCodec::parse(CascCodec::YAML, $yaml);
		$opts = ['prune' => ['settings', 'devices', 'trees']];
		$plan = $service->plan($doc, $opts);
		expect($plan->hasErrors())->toBeFalse();
		expect($plan->counts()['update'])->toBeGreaterThan(0);
		expect($plan->counts()['delete'])->toBe(3);

		$apply = $service->apply($doc, $plan->planHash, 'admin', 'cli', $opts);
		expect($apply->succeeded)->toBeTrue();
		expect($repo->settings)->not->toHaveKey('cron_interval');
		expect($repo->devices)->toHaveCount(1);
		expect($repo->trees)->toHaveCount(1);
		expect($repo->plugins['doctor']['status'])->toBe(0);
		expect($apply->toArray()['auditId'])->toBe(1);

		// Re-applying with clean plan hits noop path.
		$noopPlan  = $service->plan($doc, $opts);
		$noopApply = $service->apply($doc, $noopPlan->planHash, 'admin', 'cli', $opts);
		expect($noopApply->succeeded)->toBeTrue();
		expect($noopApply->applied)->toBe([]);
	});
