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
use Somethingwithproof\Casc\Engine\CascService;
use Somethingwithproof\Casc\Engine\PlanAction;
use Somethingwithproof\Casc\Engine\Planner;
use Somethingwithproof\Casc\Repository\InMemoryStateRepository;
use Somethingwithproof\Casc\Secret\SecretResolver;

it('topological order deterministic plan hash and transactional apply', function () {
		$repo    = new InMemoryStateRepository();
		$secrets = new SecretResolver([], static fn (string $k): string|false => match ($k) {
			'SNMP_PASS'   => 's3cr3t-auth',
			'POLLER_PASS' => 'p0ll3r-db-pass',
			default       => false,
		});

		$service = new CascService($repo, $secrets);

		$yaml = <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
metadata:
  name: prod-cluster
spec:
  settings:
    allowlistMode: merge
    values:
      poller_interval: 60
      snmp_password: 'env:SNMP_PASS'
  sites:
    - name: sjc1
      city: San Jose
      country: US
  pollers:
    - name: Main Poller
      hostname: main.internal
      processes: 4
      threads: 8
    - name: sjc1-remote
      hostname: remote.internal
      dbhost: remote.internal
      dbpass: 'env:POLLER_PASS'
  devices:
    - key: edge-01
      hostname: 198.51.100.10
      description: Edge Router 01
      site: sjc1
      poller: sjc1-remote
      snmpVersion: 3
      snmpUsername: cacti_ro
      snmpPassword: 'env:SNMP_PASS'
  trees:
    - name: Core Network
      enabled: true
      sortType: natural
      items:
        - header: SJC1
          children:
            - device: edge-01
  plugins:
    installed:
      - slug: doctor
        enabled: true
reference:
  paths:
    path_rrdtool: /usr/bin/rrdtool
YAML;

		$doc   = CascCodec::parse(CascCodec::YAML, $yaml);
		$plan1 = $service->plan($doc);
		$plan2 = $service->plan($doc);

		expect($plan1->hasErrors())->toBeFalse();
		expect($plan1->hasChanges())->toBeTrue();
		expect($plan2->planHash)->toBe($plan1->planHash);

		// Verify topological domain ordering of mutation actions.
		$mutationDomains = [];

		foreach ($plan1->actions as $action) {
			if ($action->isMutation()) {
				$mutationDomains[] = $action->domain;
			}
		}

		$orderIndex = array_flip(Planner::TOPOLOGICAL_ORDER);
		$lastIdx    = -1;

		foreach ($mutationDomains as $dom) {
			expect($orderIndex)->toHaveKey($dom);
			expect($orderIndex[$dom])->toBeGreaterThanOrEqual($lastIdx);
			$lastIdx = $orderIndex[$dom];
		}

		// Verify secrets are never printed in plan text/JSON.
		$planText = $plan1->formatText();
		expect($planText)->not->toContain('s3cr3t-auth');
		expect($planText)->not->toContain('p0ll3r-db-pass');

		// Apply with confirmed plan hash.
		$result = $service->apply($doc, $plan1->planHash, 'admin', 'cli');

		expect($result->succeeded)->toBeTrue();
		expect($result->replicationTriggered)->toBeTrue();
		expect($result->pollerCacheUpdated)->toBeTrue();
		expect($result->auditId)->toBeGreaterThan(0);
		expect($repo->replications)->toBe(['all']);
		expect($repo->pollerCacheUpdates)->toBe([null]);
		expect($repo->settings['snmp_password'])->toBe('s3cr3t-auth');
		expect($repo->pollers[2]['dbpass'])->toBe('p0ll3r-db-pass');

		// Audit entry must not contain resolved plaintext secrets.
		$auditJson = (string) ($repo->audits[0]['summary_json'] ?? '');
		expect($auditJson)->not->toContain('s3cr3t-auth');
		expect($auditJson)->not->toContain('p0ll3r-db-pass');

		// Re-planning after apply must be a clean zero-change no-op (only reference warning).
		$planAfter = $service->plan($doc);
		expect($planAfter->hasChanges())->toBeFalse();

		// Exporting live state (omitSecrets) and re-planning must report zero drift across both YAML and XML.
		$exportedYaml = $service->export(CascCodec::YAML, ['omitSecrets' => true]);
		$exportedXml  = $service->export(CascCodec::XML, ['omitSecrets' => true]);
		expect($service->plan(CascCodec::parse(CascCodec::YAML, $exportedYaml))->hasChanges())->toBeFalse();
		expect($service->plan(CascCodec::parse(CascCodec::XML, $exportedXml))->hasChanges())->toBeFalse();
	});

