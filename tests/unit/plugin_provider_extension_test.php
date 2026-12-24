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
use Somethingwithproof\Casc\Codec\TemplateBridge;
use Somethingwithproof\Casc\Engine\CascService;
use Somethingwithproof\Casc\Extension\PluginProviderDescriptor;
use Somethingwithproof\Casc\Extension\ProviderRegistrar;
use Somethingwithproof\Casc\Extension\ProviderRegistry;
use Somethingwithproof\Casc\Repository\InMemoryStateRepository;
use Somethingwithproof\Casc\Secret\SecretResolver;

function wm_test_plugin_provider_extension_test_hookHealthySmokeping(ProviderRegistrar $registrar) {
		$registrar->register(new PluginProviderDescriptor(
			'smokeping',
			'1',
			static fn (array $opts): array => ['config' => ['freshnessAllowance' => 300], 'reference' => ['mount' => '/var/lib/smokeping']],
			static fn (array $cfg): array => [],
			static fn (array $cfg, array $opts): array => [['operation' => 'update', 'key' => 'freshnessAllowance', 'message' => 'Reconcile freshnessAllowance']],
			static fn (array $cfg, string $hash, array $opts): array => ['ok' => true]
		));
	}

function wm_test_plugin_provider_extension_test_hookThrowing(ProviderRegistrar $registrar) {
		throw new \RuntimeException('broken hook');
	}

function wm_test_plugin_provider_extension_test_hookHijackForeignSlug(ProviderRegistrar $registrar) {
		$registrar->register(new PluginProviderDescriptor(
			'smokeping',
			'1',
			static fn (array $opts): array => [],
			static fn (array $cfg): array => [],
			static fn (array $cfg, array $opts): array => [],
			static fn (array $cfg, string $hash, array $opts): array => ['ok' => true]
		));
	}

function wm_test_plugin_provider_extension_test_hookPlainArrayViaRegistrar(ProviderRegistrar $registrar) {
		$registrar->register([
			'slug'          => 'doctor',
			'schemaVersion' => '1',
			'export'        => static fn (array $opts): array => ['config' => ['timeout' => 30]],
			'validate'      => static fn (array $cfg): array => [],
			'plan'          => static fn (array $cfg, array $opts): array => [],
			'apply'         => static fn (array $cfg, string $hash, array $opts): array => ['ok' => true],
			'schema'        => [
				'type'       => 'object',
				'properties' => [
					'timeout' => ['type' => 'integer', 'minimum' => 1],
				],
			],
		]);
	}

function wm_test_plugin_provider_extension_test_hookPlainArrayByReturn(ProviderRegistrar $registrar) {
		return [
			'slug'           => 'mcp',
			'schemaVersion'  => '2',
			'export'         => static fn (array $opts): array => ['config' => ['readOnly' => true]],
			'validate'       => static fn (array $cfg): array => [],
			'plan'           => static fn (array $cfg, array $opts): array => [],
			'apply'          => static fn (array $cfg, string $hash, array $opts): array => ['ok' => true],
			'describeSchema' => static fn (): array => [
				'type'       => 'object',
				'properties' => [
					'readOnly' => ['type' => 'boolean'],
				],
			],
		];
	}

function wm_test_plugin_provider_extension_test_hookInvalidPlainArray(ProviderRegistrar $registrar) {
		return [
			'slug'          => 'badarray',
			'schemaVersion' => '1',
			'export'        => 'not_callable',
		];
	}

function wm_test_plugin_provider_extension_test_hookForeignSlugReturn(ProviderRegistrar $registrar) {
		return [
			'slug'          => 'doctor',
			'schemaVersion' => '1',
			'export'        => static fn (array $opts): array => [],
			'validate'      => static fn (array $cfg): array => [],
			'plan'          => static fn (array $cfg, array $opts): array => [],
			'apply'         => static fn (array $cfg, string $hash, array $opts): array => ['ok' => true],
		];
	}

function wm_test_plugin_provider_extension_test_hookThrowingSchemaProvider(ProviderRegistrar $registrar) {
		$registrar->register([
			'slug'           => 'flakyschema',
			'schemaVersion'  => '1',
			'export'         => static fn (array $opts): array => [],
			'validate'       => static fn (array $cfg): array => [],
			'plan'           => static fn (array $cfg, array $opts): array => [],
			'apply'          => static fn (array $cfg, string $hash, array $opts): array => ['ok' => true],
			'describeSchema' => static function (): array {
				throw new \RuntimeException('schema callback exploded');
			},
		]);
	}

