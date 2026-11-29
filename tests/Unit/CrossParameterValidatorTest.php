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
use Somethingwithproof\Casc\Engine\CascService;
use Somethingwithproof\Casc\Model\CrossParameterValidator;
use Somethingwithproof\Casc\Repository\InMemoryStateRepository;
use Somethingwithproof\Casc\Secret\SecretResolver;

final class CrossParameterValidatorTest extends TestCase {
	private function makeService(?InMemoryStateRepository $repo = null): CascService {
		$secrets = new SecretResolver([], static fn (string $k): string|false => match ($k) {
			'SNMP_COMM' => 'public_ro',
			'SNMP_AUTH' => 'authpass123',
			'SNMP_PRIV' => 'privpass123',
			default     => false,
		});

		return new CascService($repo ?? new InMemoryStateRepository(), $secrets);
	}

	public function testValidSnmpV2AndV3AuthPrivAndLiveReferencesPassValidateAndPlan(): void {
		$repo = new InMemoryStateRepository();
		$repo->saveSite(['name' => 'existing-site', 'city' => 'Denver']);

		$service = $this->makeService($repo);
		$yaml    = <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
spec:
  sites:
    - name: manifest-site
  pollers:
    - name: remote-poller
      hostname: poller2.internal
  devices:
    - key: sw-v2
      hostname: 10.0.0.2
      description: Access Switch V2
      site: existing-site
      poller: Main Poller
      snmpVersion: 2
      snmpCommunity: 'env:SNMP_COMM'
    - key: rtr-v3-authpriv
      hostname: 10.0.0.3
      description: Core Router V3
      site: manifest-site
      poller: remote-poller
      snmpVersion: 3
      snmpUsername: cacti_ro
      snmpAuthProtocol: SHA256
      snmpPassword: 'env:SNMP_AUTH'
      snmpPrivProtocol: AES256
      snmpPrivPassphrase: 'env:SNMP_PRIV'
    - key: rtr-v3-noauth
      hostname: 10.0.0.4
      description: Lab Router V3 NoAuth
      snmpVersion: 3
      snmpUsername: cacti_lab
      snmpAuthProtocol: NONE
      snmpPrivProtocol: NONE
YAML;

		$doc = CascCodec::parse(CascCodec::YAML, $yaml);

		$this->assertSame([], $service->validate($doc));
		$plan = $service->plan($doc);
		$this->assertFalse($plan->hasErrors(), $plan->formatText());
		$this->assertSame(5, $plan->counts()['create']);
	}

	public function testSnmpV3RequiresUsernameAndRejectsCommunity(): void {
		$service = $this->makeService();
		$yaml    = <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
spec:
  devices:
    - key: bad-v3
      hostname: 10.0.1.1
      description: Bad V3 Device
      snmpVersion: 3
      snmpCommunity: 'env:SNMP_COMM'
YAML;

		$doc    = CascCodec::parse(CascCodec::YAML, $yaml);
		$errors = $service->validate($doc);

		$this->assertNotEmpty($errors);
		$joined = implode("\n", $errors);
		$this->assertStringContainsString('snmpUsername', $joined);
		$this->assertStringContainsString('snmpCommunity', $joined);

		$plan = $service->plan($doc);
		$this->assertTrue($plan->hasErrors());
		$this->assertStringContainsString('snmpUsername', $plan->formatText());
	}

	public function testSnmpV3AuthAndPrivDependenciesAreEnforcedInValidateAndPlan(): void {
		$service = $this->makeService();

		// Auth protocol set without password.
		$yamlAuthNoPass = <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
spec:
  devices:
    - key: auth-no-pass
      hostname: 10.0.2.1
      description: Auth No Pass
      snmpVersion: 3
      snmpUsername: cacti_ro
      snmpAuthProtocol: SHA256
YAML;
		$docAuth = CascCodec::parse(CascCodec::YAML, $yamlAuthNoPass);
		$this->assertStringContainsString('requires snmpPassword', implode("\n", $service->validate($docAuth)));
		$this->assertTrue($service->plan($docAuth)->hasErrors());

		// Privacy protocol set without active auth protocol (invalid noAuthPriv) and without passphrase.
		$yamlPrivNoAuth = <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
spec:
  devices:
    - key: priv-no-auth
      hostname: 10.0.2.2
      description: Priv Without Auth
      snmpVersion: 3
      snmpUsername: cacti_ro
      snmpPrivProtocol: AES256
YAML;
		$docPriv = CascCodec::parse(CascCodec::YAML, $yamlPrivNoAuth);
		$privErr = implode("\n", $service->validate($docPriv));
		$this->assertStringContainsString('authPriv requires authentication', $privErr);
		$this->assertStringContainsString('requires snmpPrivPassphrase', $privErr);
		$this->assertTrue($service->plan($docPriv)->hasErrors());

		// Privacy passphrase set without active privacy protocol.
		$yamlOrphanPriv = <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
spec:
  devices:
    - key: orphan-priv
      hostname: 10.0.2.3
      description: Orphan Priv Passphrase
      snmpVersion: 3
      snmpUsername: cacti_ro
      snmpPrivPassphrase: 'env:SNMP_PRIV'
YAML;
		$docOrphan = CascCodec::parse(CascCodec::YAML, $yamlOrphanPriv);
		$this->assertStringContainsString('without an active snmpPrivProtocol', implode("\n", $service->validate($docOrphan)));
		$this->assertTrue($service->plan($docOrphan)->hasErrors());
	}

