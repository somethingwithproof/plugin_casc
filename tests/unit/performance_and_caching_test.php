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
use Somethingwithproof\Casc\Codec\XmlCodec;
use Somethingwithproof\Casc\Engine\CascService;
use Somethingwithproof\Casc\Extension\ProviderRegistrar;
use Somethingwithproof\Casc\Extension\ProviderRegistry;
use Somethingwithproof\Casc\Model\CascDocument;
use Somethingwithproof\Casc\Repository\CactiStateRepository;
use Somethingwithproof\Casc\Repository\InMemoryStateRepository;
use Somethingwithproof\Casc\Repository\ReadCachedStateRepository;
use Somethingwithproof\Casc\Secret\SecretResolver;

function wm_test_performance_and_caching_test_registerBenchPlugin(ProviderRegistrar $registrar) {
		/** @var list<string> $slugs */
		$slugs = $GLOBALS['__casc_test_slugs'];
		/** @var int $idx */
		$idx  = $GLOBALS['__casc_test_idx'];
		$slug = $slugs[$idx];
		$GLOBALS['__casc_test_idx'] = $idx + 1;

		$registrar->register([
			'slug'          => $slug,
			'schemaVersion' => '1',
			'export'        => static fn (array $o): array => [],
			'validate'      => static fn (array $c): array => [],
			'plan'          => static fn (array $c, array $o): array => [],
			'apply'         => static fn (array $c, string $h, array $o): array => ['ok' => true],
		]);
	}

beforeEach(function () {
		$this->tempDir          = sys_get_temp_dir() . '/casc_perf_test_' . bin2hex(random_bytes(6));
		$GLOBALS['__casc_mock'] = [];
		mkdir($this->tempDir . '/templates', 0700, true);
	});

afterEach(function () {
		$GLOBALS['__casc_mock'] = [];

		if ($this->tempDir !== '' && is_dir($this->tempDir)) {
			foreach (glob($this->tempDir . '/templates/*') ?: [] as $file) {
				@unlink($file);
			}
			@rmdir($this->tempDir . '/templates');
			@rmdir($this->tempDir);
		}
	});

it('cacti state repository uses constant bulk sql queries for devices and trees', function () {
		$hosts = [];
		$dqs   = [];
		$gts   = [];

		for ($i = 1; $i <= 50; $i++) {
			$hosts[] = ['id' => $i, 'hostname' => '10.0.0.' . $i, 'description' => 'Host ' . $i, 'external_id' => 'ext-' . $i];
			$dqs[]   = ['host_id' => $i, 'name' => 'Interface Stats'];
			$gts[]   = ['host_id' => $i, 'name' => 'Uptime'];
		}

		$trees     = [];
		$treeItems = [];

		for ($t = 1; $t <= 10; $t++) {
			$trees[]     = ['id' => $t, 'name' => 'Tree ' . $t, 'enabled' => 'on', 'sort_type' => 1];
			$treeItems[] = ['graph_tree_id' => $t, 'id' => $t * 100, 'parent' => 0, 'position' => 1, 'title' => 'Root ' . $t, 'host_id' => 0, 'site_id' => 0, 'local_graph_id' => 0];
		}

		$queryCount = 0;

		$GLOBALS['__casc_mock']['db_fetch_assoc_prepared'] = static function (string $sql) use (&$queryCount, $hosts, $dqs, $gts, $trees, $treeItems): array {
			$queryCount++;

			if (str_contains($sql, 'FROM host WHERE deleted')) {
				return $hosts;
			}

			if (str_contains($sql, 'FROM host_snmp_query')) {
				return $dqs;
			}

			if (str_contains($sql, 'FROM host_graph')) {
				return $gts;
			}

			if (str_contains($sql, 'FROM graph_tree ORDER BY')) {
				return $trees;
			}

			if (str_contains($sql, 'FROM graph_tree_items')) {
				return $treeItems;
			}

			return [];
		};

		$repo = new CactiStateRepository('/nonexistent', false);

		$loadedDevices = $repo->getDevices();
		expect($loadedDevices)->toHaveCount(50);
		expect($queryCount)->toBe(3, 'getDevices() must execute exactly 3 bulk SQL queries regardless of host count');
		expect($loadedDevices[49]['data_queries'])->toBe(['Interface Stats']);
		expect($loadedDevices[49]['graph_templates'])->toBe(['Uptime']);

		$queryCount  = 0;
		$loadedTrees = $repo->getTrees();
		expect($loadedTrees)->toHaveCount(10);
		expect($queryCount)->toBe(2, 'getTrees() must execute exactly 2 bulk SQL queries regardless of tree count');
		expect($loadedTrees[9]['items'][0]['header'])->toBe('Root 10');
	});