it('failed replication reports committed changes and records failed audit', function () {
		$repo = new InMemoryStateRepository();
		$service = new CascService($repo, new SecretResolver());
		$doc = CascCodec::parse(CascCodec::YAML, "apiVersion: cacti.net/v1alpha1\nkind: CactiConfig\nspec:\n  sites:\n    - name: test-site\n      city: Toronto\n");
		$plan = $service->plan($doc);
		$repo->failOnOperation = 'triggerReplication';
		$result = $service->apply($doc, $plan->planHash, 'operator', 'cli');
		expect($result->succeeded)->toBeFalse();
		expect($result->replicationTriggered)->toBeFalse();
		expect($result->applied)->not->toBeEmpty();
		expect($result->errors[0])->toContain('Configuration committed');
		expect($repo->audits[0]['status'])->toBe('failed');
		expect($service->plan($doc)->hasChanges())->toBeFalse();
	});

it('failed audit preserves committed and drifted outcomes', function () {
		$repo = new InMemoryStateRepository();
		$service = new CascService($repo, new SecretResolver());
		$doc = CascCodec::parse(CascCodec::YAML, "apiVersion: cacti.net/v1alpha1\nkind: CactiConfig\nspec:\n  sites:\n    - name: audit-test\n");
		$plan = $service->plan($doc);
		$repo->failOnOperation = 'recordAudit';
		$refused = $service->apply($doc, str_repeat('0', 64));
		expect($refused->errors[0])->toContain('Plan hash mismatch');
		expect($refused->errors[1])->toContain('audit');
		expect($refused->auditId)->toBe(0);
		expect($refused->applied)->toBe([]);

		$result = $service->apply($doc, $plan->planHash);
		expect($result->succeeded)->toBeFalse();
		expect($result->auditId)->toBe(0);
		expect($result->applied)->toHaveCount(1);
		expect($result->replicationTriggered)->toBeTrue();
		expect($result->errors)->toBe(['Configuration committed. Could not record the apply audit.']);
		$after = $service->plan($doc);
		expect($after->hasChanges())->toBeFalse();
		$noop = $service->apply($doc, $after->planHash);
		expect($noop->succeeded)->toBeFalse();
		expect($noop->errors)->toBe(['Could not record the apply audit.']);
	});

it('apply aborts when live state drifts after plan', function () {
		$repo    = new InMemoryStateRepository();
		$service = new CascService($repo, new SecretResolver());

		$yaml = <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
spec:
  sites:
    - name: fra1
      city: Frankfurt
YAML;

		$doc  = CascCodec::parse(CascCodec::YAML, $yaml);
		$plan = $service->plan($doc);

		// Simulate concurrent out-of-band DB change after planning.
		$repo->saveSite(['name' => 'fra1', 'city' => 'Berlin']);

		$result = $service->apply($doc, $plan->planHash, 'operator', 'cli');

		expect($result->succeeded)->toBeFalse();
		expect($result->errors[0])->toContain('Plan hash mismatch');
		expect($repo->sites[1]['city'])->toBe('Berlin');
		expect($repo->audits[0]['status'])->toBe('drifted');
	});

it('apply rolls back atomically on mid apply failure', function () {
		$repo    = new InMemoryStateRepository();
		$service = new CascService($repo, new SecretResolver());

		$yaml = <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
spec:
  settings:
    values:
      poller_interval: 60
  sites:
    - name: iad1
      city: Ashburn
YAML;

		$doc  = CascCodec::parse(CascCodec::YAML, $yaml);
		$plan = $service->plan($doc);

		$repo->failOnOperation = 'saveSite';
		$result                = $service->apply($doc, $plan->planHash, 'admin', 'cli');

		expect($result->succeeded)->toBeFalse();
		expect($repo->settings)->not->toHaveKey('poller_interval');
		expect($repo->sites)->toBe([]);
		expect($repo->replications)->toBe([]);
		expect($repo->audits[0]['status'])->toBe('failed');
	});

