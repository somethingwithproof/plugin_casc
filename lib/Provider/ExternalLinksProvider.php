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
 */

declare(strict_types=1);

namespace Somethingwithproof\Casc\Provider;

use Somethingwithproof\Casc\Engine\PlanAction;
use Somethingwithproof\Casc\Repository\StateRepository;
use Somethingwithproof\Casc\Secret\SecretResolver;

/**
 * Reconciles Cacti's external navigation links by their content file or URL.
 *
 * Local content paths remain relative to include/content and cannot traverse
 * outside that directory. Remote links accept HTTP(S) URLs without userinfo.
 */
final class ExternalLinksProvider implements ResourceProvider {
	private const STYLES = ['TAB', 'CONSOLE', 'FRONT', 'FRONTTOP'];

	/**
	 * Return the manifest domain identifier.
	 *
	 * @return string Domain name.
	 */
	public function domain(): string {
		return 'external_links';
	}

	/**
	 * Describe the accepted external-link manifest fields.
	 *
	 * @return array<string, mixed> JSON Schema fragment.
	 */
	public function describeSchema(): array {
		return [
			'type'        => 'array',
			'description' => 'Declarative Cacti external navigation links. Local content paths resolve beneath include/content.',
			'items'       => [
				'type'                 => 'object',
				'required'             => ['contentFile', 'title', 'style'],
				'additionalProperties' => false,
				'properties'           => [
					'contentFile'   => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
					'title'        => ['type' => 'string', 'minLength' => 1, 'maxLength' => 20],
					'style'        => ['type' => 'string', 'enum' => self::STYLES],
					'extendedStyle' => ['type' => 'string', 'maxLength' => 50],
					'enabled'      => ['type' => 'boolean', 'default' => true],
					'sortOrder'    => ['type' => 'integer', 'minimum' => 0, 'maximum' => 2147483647],
					'refresh'      => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => 4294967295],
				],
			],
		];
	}

	/**
	 * Export configured external navigation links in stable order.
	 *
	 * @param StateRepository $repo Current state repository.
	 * @param array<string, mixed> $options Export options.
	 * @return array{spec: list<array<string, mixed>>} Exported links.
	 */
	public function export(StateRepository $repo, array $options = []): array {
		$rows = $repo->getExternalLinks();
		usort($rows, static function (array $a, array $b): int {
			$left  = [self::intValue($a['sortorder'] ?? null), self::str($a['contentfile'] ?? '')];
			$right = [self::intValue($b['sortorder'] ?? null), self::str($b['contentfile'] ?? '')];

			return $left <=> $right;
		});
		$spec = [];

		foreach ($rows as $row) {
			$contentFile = self::str($row['contentfile'] ?? '');

			if ($contentFile === '') {
				continue;
			}

			$entry = [
				'contentFile' => $contentFile,
				'title'       => self::str($row['title'] ?? ''),
				'style'       => self::str($row['style'] ?? ''),
				'enabled'     => self::str($row['enabled'] ?? '') === 'on',
				'sortOrder'   => is_numeric($row['sortorder'] ?? null) ? (int) $row['sortorder'] : 0,
			];

			if (($row['extendedstyle'] ?? '') !== '') {
				$entry['extendedStyle'] = self::str($row['extendedstyle']);
			}

			if (is_numeric($row['refresh'] ?? null)) {
				$entry['refresh'] = (int) $row['refresh'];
			}

			$spec[] = $entry;
		}

		return ['spec' => $spec];
	}

	/**
	 * Validate desired links and their natural keys.
	 *
	 * @param array<array-key, mixed> $desired Desired link list.
	 * @param SecretResolver $secrets Secret resolver (unused by this provider).
	 * @param array<string, mixed> $options Validation options.
	 * @return list<string> Validation errors.
	 */
	public function validate(array $desired, SecretResolver $secrets, array $options = []): array {
		if ($desired !== [] && !array_is_list($desired)) {
			return ['external_links must be a list of link objects'];
		}

		$errors = [];
		$seen   = [];

		foreach ($desired as $index => $entry) {
			$prefix = sprintf('external_links[%d]', (int) $index);

			if (!is_array($entry)) {
				$errors[] = $prefix . ' must be a map';

				continue;
			}

			$allowed = ['contentFile', 'title', 'style', 'extendedStyle', 'enabled', 'sortOrder', 'refresh'];
			$unknown = array_diff(array_map('strval', array_keys($entry)), $allowed);
			foreach ($unknown as $field) {
				$errors[] = $prefix . '.' . $field . ' is not a supported field';
			}

			$contentFile = is_string($entry['contentFile'] ?? null) ? trim($entry['contentFile']) : '';
			$title       = is_string($entry['title'] ?? null) ? $entry['title'] : '';
			$style       = is_string($entry['style'] ?? null) ? $entry['style'] : '';

			if ($contentFile === '' || strlen($contentFile) > 255 || !self::safeContentFile($contentFile)) {
				$errors[] = $prefix . '.contentFile must be a relative include/content path or an HTTP(S) URL without credentials';
			}

			if (trim($title) === '' || strlen($title) > 20) {
				$errors[] = $prefix . '.title must contain 1 to 20 bytes';
			}

			if (!in_array($style, self::STYLES, true)) {
				$errors[] = $prefix . '.style must be one of ' . implode(', ', self::STYLES);
			}

			$key = self::key($contentFile);

			if (isset($seen[$key])) {
				$errors[] = sprintf('Duplicate external link natural key "%s"', $contentFile);
			}

			$seen[$key] = true;

			if (array_key_exists('extendedStyle', $entry)
				&& (!is_string($entry['extendedStyle']) || strlen($entry['extendedStyle']) > 50)) {
				$errors[] = $prefix . '.extendedStyle must be a string of at most 50 bytes';
			}

			if (array_key_exists('enabled', $entry) && !is_bool($entry['enabled'])) {
				$errors[] = $prefix . '.enabled must be a boolean';
			}

			if (array_key_exists('sortOrder', $entry)
				&& (!is_int($entry['sortOrder']) || $entry['sortOrder'] < 0 || $entry['sortOrder'] > 2147483647)) {
				$errors[] = $prefix . '.sortOrder must be an integer between 0 and 2147483647';
			}

			if (array_key_exists('refresh', $entry) && $entry['refresh'] !== null
				&& (!is_int($entry['refresh']) || $entry['refresh'] < 0 || $entry['refresh'] > 4294967295)) {
				$errors[] = $prefix . '.refresh must be null or an integer between 0 and 4294967295';
			}
		}

		return $errors;
	}

	/**
	 * Compare desired links with live state and return reconciliation actions.
	 *
	 * @param StateRepository $repo Current state repository.
	 * @param array<array-key, mixed> $desired Desired link list.
	 * @param SecretResolver $secrets Secret resolver.
	 * @param array<string, mixed> $options Planning options.
	 * @return list<PlanAction> Planned actions.
	 */
	public function plan(StateRepository $repo, array $desired, SecretResolver $secrets, array $options = []): array {
		$actions = [];
		$errors  = $this->validate($desired, $secrets, $options);

		foreach ($errors as $error) {
			$actions[] = new PlanAction($this->domain(), PlanAction::ERROR, $this->domain(), $error);
		}

		if ($errors !== []) {
			return $actions;
		}

		$live = [];

		foreach ($repo->getExternalLinks() as $row) {
			$key = self::key(self::str($row['contentfile'] ?? ''));

			if ($key === '' || isset($live[$key])) {
				$message = sprintf(
					'Duplicate or empty external link contentFile "%s" exists in database; resolve manually before planning',
					$key
				);

				return [new PlanAction($this->domain(), PlanAction::ERROR, $key, $message)];
			}

			$live[$key] = $row;
		}

		$desiredKeys = [];

		foreach ($desired as $entry) {
			if (!is_array($entry) || !is_string($entry['contentFile'] ?? null)) {
				continue;
			}

			$contentFile = trim($entry['contentFile']);
			$key         = self::key($contentFile);
			$desiredKeys[$key] = true;
			$current = $live[$key] ?? null;

			if ($current === null) {
				$actions[] = new PlanAction(
					$this->domain(), PlanAction::CREATE, $key, sprintf('Create external link "%s"', $contentFile)
				);
				if (preg_match('#^http://#i', $contentFile)) {
					$actions[] = new PlanAction(
						$this->domain(), PlanAction::WARNING, $key,
						'External link uses HTTP; use HTTPS when the target supports it'
					);
				}

				continue;
			}

			$diffs = $this->diff($current, $entry);

			if ($diffs !== []) {
				$actions[] = new PlanAction(
					$this->domain(), PlanAction::UPDATE, $key, sprintf('Update external link "%s"', $contentFile), $diffs
				);
			}

			if (preg_match('#^http://#i', $contentFile)) {
				$actions[] = new PlanAction(
					$this->domain(), PlanAction::WARNING, $key,
					'External link uses HTTP; use HTTPS when the target supports it'
				);
			}
		}

		if (is_array($options['prune'] ?? null) && in_array($this->domain(), $options['prune'], true)) {
			foreach ($live as $key => $row) {
				if (!isset($desiredKeys[$key])) {
					$actions[] = new PlanAction(
						$this->domain(), PlanAction::DELETE, (string) $key,
						sprintf('Prune unmanaged external link "%s"', self::str($row['contentfile'] ?? ''))
					);
				}
			}
		}

		return $actions;
	}

	/**
	 * Apply planned create, update, and prune actions transactionally via repository calls.
	 *
	 * @param StateRepository $repo Mutable state repository.
	 * @param array<array-key, mixed> $desired Desired link list.
	 * @param SecretResolver $secrets Secret resolver.
	 * @param array<string, mixed> $options Apply options.
	 * @return array{applied: list<PlanAction>, needsReplication: bool, needsPollerCache: bool} Apply result.
	 */
	public function apply(StateRepository $repo, array $desired, SecretResolver $secrets, array $options = []): array {
		$plan    = self::extractPlannedActions($options) ?? $this->plan($repo, $desired, $secrets, $options);
		$applied = [];

		if ($plan === []) {
			return ['applied' => [], 'needsReplication' => false, 'needsPollerCache' => false];
		}

		$live = [];
		foreach ($repo->getExternalLinks() as $row) {
			$live[self::key(self::str($row['contentfile'] ?? ''))] = $row;
		}

		$byKey = [];
		foreach ($desired as $entry) {
			if (is_array($entry) && is_string($entry['contentFile'] ?? null)) {
				$byKey[self::key($entry['contentFile'])] = $entry;
			}
		}

		foreach ($plan as $action) {
			if ($action->operation === PlanAction::ERROR) {
				throw new \RuntimeException($action->summary);
			}

			if ($action->operation === PlanAction::CREATE || $action->operation === PlanAction::UPDATE) {
				$entry    = $byKey[$action->naturalKey] ?? [];
				$existing = $live[$action->naturalKey] ?? [];
				$payload  = $this->payload($action->naturalKey, $entry, $existing);
				$repo->saveExternalLink($payload);
				$applied[] = $action;
			} elseif ($action->operation === PlanAction::DELETE) {
				$existing = $live[$action->naturalKey] ?? null;
				if ($existing !== null && is_numeric($existing['id'] ?? null)) {
					$repo->deleteExternalLink((int) $existing['id']);
					$applied[] = $action;
				}
			}
		}

		return ['applied' => $applied, 'needsReplication' => $applied !== [], 'needsPollerCache' => false];
	}

	/**
	 * Compute the changed manifest fields for one existing link.
	 *
	 * @param array<string, mixed> $current Existing database row.
	 * @param array<string, mixed> $entry Desired manifest entry.
	 * @return array<string, array{from: mixed, to: mixed}> Field changes.
	 */
	private function diff(array $current, array $entry): array {
		$maps = ['title' => 'title', 'style' => 'style', 'extendedStyle' => 'extendedstyle'];
		$diffs = [];

		foreach ($maps as $field => $column) {
			if (array_key_exists($field, $entry) && self::str($current[$column] ?? '') !== $entry[$field]) {
				$diffs[$field] = ['from' => self::str($current[$column] ?? ''), 'to' => $entry[$field]];
			}
		}

		if (array_key_exists('enabled', $entry) && ((self::str($current['enabled'] ?? '') === 'on') !== $entry['enabled'])) {
			$diffs['enabled'] = ['from' => self::str($current['enabled'] ?? '') === 'on', 'to' => $entry['enabled']];
		}

		if (array_key_exists('sortOrder', $entry) && self::intValue($current['sortorder'] ?? null) !== $entry['sortOrder']) {
			$diffs['sortOrder'] = ['from' => self::intValue($current['sortorder'] ?? null), 'to' => $entry['sortOrder']];
		}

		if (array_key_exists('refresh', $entry)) {
			$cur = is_numeric($current['refresh'] ?? null) ? (int) $current['refresh'] : null;
			if ($cur !== $entry['refresh']) {
				$diffs['refresh'] = ['from' => $cur, 'to' => $entry['refresh']];
			}
		}

		return $diffs;
	}

	/**
	 * Merge supplied fields with defaults and existing values for persistence.
	 *
	 * @param string $key Natural key.
	 * @param array<string, mixed> $entry Desired manifest entry.
	 * @param array<string, mixed> $existing Existing database row.
	 * @return array<string, mixed> Database column map.
	 */
	private function payload(string $key, array $entry, array $existing): array {
		$map = ['title' => 'title', 'style' => 'style', 'extendedStyle' => 'extendedstyle'];
		$out = [
			'id'           => is_numeric($existing['id'] ?? null) ? (int) $existing['id'] : 0,
			'contentfile'  => $key,
			'enabled'      => (($entry['enabled'] ?? ($existing === [] || ($existing['enabled'] ?? '') === 'on')) ? 'on' : ''),
			'sortorder'    => $entry['sortOrder']
				?? (is_numeric($existing['sortorder'] ?? null) ? (int) $existing['sortorder'] : 0),
			'refresh'      => array_key_exists('refresh', $entry) ? $entry['refresh'] : ($existing['refresh'] ?? null),
		];

		foreach ($map as $field => $column) {
			$out[$column] = $entry[$field] ?? self::str($existing[$column] ?? '');
		}

		return $out;
	}

	/**
	 * Check that a link target is an allowed local path or credential-free HTTP(S) URL.
	 *
	 * @param string $value Candidate contentFile.
	 * @return bool True when the value is safe to store.
	 */
	private static function safeContentFile(string $value): bool {
		if (preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
			return false;
		}

		$parts = parse_url($value);
		if (is_array($parts) && isset($parts['scheme'])) {
			return in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true)
				&& filter_var($value, FILTER_VALIDATE_URL) !== false
				&& isset($parts['host'])
				&& !isset($parts['user'])
				&& !isset($parts['pass']);
		}

		if ($value[0] === '/' || str_contains($value, '\\')) {
			return false;
		}

		foreach (explode('/', $value) as $part) {
			if ($part === '' || $part === '.' || $part === '..' || preg_match('/^[A-Za-z0-9_.-]+$/D', $part) !== 1) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Normalize the natural key used to match external links.
	 *
	 * @param string $contentFile Content path or URL.
	 * @return string Normalized natural key.
	 */
	private static function key(string $contentFile): string {
		return trim($contentFile);
	}

	/**
	 * Convert a scalar database value to a string.
	 *
	 * @param mixed $value Candidate value.
	 * @return string Scalar string or empty string.
	 */
	private static function str(mixed $value): string {
		return is_scalar($value) ? (string) $value : '';
	}

	/**
	 * Convert a numeric value to an integer, defaulting malformed database values to zero.
	 *
	 * @param mixed $value Candidate value.
	 * @return int Integer value or zero.
	 */
	private static function intValue(mixed $value): int {
		return is_numeric($value) ? (int) $value : 0;
	}

	/**
	 * Extract the precomputed actions for this provider from the plan.
	 *
	 * @param array<string, mixed> $options Apply options.
	 * @return list<PlanAction>|null Domain actions, or null when none were supplied.
	 */
	private static function extractPlannedActions(array $options): ?array {
		$actions = $options['plannedActions'] ?? null;
		if (!is_array($actions)) {
			return null;
		}

		$domainActions = [];

		foreach ($actions as $action) {
			if ($action instanceof PlanAction && $action->domain === 'external_links') {
				$domainActions[] = $action;
			}
		}

		return $domainActions;
	}
}