function wm_test_plugin_provider_extension_test_hookTemplateCompilerCallable(array $compilers) {
		return static fn (string $yaml, array $ctx): string => '<cacti/>';
	}

function wm_test_plugin_provider_extension_test_hookTemplateCompilerDescriptor(array $compilers) {
		return ['compile' => static fn (string $yaml, array $ctx): string => '<cacti/>'];
	}

function wm_test_plugin_provider_extension_test_hookTemplateCompilerThrow(array $compilers) {
		throw new \RuntimeException('compiler hook failed');
	}

beforeEach(function () {
		$base          = realpath(sys_get_temp_dir()) ?: sys_get_temp_dir();
		$this->tempDir = rtrim($base, '/') . '/casc_ext_test_' . bin2hex(random_bytes(6));
		mkdir($this->tempDir . '/templates', 0700, true);
	});

afterEach(function () {
		if ($this->tempDir !== '' && is_dir($this->tempDir)) {
			foreach (glob($this->tempDir . '/templates/*') ?: [] as $file) {
				@unlink($file);
			}
			@rmdir($this->tempDir . '/templates');
			@rmdir($this->tempDir);
		}
	});

it('fault isolated hook dispatch preserves healthy providers', function () {
		$registry = new ProviderRegistry();

		$registry->dispatchHooks([
			['name' => 'smokeping', 'file' => 'setup.php', 'function' => __NAMESPACE__ . '\wm_test_plugin_provider_extension_test_hookHealthySmokeping'],
			['name' => 'broken', 'file' => 'setup.php', 'function' => __NAMESPACE__ . '\wm_test_plugin_provider_extension_test_hookThrowing'],
			['name' => 'evil', 'file' => 'setup.php', 'function' => __NAMESPACE__ . '\wm_test_plugin_provider_extension_test_hookHijackForeignSlug'],
			['name' => 'traversal', 'file' => '../evil.php', 'function' => __NAMESPACE__ . '\wm_test_plugin_provider_extension_test_hookHealthySmokeping'],
			['name' => 'cacti', 'file' => 'setup.php', 'function' => __NAMESPACE__ . '\wm_test_plugin_provider_extension_test_hookHealthySmokeping'],
		]);

		expect($registry->has('smokeping'))->toBeTrue();
		expect($registry->has('broken'))->toBeFalse();
		expect($registry->has('evil'))->toBeFalse();
		expect($registry->has('traversal'))->toBeFalse();
		expect($registry->has('cacti'))->toBeFalse();
		expect($registry->faults())->toHaveCount(4);

		// End-to-end export, plan, and apply through CascService.
		$repo = new InMemoryStateRepository();
		$repo->setPluginEnabled('smokeping', true);
		$service = new CascService($repo, new SecretResolver(), $registry);

		$exported = $service->exportDocument();
		expect($exported->spec['plugins']['installed'][0]['config']['freshnessAllowance'])->toBe(300);
		expect($exported->reference['plugins']['smokeping']['mount'])->toBe('/var/lib/smokeping');

		$yaml = CascCodec::write(CascCodec::YAML, $exported);
		$doc  = CascCodec::parse(CascCodec::YAML, $yaml);
		$plan = $service->plan($doc);

		expect($plan->hasErrors())->toBeFalse();
		expect($plan->hasChanges())->toBeTrue();

		$apply = $service->apply($doc, $plan->planHash, 'admin', 'cli');
		expect($apply->succeeded)->toBeTrue();
	});

it('plain array provider registration via registrar and return value', function () {
		$registry = new ProviderRegistry();
		$registry->dispatchHooks([
			['name' => 'doctor', 'file' => 'setup.php', 'function' => __NAMESPACE__ . '\wm_test_plugin_provider_extension_test_hookPlainArrayViaRegistrar'],
			['name' => 'mcp', 'file' => 'setup.php', 'function' => __NAMESPACE__ . '\wm_test_plugin_provider_extension_test_hookPlainArrayByReturn'],
			['name' => 'badarray', 'file' => 'setup.php', 'function' => __NAMESPACE__ . '\wm_test_plugin_provider_extension_test_hookInvalidPlainArray'],
			['name' => 'hijackreturn', 'file' => 'setup.php', 'function' => __NAMESPACE__ . '\wm_test_plugin_provider_extension_test_hookForeignSlugReturn'],
		]);

		expect($registry->has('doctor'))->toBeTrue();
		expect($registry->has('mcp'))->toBeTrue();
		expect($registry->has('badarray'))->toBeFalse();
		expect($registry->has('hijackreturn'))->toBeFalse();
		expect($registry->faults())->toHaveCount(2);

		expect($registry->get('doctor')?->schemaVersion)->toBe('1');
		expect($registry->get('mcp')?->schemaVersion)->toBe('2');
	});

