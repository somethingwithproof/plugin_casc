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

namespace Somethingwithproof\Casc\Tests\Integration;

use Somethingwithproof\Casc\Codec\CascCodec;
use Somethingwithproof\Casc\Metrics\CascMetricsCollector;
use Somethingwithproof\Casc\Pages;
use Somethingwithproof\Casc\Schema;
use Somethingwithproof\Casc\Settings;

it('schema hooks realms and end to end plan apply', function () {
		$schema = new Schema(false);
		expect($schema->isCurrent())->toBeTrue();
		expect($schema->hooksRegistered())->toBeTrue();

		$realmCount = (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_realms WHERE plugin = ?', ['casc']);
		expect($realmCount)->toBe(count(Pages::realms()));

		$service = casc_service();

		// Export live DB state as YAML and XML and verify canonical round-trip.
		$yaml = $service->export(CascCodec::YAML);
		$xml  = $service->export(CascCodec::XML);
		$docY = CascCodec::parse(CascCodec::YAML, $yaml);
		$docX = CascCodec::parse(CascCodec::XML, $xml);
		expect($docX->toCanonicalArray())->toBe($docY->toCanonicalArray());

		// Apply a new site, declarative setting, and graph tree against live MariaDB.
		$manifest = <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
metadata:
  name: ci-integration
spec:
  settings:
    allowlistMode: merge
    values:
      poller_interval: 300
  sites:
    - name: ci-site-1
      city: San Jose
      country: US
      timezone: UTC
  trees:
    - name: CI Managed Tree
      enabled: true
      sortType: natural
      items:
        - header: Edge
          children:
            - site: ci-site-1
YAML;

		$doc  = CascCodec::parse(CascCodec::YAML, $manifest);
		$plan = $service->plan($doc, [], 'ci', true);

		expect($plan->hasErrors())->toBeFalse();
		expect($plan->hasChanges())->toBeTrue();

		$apply = $service->apply($doc, $plan->planHash, 'ci', 'cli');
		expect($apply->succeeded)->toBeTrue();
		expect($apply->auditId)->toBeGreaterThan(0);

		// Confirm persisted rows in MariaDB.
		$siteCount = (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM sites WHERE name = ?', ['ci-site-1']);
		$treeCount = (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM graph_tree WHERE name = ?', ['CI Managed Tree']);
		expect($siteCount)->toBe(1);
		expect($treeCount)->toBe(1);

		// Re-plan must now report zero changes.
		$planAfter = $service->plan($doc, [], 'ci', false);
		expect($planAfter->hasChanges())->toBeFalse();

		// Script-server telemetry collector reports live persisted plan/apply metrics.
		$collector = new CascMetricsCollector(
			static fn () => $service,
			static fn (): Settings => casc_settings()
		);
		$metrics = $collector->collect();
		expect($metrics['providers_registered'])->toBe(0);
		expect($metrics['drift_items'])->toBe(0);
		expect((int) $metrics['last_plan_actions'])->toBe(count($plan->actions));
		expect($metrics['last_apply_ms'])->toBeInt();
		expect($metrics['last_apply_ms'])->toBeGreaterThanOrEqual(0);
		expect($metrics['validation_errors'])->toBe(0);
		expect($metrics['secret_dirs_configured'])->toBe(0);

		$formatted = CascMetricsCollector::format($metrics);
		expect($formatted)->toMatch('/^providers_registered:\d+ drift_items:\d+ last_plan_actions:\d+ last_apply_ms:\d+ validation_errors:\d+ secret_dirs_configured:\d+$/');
	});

it('pruning external links removes only their user and group grants', function () {
		$service = casc_service();
		$doc = CascCodec::parse(CascCodec::YAML, "apiVersion: cacti.net/v1alpha1\nkind: CactiConfig\nspec:\n  external_links:\n    - contentFile: casc-keep.php\n      title: Keep\n      style: CONSOLE\n    - contentFile: casc-delete.php\n      title: Delete\n      style: CONSOLE\n");
		$result = $service->apply($doc, $service->plan($doc)->planHash);
		expect($result->succeeded)->toBeTrue();
		$ids = [];
		foreach (['casc-keep.php', 'casc-delete.php'] as $link) {
			$id = (int) db_fetch_cell_prepared('SELECT id FROM external_links WHERE contentfile = ?', [$link]);
			expect($id)->toBeGreaterThan(0);
			$ids[] = $id;
			db_execute_prepared('INSERT INTO user_auth_realm (realm_id, user_id) VALUES (?, ?)', [$id + 10000, 1]);
			db_execute_prepared('INSERT INTO user_auth_group_realm (realm_id, group_id) VALUES (?, ?)', [$id + 10000, 1]);
		}
		$keep = CascCodec::parse(CascCodec::YAML, "apiVersion: cacti.net/v1alpha1\nkind: CactiConfig\nspec:\n  external_links:\n    - contentFile: casc-keep.php\n      title: Keep\n      style: CONSOLE\n");
		$options = ['prune' => ['external_links']];
		$result = $service->apply($keep, $service->plan($keep, $options)->planHash, 'ci', 'cli', $options);
		expect($result->succeeded)->toBeTrue();
		foreach (['user_auth_realm', 'user_auth_group_realm'] as $table) {
			expect((int) db_fetch_cell_prepared("SELECT COUNT(*) FROM $table WHERE realm_id = ?", [$ids[0] + 10000]))->toBe(1);
			expect((int) db_fetch_cell_prepared("SELECT COUNT(*) FROM $table WHERE realm_id = ?", [$ids[1] + 10000]))->toBe(0);
		}
	});
