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
use Somethingwithproof\Casc\Codec\YamlReader;
use Somethingwithproof\Casc\Codec\YamlWriter;
use Somethingwithproof\Casc\Model\CascDocument;

function wm_test_codec_round_trip_test_unsupportedNumbers() {
		foreach (['yaml', 'xml'] as $format) {
			yield "$format below resolution" => [$format, 1e-13];
			yield "$format excess precision" => [$format, 1.23456789012345];
			yield "$format excess magnitude" => [$format, 1e15];
			yield "$format non-finite" => [$format, INF];

			if (PHP_INT_SIZE >= 8) {
				yield "$format long integer" => [$format, PHP_INT_MAX];
			}
		}
	}

it('yaml to ir to xml to ir to yaml canonical equivalence', function () {
		$doc = new CascDocument(
			CascDocument::API_VERSION,
			CascDocument::KIND,
			[
				'name'        => 'prod-us-west',
				'cactiCompat' => '1.2.31',
			],
			[
				'settings' => [
					'allowlistMode' => 'merge',
					'values'        => [
						'poller_interval' => 300,
						'poller_type'     => 2,
						'snmp_password'   => 'env:CACTI_SNMP_PASSWORD',
						'log_pstats'      => 'on',
					],
				],
				'sites' => [
					[
						'name'      => 'sjc1',
						'city'      => 'San Jose',
						'country'   => 'US',
						'latitude'  => 37.3382,
						'longitude' => -121.8863,
						'zoom'      => 12,
						'notes'     => "Line 1\nLine 2 with 'quotes' and : colons",
					],
				],
				'pollers' => [
					[
						'name'      => 'Main Poller',
						'hostname'  => 'cacti-main.internal',
						'disabled'  => false,
						'processes' => 4,
						'threads'   => 8,
					],
				],
				'devices' => [
					[
						'key'            => 'edge-rtr-01.sjc1',
						'hostname'       => '198.51.100.10',
						'description'    => 'Edge Router 01 (SJC1)',
						'site'           => 'sjc1',
						'poller'         => 'Main Poller',
						'disabled'       => false,
						'snmpVersion'    => 3,
						'snmpUsername'   => 'cacti_ro',
						'snmpPassword'   => 'env:EDGE_AUTH',
						'dataQueries'    => ['SNMP - Interface Statistics'],
						'graphTemplates' => ['Device - Uptime'],
					],
				],
				'trees' => [
					[
						'name'     => 'Production Network',
						'enabled'  => true,
						'sortType' => 'natural',
						'items'    => [
							[
								'header'   => 'SJC1',
								'children' => [
									['device' => 'edge-rtr-01.sjc1'],
								],
							],
						],
					],
				],
				'plugins' => [
					'installed' => [
						[
							'slug'    => 'smokeping',
							'enabled' => true,
							'config'  => [
								'freshnessAllowance' => 300,
								'strictMode'         => true,
								'nullableOption'     => null,
							],
						],
					],
				],
			],
			[
				'paths' => [
					'path_rrdtool' => '/usr/bin/rrdtool',
					'path_spine'   => '/usr/local/spine/bin/spine',
				],
			]
		);

		$yaml1 = CascCodec::write(CascCodec::YAML, $doc);
		$ir1   = CascCodec::parse(CascCodec::YAML, $yaml1);
		$xml1  = CascCodec::write(CascCodec::XML, $ir1);
		$ir2   = CascCodec::parse(CascCodec::XML, $xml1);
		$yaml2 = CascCodec::write(CascCodec::YAML, $ir2);
		$xml2  = CascCodec::write(CascCodec::XML, $ir2);

		expect($ir1->toCanonicalArray())->toBe($doc->toCanonicalArray());
		expect($ir2->toCanonicalArray())->toBe($ir1->toCanonicalArray());
		expect($yaml2)->toBe($yaml1);
		expect($xml2)->toBe($xml1);
	});