it('json schema draft202012 across core and plugin providers', function () {
		$registry = new ProviderRegistry();
		$registry->dispatchHooks([
			['name' => 'doctor', 'file' => 'setup.php', 'function' => __NAMESPACE__ . '\wm_test_plugin_provider_extension_test_hookPlainArrayViaRegistrar'],
			['name' => 'mcp', 'file' => 'setup.php', 'function' => __NAMESPACE__ . '\wm_test_plugin_provider_extension_test_hookPlainArrayByReturn'],
			['name' => 'flakyschema', 'file' => 'setup.php', 'function' => __NAMESPACE__ . '\wm_test_plugin_provider_extension_test_hookThrowingSchemaProvider'],
		]);

		$service = new CascService(new InMemoryStateRepository(), new SecretResolver(), $registry);
		$schema  = $service->describeSchema();

		expect($schema['$schema'])->toBe('https://json-schema.org/draft/2020-12/schema');
		expect($schema['type'])->toBe('object');
		expect($schema['required'])->toBe(['apiVersion', 'kind']);

		foreach (['settings', 'sites', 'pollers', 'templates', 'devices', 'trees', 'plugins', 'external_links'] as $domain) {
			expect($schema['properties']['spec']['properties'])->toHaveKey($domain);
		}

		$pluginsSchema = $schema['properties']['spec']['properties']['plugins'];
		expect($pluginsSchema)->toHaveKey('x-plugin-providers');
		expect($pluginsSchema['x-plugin-providers'])->toHaveKey('doctor');
		expect($pluginsSchema['x-plugin-providers'])->toHaveKey('mcp');
		expect($pluginsSchema['x-plugin-providers']['doctor']['schema']['properties']['timeout']['type'])->toBe('integer');
		expect($pluginsSchema['x-plugin-providers']['mcp']['schema']['properties']['readOnly']['type'])->toBe('boolean');

		// Faulty describeSchema callback was isolated without crashing schema generation.
		expect($pluginsSchema['x-plugin-providers']['flakyschema'])->not->toHaveKey('schema');
		expect($registry->faults())->not->toBeEmpty();

		// Anonymous provider schemas with local $defs/$ref receive distinct embedded $id resources,
		// while schemas that already specify $id preserve their identifier.
		$scopedRegistry = new ProviderRegistry();
		$scopedRegistry->register(new PluginProviderDescriptor(
			'anonref',
			'1',
			static fn (array $o): array => [],
			static fn (array $c): array => [],
			static fn (array $c, array $o): array => [],
			static fn (array $c, string $h, array $o): array => ['ok' => true],
			static fn (): array => [
				'type'  => 'object',
				'$defs' => [
					'port' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 65535],
				],
				'properties' => [
					'listenPort' => ['$ref' => '#/$defs/port'],
				],
			]
		));
		$scopedRegistry->register(new PluginProviderDescriptor(
			'customid',
			'1',
			static fn (array $o): array => [],
			static fn (array $c): array => [],
			static fn (array $c, array $o): array => [],
			static fn (array $c, string $h, array $o): array => ['ok' => true],
			static fn (): array => [
				'$id'        => 'https://example.org/schemas/customid.schema.json',
				'type'       => 'object',
				'properties' => ['enabled' => ['type' => 'boolean']],
			]
		));

		$scopedService = new CascService(new InMemoryStateRepository(), new SecretResolver(), $scopedRegistry);
		$scopedSchema  = $scopedService->describeSchema();
		$allOf         = $scopedSchema['properties']['spec']['properties']['plugins']['properties']['installed']['items']['allOf'];
		$bySlug        = [];

		foreach ($allOf as $rule) {
			$bySlug[$rule['if']['properties']['slug']['const']] = $rule['then']['properties']['config'];
		}

		expect($bySlug['anonref']['$id'])->toBe('https://cacti.net/schemas/casc/v1alpha1/plugins/anonref.schema.json');
		expect($bySlug['anonref']['properties']['listenPort']['$ref'])->toBe('#/$defs/port');
		expect($bySlug['customid']['$id'])->toBe('https://example.org/schemas/customid.schema.json');
	});