it('additive default and prune opt in protects primary poller', function () {
		$repo = new InMemoryStateRepository();
		$repo->saveSite(['name' => 'keep-me', 'city' => 'Austin']);
		$repo->saveSite(['name' => 'prune-me', 'city' => 'Dallas']);
		$repo->savePoller(['name' => 'remote-old', 'hostname' => 'old.internal']);

		$service = new CascService($repo, new SecretResolver());

		$yaml = <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
spec:
  sites:
    - name: keep-me
      city: Austin
  pollers:
    - name: remote-new
      hostname: new.internal
YAML;

		$doc = CascCodec::parse(CascCodec::YAML, $yaml);

		// Default additive mode must not delete prune-me or remote-old.
		$planDefault = $service->plan($doc);
		expect($planDefault->counts()['delete'])->toBe(0);

		// Explicit prune mode deletes prune-me & remote-old, but protects Main Poller (id=1).
		$planPrune = $service->plan($doc, ['prune' => ['sites', 'pollers']]);
		expect($planPrune->counts()['delete'])->toBe(2);
		expect($planPrune->counts()['warning'])->toBe(1);

		$apply = $service->apply($doc, $planPrune->planHash, 'admin', 'cli', ['prune' => ['sites', 'pollers']]);
		expect($apply->succeeded)->toBeTrue();
		expect($repo->pollers)->toHaveKey(1);
		expect($repo->sites)->toHaveCount(1);
		expect(array_values($repo->sites)[0]['name'])->toBe('keep-me');
	});

it('schema rejects auto increment id in manifest', function () {
		$yaml = <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
spec:
  sites:
    - id: 42
      name: bad-site
YAML;

		expect(static function () use ($yaml): void {
			CascCodec::parse(CascCodec::YAML, $yaml);
		})->toThrow(CodecException::class, 'Auto-increment "id" is forbidden');
	});

it('duplicate site names in database fail plan', function () {
		$repo = new InMemoryStateRepository();
		$repo->saveSite(['name' => 'dup', 'city' => 'A']);
		$repo->saveSite(['name' => 'dup', 'city' => 'B']);

		$service = new CascService($repo, new SecretResolver());
		$doc     = CascCodec::parse(CascCodec::YAML, "apiVersion: cacti.net/v1alpha1\nkind: CactiConfig\nspec:\n  sites:\n    - name: dup\n");

		$plan = $service->plan($doc);
		expect($plan->hasErrors())->toBeTrue();
		expect($plan->actions[0]->operation)->toBe(PlanAction::ERROR);
	});

it('external links provider round trips safe paths and plans prune', function () {
		$repo    = new InMemoryStateRepository();
		$service = new CascService($repo, new SecretResolver());
		$yaml = <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
spec:
  external_links:
    - contentFile: status/overview.php
      title: Status
      style: CONSOLE
      sortOrder: 3
      refresh: 60
    - contentFile: https://example.test/metrics
      title: Metrics
      style: TAB
      enabled: false
      extendedStyle: report-tab
YAML;
		$doc  = CascCodec::parse(CascCodec::YAML, $yaml);
		$plan = $service->plan($doc);

		expect($plan->hasErrors())->toBeFalse();
		expect($plan->counts()['create'])->toBe(2);
		$result = $service->apply($doc, $plan->planHash, 'admin', 'cli');
		expect($result->succeeded)->toBeTrue();
		expect($result->replicationTriggered)->toBeTrue();
		expect($repo->externalLinks[1]['enabled'])->toBe('on');
		expect($repo->externalLinks[2]['enabled'])->toBe('');
		expect($repo->externalLinks[1]['refresh'])->toBe(60);

		$exported = $service->export(CascCodec::YAML);
		expect($service->plan(CascCodec::parse(CascCodec::YAML, $exported))->hasChanges())->toBeFalse();

		$unsafe = CascCodec::parse(CascCodec::YAML, "apiVersion: cacti.net/v1alpha1\nkind: CactiConfig\nspec:\n  external_links:\n    - contentFile: ../config.php\n      title: Unsafe\n      style: CONSOLE\n");
		expect($service->plan($unsafe)->hasErrors())->toBeTrue();
		$unexpected = CascCodec::parse(CascCodec::YAML, "apiVersion: cacti.net/v1alpha1\nkind: CactiConfig\nspec:\n  external_links:\n    - contentFile: status/other.php\n      title: Unexpected\n      style: CONSOLE\n      arbitrary: value\n");
		expect($service->plan($unexpected)->hasErrors())->toBeTrue();
		$provider = new \Somethingwithproof\Casc\Provider\ExternalLinksProvider();
		$secrets = new SecretResolver();
		$link = ['contentFile' => '123', 'title' => str_repeat('x', 20), 'style' => 'CONSOLE'];
		expect($provider->validate([$link + ['sortOrder' => 0]], $secrets))->toBe([]);
		expect($provider->validate([array_merge($link, ['contentFile' => 'https://example.test/a b'])], $secrets))->not->toBeEmpty();
		expect($provider->validate([array_merge($link, ['contentFile' => 'https://example.test/a%20b'])], $secrets))->toBe([]);
		expect($provider->validate([array_merge($link, ['title' => ' ' . $link['title']])], $secrets))->not->toBeEmpty();
		expect($provider->validate([$link + ['sortOrder' => null]], $secrets))->not->toBeEmpty();
		$numericRepo = new InMemoryStateRepository();
		$numericRepo->saveExternalLink(['id' => 1, 'contentfile' => '123', 'enabled' => null]);
		$provider->apply($numericRepo, [$link], $secrets);
		expect($numericRepo->externalLinks[1]['enabled'])->toBe('');
		$actions = $provider->plan($numericRepo, [], $secrets, ['prune' => ['external_links']]);
		expect($actions[0]->operation)->toBe(PlanAction::DELETE);
		expect($actions[0]->naturalKey)->toBe('123');
		$outOfRange = CascCodec::parse(CascCodec::YAML, "apiVersion: cacti.net/v1alpha1\nkind: CactiConfig\nspec:\n  external_links:\n    - contentFile: status/other.php\n      title: Too long refresh\n      style: CONSOLE\n      refresh: 4294967296\n");
		expect($service->plan($outOfRange)->hasErrors())->toBeTrue();

		$pruneDocument = CascCodec::parse(CascCodec::YAML, "apiVersion: cacti.net/v1alpha1\nkind: CactiConfig\nspec:\n  external_links:\n    - contentFile: status/overview.php\n      title: Status\n      style: CONSOLE\n");
		$prune = $service->plan($pruneDocument, ['prune' => ['external_links']]);
		expect($prune->counts()['delete'])->toBe(1);
	});

