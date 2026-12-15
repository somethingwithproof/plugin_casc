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

namespace Somethingwithproof\Casc\Codec;

/**
 * Numeric grammar shared by the strict YAML and XML manifest codecs.
 */
final class CanonicalNumber {
	public const INTEGER_PATTERN = '/^(0|-?[1-9][0-9]{0,17})$/D';
	public const FLOAT_PATTERN   = '/^-?(0|[1-9][0-9]{0,14})\.[0-9]{1,12}$/D';

	/**
	 * Format a number only when the manifest reader can recover its exact value and type.
	 *
	 * @param int|float $value Numeric manifest value.
	 * @return string Canonical decimal representation.
	 * @throws CodecException If the number cannot be represented without loss.
	 */
	public static function format(int|float $value): string {
		if (is_int($value)) {
			$text = (string) $value;

			if (preg_match(self::INTEGER_PATTERN, $text) !== 1) {
				throw new CodecException('Manifest integers must have at most 18 digits');
			}

			return $text;
		}

		if (!is_finite($value)) {
			throw new CodecException('Non-finite floats cannot be written');
		}

		$text = json_encode($value, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);

		if (preg_match(self::FLOAT_PATTERN, $text) === 1 && (float) $text === $value) {
			return $text;
		}

		// Expand scientific notation within the reader's 12-place limit, preserving float type.
		$text = rtrim(sprintf('%.12F', $value), '0');

		if (str_ends_with($text, '.')) {
			$text .= '0';
		}

		if (preg_match(self::FLOAT_PATTERN, $text) !== 1 || (float) $text !== $value) {
			throw new CodecException('Float cannot be represented exactly in the manifest decimal format');
		}

		return $text;
	}
}
