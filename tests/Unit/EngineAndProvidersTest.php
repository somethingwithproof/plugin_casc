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

use PHPUnit\Framework\TestCase;
use Somethingwithproof\Casc\Codec\CascCodec;
use Somethingwithproof\Casc\Codec\CodecException;
use Somethingwithproof\Casc\Engine\CascService;
use Somethingwithproof\Casc\Engine\PlanAction;
use Somethingwithproof\Casc\Engine\Planner;
use Somethingwithproof\Casc\Repository\InMemoryStateRepository;
use Somethingwithproof\Casc\Secret\SecretResolver;

final class EngineAndProvidersTest extends TestCase {
	public function testTopologicalOrderDeterministicPlanHashAndTransactionalApply(): void {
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

		$this->assertFalse($plan1->hasErrors());
		$this->assertTrue($plan1->hasChanges());
		$this->assertSame($plan1->planHash, $plan2->planHash);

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
			$this->assertArrayHasKey($dom, $orderIndex);
			$this->assertGreaterThanOrEqual($lastIdx, $orderIndex[$dom], 'Out-of-order domain: ' . $dom);
			$lastIdx = $orderIndex[$dom];
		}

		// Verify secrets are never printed in plan text/JSON.
		$planText = $plan1->formatText();
		$this->assertStringNotContainsString('s3cr3t-auth', $planText);
		$this->assertStringNotContainsString('p0ll3r-db-pass', $planText);

		// Apply with confirmed plan hash.
		$result = $service->apply($doc, $plan1->planHash, 'admin', 'cli');

		$this->assertTrue($result->succeeded);
		$this->assertTrue($result->replicationTriggered);
		$this->assertTrue($result->pollerCacheUpdated);
		$this->assertGreaterThan(0, $result->auditId);
		$this->assertSame(['all'], $repo->replications);
		$this->assertSame([null], $repo->pollerCacheUpdates);
		$this->assertSame('s3cr3t-auth', $repo->settings['snmp_password']);
		$this->assertSame('p0ll3r-db-pass', $repo->pollers[2]['dbpass']);

		// Audit entry must not contain resolved plaintext secrets.
		$auditJson = (string) ($repo->audits[0]['summary_json'] ?? '');
		$this->assertStringNotContainsString('s3cr3t-auth', $auditJson);
		$this->assertStringNotContainsString('p0ll3r-db-pass', $auditJson);

		// Re-planning after apply must be a clean zero-change no-op (only reference warning).
		$planAfter = $service->plan($doc);
		$this->assertFalse($planAfter->hasChanges());