it('read cached state repository caches reads and invalidates on writes', function () {
		$inner = new InMemoryStateRepository();
		$inner->settings = ['poller_interval' => '300'];
		$inner->saveSite(['name' => 's1', 'city' => 'Austin']);
		$inner->savePoller(['name' => 'p2', 'hostname' => 'p2.local']);
		$inner->saveDevice(['external_id' => 'd1', 'hostname' => '10.0.0.1', 'description' => 'D1']);
		$inner->saveTree(['name' => 't1', 'items' => []]);
		$inner->setPluginEnabled('doctor', true);
		$inner->templateExports['host_template:1'] = '<cacti/>';

		$cached = new ReadCachedStateRepository($inner);

		// Warm every read cache.
		expect($cached->getSettings())->toBe(['poller_interval' => '300']);
		expect($cached->getSites())->toHaveCount(1);
		expect($cached->getPollers())->toHaveCount(2);
		expect($cached->getHostTemplates())->toBe([]);
		expect($cached->getDataQueries())->toBe([]);
		expect($cached->getGraphTemplates())->toBe([]);
		expect($cached->getDevices())->toHaveCount(1);
		expect($cached->getTrees())->toHaveCount(1);
		expect($cached->getPlugins())->toHaveCount(1);

		// Underlying direct mutation is hidden until cache invalidation.
		$inner->settings['poller_interval'] = '60';
		expect($cached->getSettings()['poller_interval'])->toBe('300');

		// Mutations through proxy invalidate corresponding caches.
		$cached->setSetting('poller_interval', '120');
		expect($cached->getSettings()['poller_interval'])->toBe('120');
		$cached->deleteSetting('poller_interval');
		expect($cached->getSettings())->toBe([]);

		$siteId = $cached->saveSite(['name' => 's2', 'city' => 'Boston']);
		expect($cached->getSites())->toHaveCount(2);
		$cached->deleteSite($siteId);
		expect($cached->getSites())->toHaveCount(1);

		$pollerId = $cached->savePoller(['name' => 'p3', 'hostname' => 'p3.local']);
		expect($cached->getPollers())->toHaveCount(3);
		$cached->deletePoller($pollerId);
		expect($cached->getPollers())->toHaveCount(2);

		$devId = $cached->saveDevice(['external_id' => 'd2', 'hostname' => '10.0.0.2', 'description' => 'D2']);
		expect($cached->getDevices())->toHaveCount(2);
		$cached->deleteDevice($devId);
		expect($cached->getDevices())->toHaveCount(1);

		$treeId = $cached->saveTree(['name' => 't2', 'items' => []]);
		expect($cached->getTrees())->toHaveCount(2);
		$cached->deleteTree($treeId);
		expect($cached->getTrees())->toHaveCount(1);

		$cached->setPluginEnabled('mcp', true);
		expect($cached->getPlugins())->toHaveCount(2);

		expect($cached->importTemplateXml('<cacti/>', 'System Default', false))->toBeTrue();
		expect($cached->importTemplatePackage('/tmp/a.xml.gz', 'System Default', false))->toBeTrue();
		expect($cached->exportTemplateXml('host_template', 1))->toBe('<cacti/>');

		$cached->beginTransaction();
		$cached->triggerReplication('all');
		$cached->triggerPollerCacheUpdate(null);
		$cached->recordPlan(str_repeat('a', 64), 'admin', str_repeat('b', 64), 2, 1700000000);
		expect($cached->getLatestPlan())->not->toBeNull();
		$auditId = $cached->recordAudit(['actor' => 'admin', 'plan_hash' => str_repeat('a', 64)]);
		expect($auditId)->toBeGreaterThan(0);
		expect($cached->getRecentAudits(5))->toHaveCount(1);
		$cached->commit();

		$cached->beginTransaction();
		$cached->rollback();

		// beginTransaction() must clear stale snapshots so Applier::apply() sees out-of-band drift.
		$driftInner  = new InMemoryStateRepository();
		$driftCached = new ReadCachedStateRepository($driftInner);
		$driftSvc    = new CascService($driftCached, new SecretResolver());
		$driftDoc    = CascCodec::parse(CascCodec::YAML, "apiVersion: cacti.net/v1alpha1\nkind: CactiConfig\nspec:\n  sites:\n    - name: s-drift\n      city: Austin\n");
		$driftPlan   = $driftSvc->plan($driftDoc);
		$driftInner->saveSite(['name' => 's-drift', 'city' => 'Boston']);
		$driftApply  = $driftSvc->apply($driftDoc, $driftPlan->planHash, 'admin', 'cli');
		expect($driftApply->succeeded)->toBeFalse();
		expect($driftApply->errors[0])->toContain('Plan hash mismatch');
	});