it('json form yaml fallback decodes to same canonical ir', function () {
		$jsonYaml = json_encode([
			'apiVersion' => CascDocument::API_VERSION,
			'kind'       => CascDocument::KIND,
			'metadata'   => ['name' => 'json-manifest'],
			'spec'       => [
				'sites' => [
					['name' => 'nyc1', 'city' => 'New York', 'country' => 'US'],
				],
			],
		], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);

		$docFromJson = CascCodec::parse(CascCodec::YAML, $jsonYaml);
		$blockYaml   = CascCodec::write(CascCodec::YAML, $docFromJson);
		$docFromYaml = CascCodec::parse(CascCodec::YAML, $blockYaml);

		expect($docFromYaml->toCanonicalArray())->toBe($docFromJson->toCanonicalArray());
	});

it('yaml writer escapes c1 nel and non characters and round trips', function () {
		$valueWithControls = "hello\xC2\x85world\xC2\x9F\x7F\xE2\x80\xA8line\xE2\x80\xA9para\xEF\xBB\xBFbom\xEF\xBF\xBE\xEF\xBF\xBF";
		$yaml              = YamlWriter::write(['msg' => $valueWithControls]);

		expect($yaml)->toContain('\\u0085');
		expect($yaml)->toContain('\\u009F');
		expect($yaml)->toContain('\\u007F');
		expect($yaml)->toContain('\\u2028');
		expect($yaml)->toContain('\\u2029');
		expect($yaml)->toContain('\\uFEFF');
		expect($yaml)->toContain('\\uFFFE');
		expect($yaml)->toContain('\\uFFFF');

		$parsed = YamlReader::parse($yaml);
		expect($parsed->data['msg'])->toBe($valueWithControls);
	});

it('literal blocks and ambiguous quoted strings round trip', function () {
		$yaml = <<<'YAML'
---
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
metadata:
  name: 'yes'
  note: |-
    first line
    second line
spec:
  sites:
    - name: '007'
      notes: |
        alpha
        beta
YAML;

		$doc = CascCodec::parse(CascCodec::YAML, $yaml);
		expect($doc->metadata['name'])->toBe('yes');
		expect($doc->metadata['note'])->toBe("first line\nsecond line");
		expect($doc->spec['sites'][0]['name'])->toBe('007');
		expect($doc->spec['sites'][0]['notes'])->toBe("alpha\nbeta\n");

		$xml       = CascCodec::write(CascCodec::XML, $doc);
		$reparsed  = CascCodec::parse(CascCodec::XML, $xml);
		expect($reparsed->toCanonicalArray())->toBe($doc->toCanonicalArray());
	});

it('small decimals round trip through both manifest formats', function () {
		$spec = ['thresholds' => [1e-12, -1.5e-10, 0.0, 1.0, 0.123456789012, 999999999999999.0, 12, -12]];
		$yaml = YamlWriter::write(['spec' => $spec]);
		$xml  = XmlCodec::write(['spec' => $spec]);

		expect(YamlReader::parse($yaml)->data['spec'])->toBe($spec);
		expect(XmlCodec::parse($xml)->data['spec'])->toBe($spec);
	});

it('rejects numbers that cannot round trip', function (string $format, int|float $number) {
		$data = ['spec' => ['threshold' => $number]];
		expect(static function () use ($format, $data): void {
			if ($format === 'yaml') {
				YamlWriter::write($data);
			} else {
				XmlCodec::write($data);
			}
		})->toThrow(CodecException::class);
	})->with(wm_test_codec_round_trip_test_unsupportedNumbers());

it('xml envelope has canonical root attributes', function () {
		$doc = new CascDocument(CascDocument::API_VERSION, CascDocument::KIND, ['name' => 'demo'], []);
		$xml = XmlCodec::write($doc->toCanonicalArray());

		expect($xml)->toContain('<cacti-casc apiVersion="cacti.net/v1alpha1" kind="CactiConfig">');
	});