	public function testSnmpV1AndV2RequireCommunityAndRejectV3Fields(): void {
		$service = $this->makeService();
		$yaml    = <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
spec:
  devices:
    - key: v2-missing-comm
      hostname: 10.0.3.1
      description: V2 Missing Community
      snmpVersion: 2
    - key: v1-with-v3-fields
      hostname: 10.0.3.2
      description: V1 With V3 Fields
      snmpVersion: 1
      snmpCommunity: 'env:SNMP_COMM'
      snmpUsername: stray_user
      snmpAuthProtocol: SHA
    - key: bad-ver
      hostname: 10.0.3.3
      description: Bad Version
      snmpVersion: 4
YAML;

		$doc    = CascCodec::parse(CascCodec::YAML, $yaml);
		$errors = $service->validate($doc);
		$joined = implode("\n", $errors);

		$this->assertStringContainsString('requires non-empty snmpCommunity', $joined);
		$this->assertStringContainsString('must not set SNMPv3-only field "snmpUsername"', $joined);
		$this->assertStringContainsString('must not set SNMPv3-only field "snmpAuthProtocol"', $joined);
		$this->assertStringContainsString('snmpVersion 4 is invalid', $joined);

		$plan = $service->plan($doc);
		$this->assertTrue($plan->hasErrors());
	}

	public function testDeviceToSiteAndDeviceToPollerReferenceIntegrity(): void {
		$service = $this->makeService();
		$yaml    = <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
spec:
  devices:
    - key: d1
      hostname: 10.0.4.1
      description: Orphan Site Device
      site: ghost-site
      poller: ghost-poller
YAML;

		$doc    = CascCodec::parse(CascCodec::YAML, $yaml);
		$errors = $service->validate($doc);
		$joined = implode("\n", $errors);

		$this->assertStringContainsString('unknown site "ghost-site"', $joined);
		$this->assertStringContainsString('unknown poller "ghost-poller"', $joined);

		$plan = $service->plan($doc);
		$this->assertTrue($plan->hasErrors());
	}

	public function testDuplicateNaturalKeysAndDuplicateHostnameDescriptionPairsAreDetected(): void {
		$service = $this->makeService();
		$yaml    = <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
spec:
  sites:
    - name: dup-site
    - name: dup-site
  pollers:
    - name: dup-poller
    - name: dup-poller
  trees:
    - name: dup-tree
    - name: dup-tree
  devices:
    - key: dev-a
      hostname: 10.0.5.1
      description: Same Host Desc
    - key: dev-b
      hostname: 10.0.5.1
      description: Same Host Desc
    - key: dev-a
      hostname: 10.0.5.2
      description: Another Desc
YAML;

		$doc    = CascCodec::parse(CascCodec::YAML, $yaml);
		$errors = CrossParameterValidator::validate($doc);
		$joined = implode("\n", $errors);

		$this->assertStringContainsString('Duplicate site natural key "dup-site"', $joined);
		$this->assertStringContainsString('Duplicate poller natural key "dup-poller"', $joined);
		$this->assertStringContainsString('Duplicate tree natural key "dup-tree"', $joined);
		$this->assertStringContainsString('Duplicate device natural key "dev-a"', $joined);
		$this->assertStringContainsString('Duplicate device hostname/description pair "10.0.5.1::Same Host Desc"', $joined);

		$this->assertNotEmpty($service->validate($doc));
		$this->assertTrue($service->plan($doc)->hasErrors());
	}

