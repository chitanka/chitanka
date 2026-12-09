<?php namespace App\Service\Sfb;

/**
 * Builds the trailing I>…I$ block and optional per-work small block.
 * Empty fields are omitted entirely (no bare $field=).
 */
class SfbInfoBuilder {

	const FIELD_ORDER = [
		'orig_author', 'orig_lang', 'orig_series', 'series', 'sernr',
		'orig_title', 'year', 'pub_series', 'pub_sernr', 'pub_year',
		'translator', 'trans_year', 'id', 'book_id', 'type', 'category',
		'labels', 'isbn', 'biblioman_id',
	];

	public function buildBigBlock(array $fields, string $credit = 'Сканиране, корекция и форматиране:'): string {
		$lines = ['I>'];
		foreach (self::FIELD_ORDER as $key) {
			$value = isset($fields[$key]) ? trim((string) $fields[$key]) : '';
			if ($value !== '') {
				$lines[] = "\t$" . $key . '=' . $value;
			}
		}
		$credit = trim($credit);
		if ($credit !== '') {
			$lines[] = '';
			$lines[] = "\t" . $credit;
		}
		$lines[] = 'I$';
		return implode("\n", $lines);
	}

	public function buildSmallBlock(array $fields): string {
		$lines = [];
		foreach (['type', 'year', 'id'] as $key) {
			$value = isset($fields[$key]) ? trim((string) $fields[$key]) : '';
			if ($value !== '') {
				$lines[] = "\t$" . $key . '=' . $value;
			}
		}
		return implode("\n", $lines);
	}

	/**
	 * Strip existing trailing I>…I$ block(s) and append a fresh one.
	 * Idempotent: saving info twice must not stack duplicate I>…I$.
	 */
	public function applyBigBlockToText(string $text, array $fields, string $credit): string {
		$text = rtrim(str_replace(["\r\n", "\r"], "\n", $text));
		$text = $this->stripTrailingBigBlocks($text);
		$block = $this->buildBigBlock($fields, $credit);
		if ($text === '') {
			return $block . "\n";
		}
		return $text . "\n\n" . $block . "\n";
	}

	/**
	 * Remove trailing big info block(s) only (with $field= lines).
	 * Never strip a mid-book I>…I$ annotation — that used to wipe the whole file.
	 */
	public function stripTrailingBigBlocks(string $text): string {
		$text = rtrim(str_replace(["\r\n", "\r"], "\n", $text));
		// One trailing block at a time; (?!I>) does not cross into another I>.
		$re = '/\n*I>\n(?:(?!I>)[^\n]*\n)*I\$\s*$/u';
		for ($i = 0; $i < 20; $i++) {
			if (!preg_match($re, $text, $m)) {
				break;
			}
			$block = $m[0];
			// Only remove blocks that look like the big info ($key=…)
			if (!preg_match('/^\t\$[a-z0-9_]+=/mi', $block)
				&& !preg_match('/Сканиране|корекция|форматиране/u', $block)
			) {
				break;
			}
			$next = preg_replace($re, '', $text, 1);
			if ($next === null || $next === $text) {
				break;
			}
			$text = rtrim($next);
		}
		return $text;
	}
}