it('isolated device and poller field updates including clearing associations', function () {
		$repo = new InMemoryStateRepository();
		$repo->savePoller([
			'name'          => 'remote-1',
			'hostname'      => 'poller1.internal',
			'dbretries'     => 2,
			'dbssl'         => '',
			'processes'     => 2,
			'threads'       => 4,
			'sync_interval' => 7200,
		]);
		$repo->saveDevice([
			'external_id'          => 'rtr-1',
			'hostname'             => '10.10.0.1',
			'description'          => 'Router 1',
			'poller_id'            => 1,
			'site_id'              => 0,
			'snmp_version'         => 3,
			'snmp_username'        => 'cacti_ro',
			'snmp_context'         => 'ctx-old',
			'snmp_engine_id'       => '80000001',
			'data_queries'         => ['Interface Stats'],
			'graph_templates'      => ['Uptime'],
		]);

		$service = new CascService($repo, new SecretResolver());

		// 1. Isolated device updates (snmpContext, snmpEngineId, dataQueries, graphTemplates) including clearing lists.
		$deviceCases = [
			'snmpContext' => [
				'snmpContext' => 'ctx-new',
			],
			'snmpEngineId' => [
				'snmpEngineId' => '80000002',
			],
			'dataQueries_change' => [
				'dataQueries' => ['Host MIB - CPU'],
			],
			'dataQueries_clear' => [
				'dataQueries' => [],
			],
			'graphTemplates_change' => [
				'graphTemplates' => ['Load Average'],
			],
			'graphTemplates_clear' => [
				'graphTemplates' => [],
			],
		];

		foreach ($deviceCases as $field => $patch) {
			$doc = new \Somethingwithproof\Casc\Model\CascDocument(
				\Somethingwithproof\Casc\Model\CascDocument::API_VERSION,
				\Somethingwithproof\Casc\Model\CascDocument::KIND,
				[],
				[
					'devices' => [
						array_merge([
							'key'          => 'rtr-1',
							'hostname'     => '10.10.0.1',
							'description'  => 'Router 1',
							'snmpVersion'  => 3,
							'snmpUsername' => 'cacti_ro',
						], $patch),
					],
				]
			);
			$plan = $service->plan($doc);
			expect($plan->hasErrors())->toBeFalse();
			expect($plan->counts()['update'])->toBe(1, 'Expected isolated UPDATE for ' . $field);

			$apply = $service->apply($doc, $plan->planHash, 'admin', 'cli');
			expect($apply->succeeded)->toBeTrue();
			expect($service->plan($doc)->hasChanges())->toBeFalse();
		}

		$savedDevice = $repo->getDevices()[0];
		expect($savedDevice['snmp_context'])->toBe('ctx-new');
		expect($savedDevice['snmp_engine_id'])->toBe('80000002');
		expect($savedDevice['data_queries'])->toBe([]);
		expect($savedDevice['graph_templates'])->toBe([]);

		// 2. Isolated poller dbretries and dbssl updates.
		$pollerCases = [
			'dbretries' => "      dbretries: 5\n",
			'dbssl'     => "      dbssl: 'on'\n",
		];

		foreach ($pollerCases as $field => $snippet) {
			$yaml = "apiVersion: cacti.net/v1alpha1\nkind: CactiConfig\nspec:\n  pollers:\n    - name: remote-1\n" . $snippet;
			$doc  = CascCodec::parse(CascCodec::YAML, $yaml);
			$plan = $service->plan($doc);
			expect($plan->hasErrors())->toBeFalse();
			expect($plan->counts()['update'])->toBe(1, 'Expected isolated poller UPDATE for ' . $field);

			$apply = $service->apply($doc, $plan->planHash, 'admin', 'cli');
			expect($apply->succeeded)->toBeTrue();
			expect($service->plan($doc)->hasChanges())->toBeFalse();
		}

		expect($repo->pollers[2]['dbretries'])->toBe(5);
		expect($repo->pollers[2]['dbssl'])->toBe('on');
	});