it('yaml template compilation fault isolation and invalid xml rejection', function () {
		$yamlTpl = "template:\n  name: Linux YAML\n";
		file_put_contents($this->tempDir . '/templates/linux.yaml', $yamlTpl);
		file_put_contents($this->tempDir . '/templates/switch.YML', $yamlTpl);

		$validXml = '<cacti><hash_0201020123456789abcdef0123456789abcdef><name>Linux YAML</name></hash_0201020123456789abcdef0123456789abcdef></cacti>';

		// 1. Missing compiler returns clear error referencing plugin_yaml / casc_register_template_compilers.
		$serviceNoCompiler = new CascService(new InMemoryStateRepository(), new SecretResolver());
		$manifest          = <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
spec:
  templates:
    - path: templates/linux.yaml
YAML;
		$doc        = CascCodec::parse(CascCodec::YAML, $manifest);
		$valErrors  = $serviceNoCompiler->validate($doc, ['baseDir' => $this->tempDir]);
		expect($valErrors)->toHaveCount(1);
		expect($valErrors[0])->toContain('plugin_yaml');
		expect($valErrors[0])->toContain('casc_register_template_compilers');

		// Also fails validation cleanly when baseDir is omitted.
		$valNoBase = $serviceNoCompiler->validate($doc);
		expect($valNoBase)->toHaveCount(1);
		expect($valNoBase[0])->toContain('plugin_yaml');

		$planNoCompiler = $serviceNoCompiler->plan($doc, ['baseDir' => $this->tempDir]);
		expect($planNoCompiler->hasErrors())->toBeTrue();

		// 2. Faulty first compiler is isolated and second healthy compiler succeeds end-to-end (validate, plan, apply).
		$faultyCompiler = static function (string $yaml, array $ctx): string {
			throw new \RuntimeException('compiler crashed');
		};
		$healthyCompiler = static fn (string $yaml, array $ctx): string => $validXml;

		$repo            = new InMemoryStateRepository();
		$serviceCompiled = new CascService($repo, new SecretResolver(), new ProviderRegistry(), '1.2.31', [$faultyCompiler, $healthyCompiler]);

		$manifestBoth = <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
spec:
  templates:
    - path: templates/linux.yaml
    - path: templates/switch.YML
YAML;
		$docBoth = CascCodec::parse(CascCodec::YAML, $manifestBoth);

		expect($serviceCompiled->validate($docBoth, ['baseDir' => $this->tempDir]))->toBe([]);
		$plan = $serviceCompiled->plan($docBoth, ['baseDir' => $this->tempDir]);
		expect($plan->hasErrors())->toBeFalse();
		expect($plan->counts()['create'])->toBe(2);

		$apply = $serviceCompiled->apply($docBoth, $plan->planHash, 'admin', 'cli', ['baseDir' => $this->tempDir]);
		expect($apply->succeeded)->toBeTrue();
		expect($repo->importedTemplates)->toHaveCount(2);
		expect($repo->importedTemplates[0]['payload'])->toBe($validXml);

		// 2b. Compiler returning structured array{xml: string} is accepted cleanly alongside string XML.
		$arrayCompiler = static fn (string $yaml, array $ctx): array => [
			'xml'    => $validXml,
			'sha256' => hash('sha256', $validXml),
			'hashes' => ['0123456789abcdef0123456789abcdef'],
		];
		$inspectedFromArray = TemplateBridge::inspectTemplateFile('templates/linux.yaml', $this->tempDir, null, [$arrayCompiler]);
		expect($inspectedFromArray['xmlContent'])->toBe($validXml);

		// 3. Invalid compiled XML (XXE DOCTYPE, wrong root, malformed XML, mismatched metadata) is strictly rejected.
		$badOutputs = [
			'xxe'               => '<!DOCTYPE foo [<!ENTITY x SYSTEM "file:///etc/passwd">]><cacti/>',
			'wrongRoot'         => '<notcacti><item/></notcacti>',
			'malformed'         => '<cacti><unclosed></cacti>',
			'empty'             => '',
			'bad_sha256'        => ['xml' => $validXml, 'sha256' => str_repeat('0', 64)],
			'bad_hashes'        => ['xml' => $validXml, 'hashes' => [str_repeat('f', 32)]],
			'assoc_hashes_map'  => ['xml' => $validXml, 'hashes' => ['named' => '0123456789abcdef0123456789abcdef']],
		];

		foreach ($badOutputs as $label => $badXml) {
			$badCompiler = static fn (string $yaml, array $ctx): mixed => $badXml;
			$threw       = false;

			try {
				TemplateBridge::inspectTemplateFile('templates/linux.yaml', $this->tempDir, null, [$badCompiler]);
			} catch (CodecException) {
				$threw = true;
			}

			expect($threw)->toBeTrue();
		}

		// 4. Throwing compiler exception message must never leak into CodecException diagnostics.
		$secretThrowingCompiler = static function (string $yaml, array $ctx): string {
			throw new \RuntimeException('compiler failed with credential=TOP_SECRET_LEAK_123');
		};

		try {
			TemplateBridge::inspectTemplateFile('templates/linux.yaml', $this->tempDir, null, [$secretThrowingCompiler]);
			$this->fail('Expected CodecException from throwing compiler');
		} catch (CodecException $e) {
			expect($e->getMessage())->toContain('compiler[0] threw RuntimeException');
			expect($e->getMessage())->not->toContain('TOP_SECRET_LEAK_123');
		}
	});