		// Exporting live state (omitSecrets) and re-planning must report zero drift across both YAML and XML.
		$exportedYaml = $service->export(CascCodec::YAML, ['omitSecrets' => true]);
		$exportedXml  = $service->export(CascCodec::XML, ['omitSecrets' => true]);
		$this->assertFalse($service->plan(CascCodec::parse(CascCodec::YAML, $exportedYaml))->hasChanges());
		$this->assertFalse($service->plan(CascCodec::parse(CascCodec::XML, $exportedXml))->hasChanges());
	}

	public function testFailedReplicationReportsCommittedChangesAndRecordsFailedAudit(): void {
		$repo = new InMemoryStateRepository();
		$service = new CascService($repo, new SecretResolver());
		$doc = CascCodec::parse(CascCodec::YAML, "apiVersion: cacti.net/v1alpha1\nkind: CactiConfig\nspec:\n  sites:\n    - name: test-site\n      city: Toronto\n");
		$plan = $service->plan($doc);
		$repo->failOnOperation = 'triggerReplication';
		$result = $service->apply($doc, $plan->planHash, 'operator', 'cli');
		$this->assertFalse($result->succeeded);
		$this->assertFalse($result->replicationTriggered);
		$this->assertNotEmpty($result->applied);
		$this->assertStringContainsString('Configuration committed', $result->errors[0]);
		$this->assertSame('failed', $repo->audits[0]['status']);
		$this->assertFalse($service->plan($doc)->hasChanges());
	}

	public function testFailedAuditPreservesCommittedAndDriftedOutcomes(): void {
		$repo = new InMemoryStateRepository();
		$service = new CascService($repo, new SecretResolver());
		$doc = CascCodec::parse(CascCodec::YAML, "apiVersion: cacti.net/v1alpha1\nkind: CactiConfig\nspec:\n  sites:\n    - name: audit-test\n");
		$plan = $service->plan($doc);
		$repo->failOnOperation = 'recordAudit';
		$refused = $service->apply($doc, str_repeat('0', 64));
		$this->assertStringContainsString('Plan hash mismatch', $refused->errors[0]);
		$this->assertStringContainsString('audit', $refused->errors[1]);
		$this->assertSame(0, $refused->auditId);
		$this->assertSame([], $refused->applied);

		$result = $service->apply($doc, $plan->planHash);
		$this->assertFalse($result->succeeded);
		$this->assertSame(0, $result->auditId);
		$this->assertCount(1, $result->applied);
		$this->assertTrue($result->replicationTriggered);
		$this->assertSame(['Configuration committed. Could not record the apply audit.'], $result->errors);
		$after = $service->plan($doc);
		$this->assertFalse($after->hasChanges());
		$noop = $service->apply($doc, $after->planHash);
		$this->assertFalse($noop->succeeded);
		$this->assertSame(['Could not record the apply audit.'], $noop->errors);
	}

	public function testApplyAbortsWhenLiveStateDriftsAfterPlan(): void {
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

		$this->assertFalse($result->succeeded);
		$this->assertStringContainsString('Plan hash mismatch', $result->errors[0]);
		$this->assertSame('Berlin', $repo->sites[1]['city']);
		$this->assertSame('drifted', $repo->audits[0]['status']);
	}

	public function testApplyRollsBackAtomicallyOnMidApplyFailure(): void {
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

		$this->assertFalse($result->succeeded);
		$this->assertArrayNotHasKey('poller_interval', $repo->settings, 'Transaction rollback must revert earlier settings write');
		$this->assertSame([], $repo->sites);
		$this->assertSame([], $repo->replications);
		$this->assertSame('failed', $repo->audits[0]['status']);
	}

	public function testAdditiveDefaultAndPruneOptInProtectsPrimaryPoller(): void {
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
		$this->assertSame(0, $planDefault->counts()['delete']);

		// Explicit prune mode deletes prune-me & remote-old, but protects Main Poller (id=1).
		$planPrune = $service->plan($doc, ['prune' => ['sites', 'pollers']]);
		$this->assertSame(2, $planPrune->counts()['delete']);
		$this->assertSame(1, $planPrune->counts()['warning']);

		$apply = $service->apply($doc, $planPrune->planHash, 'admin', 'cli', ['prune' => ['sites', 'pollers']]);
		$this->assertTrue($apply->succeeded);
		$this->assertArrayHasKey(1, $repo->pollers, 'Primary poller id=1 must never be pruned');
		$this->assertCount(1, $repo->sites);
		$this->assertSame('keep-me', array_values($repo->sites)[0]['name']);
	}

	public function testSchemaRejectsAutoIncrementIdInManifest(): void {
		$yaml = <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
spec:
  sites:
    - id: 42
      name: bad-site
YAML;

		$this->expectException(CodecException::class);
		$this->expectExceptionMessage('Auto-increment "id" is forbidden');
		CascCodec::parse(CascCodec::YAML, $yaml);
	}

	public function testDuplicateSiteNamesInDatabaseFailPlan(): void {
		$repo = new InMemoryStateRepository();
		$repo->saveSite(['name' => 'dup', 'city' => 'A']);
		$repo->saveSite(['name' => 'dup', 'city' => 'B']);

		$service = new CascService($repo, new SecretResolver());
		$doc     = CascCodec::parse(CascCodec::YAML, "apiVersion: cacti.net/v1alpha1\nkind: CactiConfig\nspec:\n  sites:\n    - name: dup\n");

		$plan = $service->plan($doc);
		$this->assertTrue($plan->hasErrors());
		$this->assertSame(PlanAction::ERROR, $plan->actions[0]->operation);
	}

	public function testExternalLinksProviderRoundTripsSafePathsAndPlansPrune(): void {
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

		$this->assertFalse($plan->hasErrors());
		$this->assertSame(2, $plan->counts()['create']);
		$result = $service->apply($doc, $plan->planHash, 'admin', 'cli');
		$this->assertTrue($result->succeeded);
		$this->assertTrue($result->replicationTriggered);
		$this->assertSame('on', $repo->externalLinks[1]['enabled']);
		$this->assertSame('', $repo->externalLinks[2]['enabled']);
		$this->assertSame(60, $repo->externalLinks[1]['refresh']);

		$exported = $service->export(CascCodec::YAML);
		$this->assertFalse($service->plan(CascCodec::parse(CascCodec::YAML, $exported))->hasChanges());

		$unsafe = CascCodec::parse(CascCodec::YAML, "apiVersion: cacti.net/v1alpha1\nkind: CactiConfig\nspec:\n  external_links:\n    - contentFile: ../config.php\n      title: Unsafe\n      style: CONSOLE\n");
		$this->assertTrue($service->plan($unsafe)->hasErrors());
		$unexpected = CascCodec::parse(CascCodec::YAML, "apiVersion: cacti.net/v1alpha1\nkind: CactiConfig\nspec:\n  external_links:\n    - contentFile: status/other.php\n      title: Unexpected\n      style: CONSOLE\n      arbitrary: value\n");
		$this->assertTrue($service->plan($unexpected)->hasErrors());
		$provider = new \Somethingwithproof\Casc\Provider\ExternalLinksProvider();
		$secrets = new SecretResolver();
		$link = ['contentFile' => '123', 'title' => str_repeat('x', 20), 'style' => 'CONSOLE'];
		$this->assertSame([], $provider->validate([$link + ['sortOrder' => 0]], $secrets));
		$this->assertNotEmpty($provider->validate([array_merge($link, ['contentFile' => 'https://example.test/a b'])], $secrets));
		$this->assertSame([], $provider->validate([array_merge($link, ['contentFile' => 'https://example.test/a%20b'])], $secrets));
		$this->assertNotEmpty($provider->validate([array_merge($link, ['title' => ' ' . $link['title']])], $secrets));
		$this->assertNotEmpty($provider->validate([$link + ['sortOrder' => null]], $secrets));
		$numericRepo = new InMemoryStateRepository();
		$numericRepo->saveExternalLink(['id' => 1, 'contentfile' => '123', 'enabled' => null]);
		$provider->apply($numericRepo, [$link], $secrets);
		$this->assertSame('', $numericRepo->externalLinks[1]['enabled']);
		$actions = $provider->plan($numericRepo, [], $secrets, ['prune' => ['external_links']]);
		$this->assertSame(PlanAction::DELETE, $actions[0]->operation);
		$this->assertSame('123', $actions[0]->naturalKey);
		$outOfRange = CascCodec::parse(CascCodec::YAML, "apiVersion: cacti.net/v1alpha1\nkind: CactiConfig\nspec:\n  external_links:\n    - contentFile: status/other.php\n      title: Too long refresh\n      style: CONSOLE\n      refresh: 4294967296\n");
		$this->assertTrue($service->plan($outOfRange)->hasErrors());

		$pruneDocument = CascCodec::parse(CascCodec::YAML, "apiVersion: cacti.net/v1alpha1\nkind: CactiConfig\nspec:\n  external_links:\n    - contentFile: status/overview.php\n      title: Status\n      style: CONSOLE\n");
		$prune = $service->plan($pruneDocument, ['prune' => ['external_links']]);
		$this->assertSame(1, $prune->counts()['delete']);
	}

	public function testIsolatedDeviceAndPollerFieldUpdatesIncludingClearingAssociations(): void {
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
			$this->assertFalse($plan->hasErrors(), $field . ': ' . $plan->formatText());
			$this->assertSame(1, $plan->counts()['update'], 'Expected isolated UPDATE for ' . $field);

			$apply = $service->apply($doc, $plan->planHash, 'admin', 'cli');
			$this->assertTrue($apply->succeeded, $field);
			$this->assertFalse($service->plan($doc)->hasChanges(), 'Expected zero drift after applying ' . $field);
		}

		$savedDevice = $repo->getDevices()[0];
		$this->assertSame('ctx-new', $savedDevice['snmp_context']);
		$this->assertSame('80000002', $savedDevice['snmp_engine_id']);
		$this->assertSame([], $savedDevice['data_queries']);
		$this->assertSame([], $savedDevice['graph_templates']);

		// 2. Isolated poller dbretries and dbssl updates.
		$pollerCases = [
			'dbretries' => "      dbretries: 5\n",
			'dbssl'     => "      dbssl: 'on'\n",
		];

		foreach ($pollerCases as $field => $snippet) {
			$yaml = "apiVersion: cacti.net/v1alpha1\nkind: CactiConfig\nspec:\n  pollers:\n    - name: remote-1\n" . $snippet;
			$doc  = CascCodec::parse(CascCodec::YAML, $yaml);
			$plan = $service->plan($doc);
			$this->assertFalse($plan->hasErrors(), $field . ': ' . $plan->formatText());
			$this->assertSame(1, $plan->counts()['update'], 'Expected isolated poller UPDATE for ' . $field);

			$apply = $service->apply($doc, $plan->planHash, 'admin', 'cli');
			$this->assertTrue($apply->succeeded, $field);
			$this->assertFalse($service->plan($doc)->hasChanges(), 'Expected zero drift after applying poller ' . $field);
		}

		$this->assertSame(5, $repo->pollers[2]['dbretries']);
		$this->assertSame('on', $repo->pollers[2]['dbssl']);
	}

	public function testApplierIgnoresCallerSuppliedPlannedActionsAndPlanHashAndSupportsNumericResourceNames(): void {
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
		$this->assertFalse($plan->hasErrors(), $plan->formatText());
		$this->assertSame(3, $plan->counts()['create']);

		// Caller attempting to inject plannedActions => [] or forged planHash must not suppress apply.
		$apply = $service->apply($doc, $plan->planHash, 'admin', 'cli', [
			'plannedActions' => [],
			'planHash'       => str_repeat('0', 64),
		]);
		$this->assertTrue($apply->succeeded, implode('; ', $apply->errors));
		$this->assertCount(3, $apply->applied);
		$this->assertCount(1, $repo->getSites());
		$this->assertCount(1, $repo->getDevices());
		$this->assertFalse($service->plan($doc)->hasChanges());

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
		$this->assertFalse($paddedPlan->hasErrors(), $paddedPlan->formatText());
		$paddedApply = $service->apply($paddedDoc, $paddedPlan->planHash, 'admin', 'cli');
		$this->assertTrue($paddedApply->succeeded, implode('; ', $paddedApply->errors));
		$this->assertSame(1, $repo->devices[2]['site_id']);
		$this->assertSame(2, $repo->devices[2]['poller_id']);
		$this->assertFalse($service->plan($paddedDoc)->hasChanges());
	}

	public function testInMemoryStateRepositoryGetLatestPlanHonorsLastWriteOnTimestampTie(): void {
		$repo  = new InMemoryStateRepository();
		$hashA = str_repeat('a', 64);
		$hashB = str_repeat('b', 64);
		$mHash = str_repeat('c', 64);

		$repo->recordPlan($hashA, 'alice', $mHash, 1, 1700000100);
		$repo->recordPlan($hashB, 'bob', $mHash, 2, 1700000100);
		$repo->recordPlan($hashA, 'carol', $mHash, 3, 1700000100);

		$latest = $repo->getLatestPlan();
		$this->assertNotNull($latest);
		$this->assertSame($hashA, $latest['plan_hash']);
		$this->assertSame('carol', $latest['actor']);
		$this->assertSame(3, $latest['action_count']);
	}
}
