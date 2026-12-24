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

namespace Somethingwithproof\Casc\Tests\Quality;

/**
 * AST/token-based gate verifying 100% PHPDoc coverage across all production
 * PHP files (named classes, interfaces, traits, enums, functions, and methods).
 */

function wm_test_php_doc_coverage_test_productionFiles(string $root) {
		$files = [];

		foreach (['setup.php', 'casc_admin.php', 'casc_operator.php', 'casc_view.php', 'index.php', 'cli/casc.php', 'include/autoload.php', 'scripts/ss_casc_stats.php'] as $entry) {
			$path = $root . '/' . $entry;

			if (is_file($path)) {
				$files[] = $path;
			}
		}

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($root . '/lib', \FilesystemIterator::SKIP_DOTS)
		);

		foreach ($iterator as $item) {
			if ($item instanceof \SplFileInfo && $item->isFile() && $item->getExtension() === 'php') {
				$files[] = $item->getPathname();
			}
		}

		sort($files, SORT_STRING);

		return $files;
	}

function wm_test_php_doc_coverage_test_inspectFile(string $code, string $relative) {
		$tokens     = token_get_all($code);
		$count      = count($tokens);
		$violations = [];

		for ($i = 0; $i < $count; $i++) {
			$token = $tokens[$i];

			if (!is_array($token)) {
				continue;
			}

			$id = $token[0];

			if (in_array($id, [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
				if ($id === T_CLASS && wm_test_php_doc_coverage_test_isAnonymousClass($tokens, $i)) {
					continue;
				}

				$name = wm_test_php_doc_coverage_test_nextIdentifier($tokens, $i + 1);

				if ($name === null) {
					continue;
				}

				$doc = wm_test_php_doc_coverage_test_precedingDocComment($tokens, $i);

				if ($doc === null) {
					$violations[] = sprintf('%s:%d missing PHPDoc on %s %s', $relative, $token[2], strtolower($token[1]), $name);
				}

				continue;
			}

			if ($id === T_FUNCTION) {
				$name = wm_test_php_doc_coverage_test_functionName($tokens, $i + 1);

				if ($name === null) {
					// Anonymous closure.
					continue;
				}

				$doc = wm_test_php_doc_coverage_test_precedingDocComment($tokens, $i);

				if ($doc === null) {
					$violations[] = sprintf('%s:%d missing PHPDoc on function/method %s()', $relative, $token[2], $name);

					continue;
				}

				$params = wm_test_php_doc_coverage_test_extractParameterNames($tokens, $i + 1);

				foreach ($params as $paramName) {
					if (preg_match('/@param\b[^\n]*\$' . preg_quote($paramName, '/') . '\b/', $doc) !== 1) {
						$violations[] = sprintf('%s:%d missing @param $%s on %s()', $relative, $token[2], $paramName, $name);
					}
				}

				if ($name !== '__construct' && wm_test_php_doc_coverage_test_hasNonVoidReturnOrNoVoidHint($tokens, $i + 1)) {
					if (preg_match('/@return\b/', $doc) !== 1) {
						$violations[] = sprintf('%s:%d missing @return on %s()', $relative, $token[2], $name);
					}
				}
			}
		}

		return $violations;
	}

function wm_test_php_doc_coverage_test_isAnonymousClass(array $tokens, int $classIndex) {
		for ($j = $classIndex - 1; $j >= 0; $j--) {
			$t = $tokens[$j];

			if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_READONLY], true)) {
				continue;
			}

			return is_array($t) && $t[0] === T_NEW;
		}

		return false;
	}

function wm_test_php_doc_coverage_test_nextIdentifier(array $tokens, int $start) {
		$count = count($tokens);

		for ($j = $start; $j < $count; $j++) {
			$t = $tokens[$j];

			if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
				continue;
			}

			if (is_array($t) && $t[0] === T_STRING) {
				return $t[1];
			}

			return null;
		}

		return null;
	}