	public function testFractionalSnmpVersionsAreRejectedWhileIntegralStringsPass(): void {
		$service = $this->makeService();
		$yaml    = <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
spec:
  devices:
    - key: str-ok-v2
      hostname: 10.0.6.1
      description: String Integral V2
      snmpVersion: "2"
      snmpCommunity: 'env:SNMP_COMM'
    - key: float-v25
      hostname: 10.0.6.2
      description: Float Version
      snmpVersion: 2.5
      snmpCommunity: 'env:SNMP_COMM'
    - key: str-v25
      hostname: 10.0.6.3
      description: String Float Version
      snmpVersion: "2.5"
      snmpCommunity: 'env:SNMP_COMM'
YAML;

		$doc    = CascCodec::parse(CascCodec::YAML, $yaml);
		$errors = $service->validate($doc);
		$joined = implode("\n", $errors);

		$this->assertCount(2, $errors);
		$this->assertStringNotContainsString('str-ok-v2', $joined);
		$this->assertStringContainsString('Device "float-v25" snmpVersion must be 0, 1, 2, or 3', $joined);
		$this->assertStringContainsString('Device "str-v25" snmpVersion must be 0, 1, 2, or 3', $joined);
		$this->assertTrue($service->plan($doc)->hasErrors());
	}

	public function testEffectiveSnmpVersionAndStoredV3UsernameAreRespected(): void {
		$repo = new InMemoryStateRepository();
		$repo->saveDevice([
			'external_id'          => 'existing-v3',
			'hostname'             => '10.0.7.1',
			'description'          => 'Existing V3',
			'poller_id'            => 1,
			'site_id'              => 0,
			'snmp_version'         => 3,
			'snmp_username'        => 'stored_user',
			'snmp_auth_protocol'   => 'SHA256',
			'snmp_password'        => 'stored_auth',
			'snmp_priv_protocol'   => 'AES256',
			'snmp_priv_passphrase' => 'stored_priv',
		]);
		$service = $this->makeService($repo);

		// Partial manifest omitting snmpUsername on existing v3 device must pass.
		$yamlValidPartial = <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
spec:
  devices:
    - key: existing-v3
      hostname: 10.0.7.1
      description: Updated Description Only
      snmpVersion: 3
YAML;
		$docValid = CascCodec::parse(CascCodec::YAML, $yamlValidPartial);
		$this->assertSame([], $service->validate($docValid));
		$this->assertFalse($service->plan($docValid)->hasErrors());

		// Explicitly blanking snmpUsername on existing v3 device must fail.
		$yamlClearUser = <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
spec:
  devices:
    - key: existing-v3
      hostname: 10.0.7.1
      description: Cleared User
      snmpVersion: 3
      snmpUsername: ""
YAML;
		$docClear = CascCodec::parse(CascCodec::YAML, $yamlClearUser);
		$this->assertStringContainsString('requires non-empty snmpUsername', implode("\n", $service->validate($docClear)));

		// Omitting snmpVersion on existing v3 device still derives effective version 3 and rejects snmpCommunity.
		$yamlOmittedVersionConflict = <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
spec:
  devices:
    - key: existing-v3
      hostname: 10.0.7.1
      description: Conflict Community
      snmpCommunity: 'env:SNMP_COMM'
YAML;
		$docConflict = CascCodec::parse(CascCodec::YAML, $yamlOmittedVersionConflict);
		$this->assertStringContainsString('must not set SNMPv1/v2 snmpCommunity', implode("\n", $service->validate($docConflict)));
		$this->assertTrue($service->plan($docConflict)->hasErrors());

		// Omitting snmpVersion on a new device defaults to effective version 2 and enforces v2 rules.
		$yamlNewDefaultV2 = <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
spec:
  devices:
    - key: new-default-v2
      hostname: 10.0.7.2
      description: New Default V2
      snmpUsername: stray_v3_user
YAML;
		$docNewDefault = CascCodec::parse(CascCodec::YAML, $yamlNewDefaultV2);
		$newErrors     = implode("\n", $service->validate($docNewDefault));
		$this->assertStringContainsString('requires non-empty snmpCommunity', $newErrors);
		$this->assertStringContainsString('must not set SNMPv3-only field "snmpUsername"', $newErrors);
	}