it('compiled yaml template xml is cryptographically bound to confirmed plan', function () {
		$yamlTpl = "template:\n  name: Linux YAML\n";
		file_put_contents($this->tempDir . '/templates/bound.yaml', $yamlTpl);

		$xmlA = '<cacti><hash_0201020123456789abcdef0123456789abcdef><name>Version A</name></hash_0201020123456789abcdef0123456789abcdef></cacti>';
		$xmlB = '<cacti><hash_0201020123456789abcdef0123456789abcdef><name>Version B</name></hash_0201020123456789abcdef0123456789abcdef></cacti>';

		$manifest = <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
spec:
  templates:
    - path: templates/bound.yaml
YAML;
		$doc = CascCodec::parse(CascCodec::YAML, $manifest);

		// 1. Compiler upgraded between plan() and apply(): same source digest and hash count, different XML -> plan hash mismatch.
		$currentXml = $xmlA;
		$compiler   = static function (string $yaml, array $ctx) use (&$currentXml): string {
			return $currentXml;
		};
		$repo    = new InMemoryStateRepository();
		$service = new CascService($repo, new SecretResolver(), new ProviderRegistry(), '1.2.31', [$compiler]);

		$planA = $service->plan($doc, ['baseDir' => $this->tempDir]);
		expect($planA->hasErrors())->toBeFalse();
		expect($planA->actions[0]->changes['xmlSha256']['to'])->toBe(hash('sha256', $xmlA));

		$currentXml = $xmlB;
		$planB      = $service->plan($doc, ['baseDir' => $this->tempDir]);
		expect($planB->planHash)->not->toBe($planA->planHash);

		$driftedApply = $service->apply($doc, $planA->planHash, 'admin', 'cli', ['baseDir' => $this->tempDir]);
		expect($driftedApply->succeeded)->toBeFalse();
		expect($driftedApply->errors[0])->toContain('Plan hash mismatch');
		expect($repo->importedTemplates)->toBe([]);

		// 2. Non-deterministic compiler changes XML between Applier's live plan() and TemplatesProvider::apply() -> refused & rolled back.
		$callCount         = 0;
		$flakyCompiler     = static function (string $yaml, array $ctx) use (&$callCount, $xmlA, $xmlB): string {
			$callCount++;

			// Call 1: operator plan(); Call 2: Applier live plan(); Call 3: TemplatesProvider::apply().
			return $callCount <= 2 ? $xmlA : $xmlB;
		};
		$repo2    = new InMemoryStateRepository();
		$service2 = new CascService($repo2, new SecretResolver(), new ProviderRegistry(), '1.2.31', [$flakyCompiler]);

		$confirmed = $service2->plan($doc, ['baseDir' => $this->tempDir]);
		$refused   = $service2->apply($doc, $confirmed->planHash, 'admin', 'cli', ['baseDir' => $this->tempDir]);
		expect($refused->succeeded)->toBeFalse();
		expect($refused->errors[0])->toContain('compiled XML drifted after planning');
		expect($repo2->importedTemplates)->toBe([]);

		// 3. Package + drifting YAML: preflight rejects YAML drift before importing the earlier package,
		//    and valid package apply imports from a private staged copy rather than the mutable source path.
		$pkgPath = $this->tempDir . '/templates/signed.xml.gz';
		file_put_contents($pkgPath, gzencode('<cacti/>'));
		$multiManifest = <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
spec:
  templates:
    - path: templates/signed.xml.gz
    - path: templates/bound.yaml
YAML;
		$multiDoc      = CascCodec::parse(CascCodec::YAML, $multiManifest);
		$multiCall     = 0;
		$multiCompiler = static function (string $yaml, array $ctx) use (&$multiCall, $xmlA, $xmlB): string {
			$multiCall++;

			return $multiCall <= 2 ? $xmlA : $xmlB;
		};
		$repo3    = new InMemoryStateRepository();
		$service3 = new CascService($repo3, new SecretResolver(), new ProviderRegistry(), '1.2.31', [$multiCompiler]);
		$plan3    = $service3->plan($multiDoc, ['baseDir' => $this->tempDir]);
		$apply3   = $service3->apply($multiDoc, $plan3->planHash, 'admin', 'cli', ['baseDir' => $this->tempDir]);
		expect($apply3->succeeded)->toBeFalse();
		expect($repo3->importedTemplates)->toBe([], 'Earlier signed package must not be imported when a later template fails preflight');

		$repo4    = new InMemoryStateRepository();
		$service4 = new CascService($repo4, new SecretResolver(), new ProviderRegistry(), '1.2.31', [static fn (): string => $xmlA]);
		$plan4    = $service4->plan($multiDoc, ['baseDir' => $this->tempDir]);
		$apply4   = $service4->apply($multiDoc, $plan4->planHash, 'admin', 'cli', ['baseDir' => $this->tempDir]);
		expect($apply4->succeeded)->toBeTrue();
		expect($repo4->importedTemplates)->toHaveCount(2);
		expect($repo4->importedTemplates[0]['payload'])->not->toBe(realpath($pkgPath));
		expect($repo4->importedTemplates[0]['payload'])->not->toBeFile();
	});