function wm_test_php_doc_coverage_test_functionName(array $tokens, int $start) {
		$count = count($tokens);

		for ($j = $start; $j < $count; $j++) {
			$t = $tokens[$j];

			if ($t === '&') {
				continue;
			}

			if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
				continue;
			}

			if (is_array($t) && $t[0] === T_STRING) {
				return $t[1];
			}

			return null;
		}

		return null;
	}

function wm_test_php_doc_coverage_test_precedingDocComment(array $tokens, int $declIndex) {
		$modifiers = [
			T_WHITESPACE,
			T_PUBLIC,
			T_PROTECTED,
			T_PRIVATE,
			T_STATIC,
			T_FINAL,
			T_ABSTRACT,
			T_READONLY,
		];

		$inAttr = 0;

		for ($j = $declIndex - 1; $j >= 0; $j--) {
			$t = $tokens[$j];

			if ($t === ']') {
				$inAttr++;

				continue;
			}

			if ($inAttr > 0) {
				if (is_array($t) && $t[0] === T_ATTRIBUTE) {
					$inAttr--;
				} elseif ($t === '[') {
					$inAttr--;
				}

				continue;
			}

			if (is_array($t) && $t[0] === T_DOC_COMMENT) {
				return $t[1];
			}

			if (is_array($t) && in_array($t[0], $modifiers, true)) {
				continue;
			}

			return null;
		}

		return null;
	}

function wm_test_php_doc_coverage_test_extractParameterNames(array $tokens, int $start) {
		$count  = count($tokens);
		$params = [];
		$depth  = 0;
		$found  = false;

		for ($j = $start; $j < $count; $j++) {
			$t = $tokens[$j];

			if ($t === '(') {
				$depth++;
				$found = true;

				continue;
			}

			if ($t === ')') {
				$depth--;

				if ($found && $depth === 0) {
					break;
				}

				continue;
			}

			if ($found && $depth === 1 && is_array($t) && $t[0] === T_VARIABLE) {
				$params[] = ltrim($t[1], '$');
			}
		}

		return $params;
	}

function wm_test_php_doc_coverage_test_hasNonVoidReturnOrNoVoidHint(array $tokens, int $start) {
		$count = count($tokens);
		$depth = 0;
		$found = false;
		$after = $start;

		for ($j = $start; $j < $count; $j++) {
			$t = $tokens[$j];

			if ($t === '(') {
				$depth++;
				$found = true;

				continue;
			}

			if ($t === ')') {
				$depth--;

				if ($found && $depth === 0) {
					$after = $j + 1;

					break;
				}
			}
		}

		$sawColon   = false;
		$returnText = '';

		for ($j = $after; $j < $count; $j++) {
			$t = $tokens[$j];

			if ($t === '{' || $t === ';') {
				break;
			}

			if ($t === ':') {
				$sawColon = true;

				continue;
			}

			if ($sawColon) {
				$returnText .= is_array($t) ? $t[1] : $t;
			}
		}

		$trimmed = strtolower(trim($returnText));

		if ($trimmed === 'void' || $trimmed === 'never') {
			return false;
		}

		return true;
	}

it('all production symbols have complete php doc', function () {
		$root  = dirname(__DIR__, 2);
		$files = wm_test_php_doc_coverage_test_productionFiles($root);

		expect($files)->not->toBeEmpty();

		$missing = [];

		foreach ($files as $file) {
			$relative = ltrim(str_replace($root, '', $file), '/');
			$code     = file_get_contents($file);

			if ($code === false) {
				$missing[] = $relative . ': unable to read file';

				continue;
			}

			foreach (wm_test_php_doc_coverage_test_inspectFile($code, $relative) as $violation) {
				$missing[] = $violation;
			}
		}

		expect($missing)->toBe([], "Missing or incomplete PHPDoc blocks:\n" . implode("\n", $missing));
	});