	public function testDeviceReferencingPrunedSiteOrPollerIsRejectedWhileKeptReferencesPass(): void {
		$repo = new InMemoryStateRepository();
		$repo->saveSite(['name' => 'keep-site', 'city' => 'Austin']);
		$repo->saveSite(['name' => 'drop-site', 'city' => 'Dallas']);
		$repo->savePoller(['name' => 'drop-poller', 'hostname' => 'old.internal']);
		$service = $this->makeService($repo);

		$yaml = <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
spec:
  sites:
    - name: keep-site
  pollers:
    - name: Main Poller
      hostname: localhost
  devices:
    - key: dev-pruned-site
      hostname: 10.0.8.1
      description: References Pruned Site
      site: drop-site
      poller: Main Poller
      snmpVersion: 2
      snmpCommunity: 'env:SNMP_COMM'
    - key: dev-pruned-poller
      hostname: 10.0.8.2
      description: References Pruned Poller
      site: keep-site
      poller: drop-poller
      snmpVersion: 2
      snmpCommunity: 'env:SNMP_COMM'
YAML;

		$doc = CascCodec::parse(CascCodec::YAML, $yaml);

		// Without prune, live drop-site and drop-poller remain kept and valid.
		$this->assertSame([], $service->validate($doc));
		$this->assertFalse($service->plan($doc)->hasErrors());

		// With prune on sites and pollers, referencing pruned resources fails validate and plan.
		$pruneOpts  = ['prune' => ['sites', 'pollers']];
		$valErrors  = implode("\n", $service->validate($doc, $pruneOpts));
		$this->assertStringContainsString('references site "drop-site" which is pruned by this plan', $valErrors);
		$this->assertStringContainsString('references poller "drop-poller" which is pruned by this plan', $valErrors);

		$prunePlan = $service->plan($doc, $pruneOpts);
		$this->assertTrue($prunePlan->hasErrors());
		$this->assertStringContainsString('references site "drop-site" which is pruned by this plan', $prunePlan->formatText());
		$this->assertStringContainsString('references poller "drop-poller" which is pruned by this plan', $prunePlan->formatText());

		// Caller-supplied internal prunedSites/prunedPollers without public prune must not reject valid references.
		$this->assertSame([], $service->validate($doc, ['prunedSites' => ['drop-site'], 'prunedPollers' => ['drop-poller']]));
	}

	public function testIpv6HostDescriptionPairsDoNotCollideAndExplicitNullSnmpPrivValidatesStoredProtocol(): void {
		$repo = new InMemoryStateRepository();
		$repo->saveDevice([
			'external_id'          => 'authpriv-dev',
			'hostname'             => '10.0.9.1',
			'description'          => 'AuthPriv Device',
			'poller_id'            => 1,
			'site_id'              => 0,
			'snmp_version'         => 3,
			'snmp_username'        => 'cacti_ro',
			'snmp_auth_protocol'   => 'SHA256',
			'snmp_password'        => 'auth_secret',
			'snmp_priv_protocol'   => 'AES256',
			'snmp_priv_passphrase' => 'priv_secret',
		]);
		$service = $this->makeService($repo);

		// Distinct (hostname, description) pairs that would collide under naive "host::desc" concatenation.
		$yamlDistinct = <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
spec:
  devices:
    - key: dev-1
      hostname: a
      description: "b::core"
      snmpVersion: 2
      snmpCommunity: 'env:SNMP_COMM'
    - key: dev-2
      hostname: "a::b"
      description: core
      snmpVersion: 2
      snmpCommunity: 'env:SNMP_COMM'
YAML;
		$docDistinct = CascCodec::parse(CascCodec::YAML, $yamlDistinct);
		$this->assertSame([], $service->validate($docDistinct));

		// Setting snmpAuthProtocol: NONE with snmpPrivProtocol: null leaves stored AES256 active in apply -> must reject!
		$docNullPriv = new \Somethingwithproof\Casc\Model\CascDocument(
			\Somethingwithproof\Casc\Model\CascDocument::API_VERSION,
			\Somethingwithproof\Casc\Model\CascDocument::KIND,
			[],
			[
				'devices' => [
					[
						'key'              => 'authpriv-dev',
						'hostname'         => '10.0.9.1',
						'description'      => 'AuthPriv Device',
						'snmpVersion'      => 3,
						'snmpAuthProtocol' => 'NONE',
						'snmpPrivProtocol' => null,
					],
				],
			]
		);
		$nullPrivErrors = implode("\n", $service->validate($docNullPriv));
		$this->assertStringContainsString('authPriv requires authentication', $nullPrivErrors);
		$this->assertTrue($service->plan($docNullPriv)->hasErrors());
	}
}