it('shared secret resolution and template inspection are deduplicated', function () {
		$envLookups = 0;
		$secrets    = new SecretResolver([], static function (string $var) use (&$envLookups): string|false {
			$envLookups++;

			return $var === 'SHARED_SNMP' ? 'shared-secret-value' : false;
		});

		$repo    = new InMemoryStateRepository();
		$devices = [];

		for ($i = 1; $i <= 20; $i++) {
			$key = sprintf('dev-%02d', $i);
			$repo->saveDevice([
				'external_id'    => $key,
				'hostname'       => '10.0.0.' . $i,
				'description'    => 'Device ' . $i,
				'poller_id'      => 1,
				'site_id'        => 0,
				'snmp_version'   => 2,
				'snmp_community' => 'shared-secret-value',
			]);
			$devices[] = [
				'key'           => $key,
				'hostname'      => '10.0.0.' . $i,
				'description'   => 'Device ' . $i,
				'snmpVersion'   => 2,
				'snmpCommunity' => 'env:SHARED_SNMP',
			];
		}

		$compileCalls = 0;
		$yamlTpl      = "name: Linux\n";
		file_put_contents($this->tempDir . '/templates/linux.yaml', $yamlTpl);

		$compiler = static function (string $src, array $ctx) use (&$compileCalls): string {
			$compileCalls++;

			return '<cacti><hash_0201020123456789abcdef0123456789abcdef><name>Linux</name></hash_0201020123456789abcdef0123456789abcdef></cacti>';
		};

		$service = new CascService($repo, $secrets, new ProviderRegistry(), '1.2.31', [$compiler]);
		$doc     = new CascDocument(
			CascDocument::API_VERSION,
			CascDocument::KIND,
			['name' => 'dedup-test'],
			[
				'templates' => [['path' => 'templates/linux.yaml']],
				'devices'   => $devices,
			]
		);

		$plan = $service->plan($doc, ['baseDir' => $this->tempDir], 'test', false);
		expect($plan->hasErrors())->toBeFalse();
		expect($envLookups)->toBe(1, 'Shared env: secret across 20 devices must resolve once per plan()');
		expect($compileCalls)->toBe(1, 'TemplatesProvider::plan() must inspect/compile each template once, not twice');
	});

it('fifty sibling plugin providers dispatch and cache sorted order', function () {
		$hooks = [];
		$slugs = [];

		for ($i = 50; $i >= 1; $i--) {
			$slug    = sprintf('plug_%02d', $i);
			$slugs[] = $slug;
			$hooks[] = ['name' => $slug, 'file' => 'setup.php', 'function' => __NAMESPACE__ . '\\wm_test_performance_and_caching_test_registerBenchPlugin'];
		}

		$GLOBALS['__casc_test_slugs'] = $slugs;
		$GLOBALS['__casc_test_idx']   = 0;

		$registry = new ProviderRegistry();
		$registry->dispatchHooks($hooks);

		$all1 = $registry->all();
		$all2 = $registry->all();

		expect($all1)->toHaveCount(50);
		expect($all1[0]->slug)->toBe('plug_01');
		expect($all1[49]->slug)->toBe('plug_50');
		expect($all2)->toBe($all1);
		expect($registry->faults())->toBe([]);
	});

it('xml codec round trips control escapes and special characters', function () {
		$doc = new CascDocument(
			CascDocument::API_VERSION,
			CascDocument::KIND,
			[
				'name' => 'xml-edge & "quotes" <tag>',
			],
			[
				'sites' => [
					[
						'name'  => "site\t1",
						'notes' => "line1\r\nline2 & <xml> > 'single'",
					],
				],
			]
		);

		$xml    = CascCodec::write(CascCodec::XML, $doc);
		$parsed = CascCodec::parse(CascCodec::XML, $xml);
		expect($parsed->toCanonicalArray())->toBe($doc->toCanonicalArray());

		// Empty root sections emit self-closing root element that parses back cleanly.
		$emptyXml    = XmlCodec::write(['apiVersion' => CascDocument::API_VERSION, 'kind' => CascDocument::KIND]);
		$emptyParsed = XmlCodec::parse($emptyXml);
		expect($emptyParsed->data['apiVersion'])->toBe(CascDocument::API_VERSION);
	});