it('template compiler hook discovery isolates faults', function () {
		$compilers = TemplateBridge::dispatchCompilerHooks([
			['name' => 'yaml', 'file' => 'setup.php', 'function' => __NAMESPACE__ . '\wm_test_plugin_provider_extension_test_hookTemplateCompilerCallable'],
			['name' => 'yaml_desc', 'file' => 'setup.php', 'function' => __NAMESPACE__ . '\wm_test_plugin_provider_extension_test_hookTemplateCompilerDescriptor'],
			['name' => 'broken', 'file' => 'setup.php', 'function' => __NAMESPACE__ . '\wm_test_plugin_provider_extension_test_hookTemplateCompilerThrow'],
			['name' => 'bad_path', 'file' => '../etc/passwd', 'function' => __NAMESPACE__ . '\wm_test_plugin_provider_extension_test_hookTemplateCompilerCallable'],
			['name' => 'BAD-SLUG', 'file' => 'setup.php', 'function' => __NAMESPACE__ . '\wm_test_plugin_provider_extension_test_hookTemplateCompilerCallable'],
		]);

		expect($compilers)->toHaveCount(2);
		expect($compilers[0]('x: 1', []))->toBe('<cacti/>');
		expect($compilers[1]('x: 1', []))->toBe('<cacti/>');
	});

it('runtime throwing provider does not crash core apply', function () {
		$registry = new ProviderRegistry();
		$registry->register(new PluginProviderDescriptor(
			'flaky',
			'1',
			static function (array $opts): array {
				throw new \RuntimeException('export failure');
			},
			static fn (array $cfg): array => [],
			static fn (array $cfg, array $opts): array => [['operation' => 'update', 'key' => 'k', 'message' => 'update k']],
			static function (array $cfg, string $hash, array $opts): array {
				throw new \RuntimeException('apply failure');
			}
		));

		$repo = new InMemoryStateRepository();
		$repo->setPluginEnabled('flaky', true);
		$service = new CascService($repo, new SecretResolver(), $registry);

		// Export must succeed despite flaky provider throwing.
		$exported = $service->exportDocument();
		expect($exported->spec['plugins']['installed'][0]['slug'])->toBe('flaky');
		expect($registry->faults())->not->toBeEmpty();

		// Core settings apply must still succeed when flaky plugin apply throws.
		$yaml = <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
spec:
  settings:
    values:
      poller_interval: 120
  plugins:
    installed:
      - slug: flaky
        enabled: true
        config:
          enabled: true
YAML;

		$doc   = CascCodec::parse(CascCodec::YAML, $yaml);
		$plan  = $service->plan($doc);
		$apply = $service->apply($doc, $plan->planHash, 'admin', 'cli');

		expect($apply->succeeded)->toBeTrue();
		expect($repo->settings['poller_interval'])->toBe('120');
	});