it('applier ignores caller supplied planned actions and plan hash and supports numeric resource names', function () {
		$repo    = new InMemoryStateRepository();
		$service = new CascService($repo, new SecretResolver());

		$yaml = <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
spec:
  sites:
    - name: "123"
      city: Numeric Site
  pollers:
    - name: "456"
      hostname: poller456.internal
  devices:
    - key: num-dev
      hostname: 10.20.0.1
      description: Numeric Ref Device
      site: "123"
      poller: "456"
      snmpVersion: 2
      snmpCommunity: public
YAML;

		$doc  = CascCodec::parse(CascCodec::YAML, $yaml);
		$plan = $service->plan($doc);
		expect($plan->hasErrors())->toBeFalse();
		expect($plan->counts()['create'])->toBe(3);

		// Caller attempting to inject plannedActions => [] or forged planHash must not suppress apply.
		$apply = $service->apply($doc, $plan->planHash, 'admin', 'cli', [
			'plannedActions' => [],
			'planHash'       => str_repeat('0', 64),
		]);
		expect($apply->succeeded)->toBeTrue();
		expect($apply->applied)->toHaveCount(3);
		expect($repo->getSites())->toHaveCount(1);
		expect($repo->getDevices())->toHaveCount(1);
		expect($service->plan($doc)->hasChanges())->toBeFalse();

		// Padded site and poller references trim consistently across plan, diff, and apply.
		$paddedYaml = <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
spec:
  devices:
    - key: padded-dev
      hostname: 10.20.0.2
      description: Padded Ref Device
      site: " 123 "
      poller: " 456 "
      snmpVersion: 2
      snmpCommunity: public
YAML;
		$paddedDoc   = CascCodec::parse(CascCodec::YAML, $paddedYaml);
		$paddedPlan  = $service->plan($paddedDoc);
		expect($paddedPlan->hasErrors())->toBeFalse();
		$paddedApply = $service->apply($paddedDoc, $paddedPlan->planHash, 'admin', 'cli');
		expect($paddedApply->succeeded)->toBeTrue();
		expect($repo->devices[2]['site_id'])->toBe(1);
		expect($repo->devices[2]['poller_id'])->toBe(2);
		expect($service->plan($paddedDoc)->hasChanges())->toBeFalse();
	});

it('in memory state repository get latest plan honors last write on timestamp tie', function () {
		$repo  = new InMemoryStateRepository();
		$hashA = str_repeat('a', 64);
		$hashB = str_repeat('b', 64);
		$mHash = str_repeat('c', 64);

		$repo->recordPlan($hashA, 'alice', $mHash, 1, 1700000100);
		$repo->recordPlan($hashB, 'bob', $mHash, 2, 1700000100);
		$repo->recordPlan($hashA, 'carol', $mHash, 3, 1700000100);

		$latest = $repo->getLatestPlan();
		expect($latest)->not->toBeNull();
		expect($latest['plan_hash'])->toBe($hashA);
		expect($latest['actor'])->toBe('carol');
		expect($latest['action_count'])->toBe(3);
	});
