<?php namespace App\Service\Sfb;

/**
 * Character replacements from SFBReplace.bas + tools.chitanka.info/sfb-check (replacer.js / sfb_master.js).
 * Quote modes: bg („…“), fr («…»), straight ("…").
 */
class SfbReplacer {

	const QUOTE_BG = 'bg';
	const QUOTE_FR = 'fr';
	const QUOTE_STRAIGHT = 'straight';

	public function apply(string $text, string $action, array $opts = []): string {
		$text = str_replace(["\r\n", "\r"], "\n", $text);
		switch ($action) {
			case 'dashes':
				return $this->replaceDashes($text);
			case 'quotes_bg':
				return $this->replaceQuotes($text, self::QUOTE_BG);
			case 'quotes_fr':
				return $this->replaceQuotes($text, self::QUOTE_FR);
			case 'quotes_straight':
				return $this->replaceQuotes($text, self::QUOTE_STRAIGHT);
			case 'spaces':
				return $this->replaceSpaces($text);
			case 'tabs':
				return $this->insertTabs($text);
			case 'misc':
				return $this->replaceMisc($text);
			case 'ellipsis':
			case 'dots':
				return $this->replaceEllipsis($text);
			case 'optimize':
				return $this->optimizeModifiers($text);
			case 'blank_lines':
			case 'blanks':
				return $this->normalizeBlankLines($text);
			case 'blank_single':
			case 'single_blank':
				return $this->upgradeSingleBlanks($text);
			case 'case_upper':
				return mb_strtoupper($text, 'UTF-8');
			case 'case_lower':
				return mb_strtolower($text, 'UTF-8');
			case 'case_sentence':
				return $this->toSentenceCase($text);
			case 'yi':
				return $this->replaceYi($text);
			default:
				throw new \InvalidArgumentException('Непозната замяна: ' . $action);
		}
	}

	/**
	 * Structural blank lines per chitanka.info/docs/sfb/{section,divider} + forum:
	 * - 2 before a section (from body / block end / …)
	 * - 1 after a section heading (before body / E> / …)
	 * - same-level consecutive section titles (multi-line): 0
	 * - different-level consecutive sections (e.g. > then >>): 1
	 * - 1 above and below * * * (mandatory)
	 * - body↔body outside blocks: 0 when $stripBodyGaps (button „Празни редове“);
	 *   otherwise keep existing body gaps (plot “two blanks”, Word sync)
	 * - no blanks around C>/E>/… unless a real plot separator
	 * - inside P>/F>: 1 between verse/body lines (stanzas / preformatted)
	 * - footnotes stick to host; title/@/# cluster packed
	 * - 2 before final big I>; 1 after per-story I$
	 *
	 * @param bool $stripBodyGaps true = blank_lines button; false = keep plot/body gaps (Word→SFB)
	 */
	public function normalizeBlankLines(string $s, bool $stripBodyGaps = true): string {
		$s = str_replace(["\r\n", "\r"], "\n", $s);
		$s = $this->stripEolSpaces($s);
		$raw = explode("\n", $s);

		// Collect content lines + how many blanks sat before each (for preserve mode).
		// Stanza gaps inside P>/F> still force exactly one blank.
		$entries = [];
		$stack = [];
		$pendingBlanks = 0;
		$lastWasPoemBody = false;
		foreach ($raw as $line) {
			if (trim($line) === '') {
				$pendingBlanks++;
				continue;
			}
			$meta = $this->blankLineMeta($line);
			$top = $stack ? $stack[count($stack) - 1] : null;
			$stanzaGap = ($pendingBlanks > 0 && $lastWasPoemBody && ($top === 'P' || $top === 'F'));
			$entries[] = [
				'line' => $line,
				'blanksBefore' => $pendingBlanks,
				'stanzaGap' => $stanzaGap,
			];
			$pendingBlanks = 0;
			$kind = $meta['kind'];
			if ($kind === 'block_open' || $kind === 'info_open' || $kind === 'block_open_inline') {
				$stack[] = $meta['block'] ?: substr(trim($line), 0, 1);
				$lastWasPoemBody = false;
			} elseif ($kind === 'block_close' || $kind === 'info_close') {
				if ($stack) {
					array_pop($stack);
				}
				$lastWasPoemBody = false;
			} else {
				$top = $stack ? $stack[count($stack) - 1] : null;
				$lastWasPoemBody = ($meta['kind'] === 'body' && ($top === 'P' || $top === 'F'));
			}
		}
		if (!$entries) {
			return "";
		}

		$lastInfoStart = -1;
		foreach ($entries as $i => $entry) {
			if (trim($entry['line']) === 'I>') {
				$lastInfoStart = $i;
			}
		}

		$out = [];
		$stack = [];
		$inNote = false;
		$prevMeta = null;
		$n = count($entries);
		for ($i = 0; $i < $n; $i++) {
			$entry = $entries[$i];
			$line = $entry['line'];
			$meta = $this->blankLineMeta($line);
			if ($inNote) {
				$meta = ['kind' => 'note', 'level' => 0, 'block' => null];
			}
			$depthBefore = count($stack);
			$blockTop = $depthBefore > 0 ? $stack[$depthBefore - 1] : null;

			if ($i > 0 && $prevMeta !== null) {
				if (!empty($entry['stanzaGap'])) {
					$blanks = 1;
				} else {
					$blanks = $this->blanksBetween(
						$prevMeta,
						$meta,
						$depthBefore,
						$blockTop,
						$i === $lastInfoStart
					);
					// Word sync / download: keep intentional body↔body gaps (plot = 2)
					if (!$stripBodyGaps
						&& $blanks === 0
						&& $prevMeta['kind'] === 'body'
						&& $meta['kind'] === 'body'
						&& $depthBefore === 0
					) {
						$blanks = min(2, (int) $entry['blanksBefore']);
					}
				}
				for ($b = 0; $b < $blanks; $b++) {
					$out[] = '';
				}
			}

			$out[] = $line;

			$kind = $meta['kind'];
			if ($kind === 'note') {
				$trim = rtrim($line);
				if (!$inNote && preg_match('/^\[\*+/u', ltrim($line))) {
					$inNote = true;
				}
				if ($inNote && substr($trim, -1) === ']') {
					$inNote = false;
				}
			} elseif ($kind === 'block_open' || $kind === 'info_open' || $kind === 'block_open_inline') {
				$stack[] = $meta['block'] ?: substr(trim($line), 0, 1);
			} elseif (($kind === 'block_close' || $kind === 'info_close') && $stack) {
				array_pop($stack);
			}

			$prevMeta = $meta;
		}

		$text = implode("\n", $out);
		$text = preg_replace("/\n{4,}/", "\n\n\n", $text);
		$text = $this->stripEolSpaces($text);
		return rtrim($text) . "\n";
	}

	/**
	 * Macro FindOneEmptyRow idea: single blank between body paragraphs → two
	 * (plot separator of “empty lines” type — docs/sfb/divider).
	 * Leaves structural gaps (section / * * * / headers / blocks / notes) alone.
	 */
	public function upgradeSingleBlanks(string $s): string {
		$s = str_replace(["\r\n", "\r"], "\n", $s);
		$raw = explode("\n", $s);
		$out = [];
		$stack = [];
		$inNote = false;
		$pendingBlanks = 0;
		$prevMeta = null;
		$flushBlanks = function ($nextMeta) use (&$out, &$pendingBlanks, &$prevMeta, &$stack) {
			if ($pendingBlanks <= 0) {
				return;
			}
			$depth = count($stack);
			$upgrade = $pendingBlanks === 1
				&& $prevMeta
				&& ($prevMeta['kind'] === 'body')
				&& ($nextMeta['kind'] === 'body')
				&& $depth === 0;
			$n = $upgrade ? 2 : $pendingBlanks;
			if ($n > 2) {
				$n = 2;
			}
			for ($b = 0; $b < $n; $b++) {
				$out[] = '';
			}
			$pendingBlanks = 0;
		};

		foreach ($raw as $line) {
			if (trim($line) === '') {
				$pendingBlanks++;
				continue;
			}
			$meta = $this->blankLineMeta($line);
			if ($inNote) {
				$meta = ['kind' => 'note', 'level' => 0, 'block' => null];
			}
			$flushBlanks($meta);
			$out[] = $line;

			$kind = $meta['kind'];
			if ($kind === 'note') {
				$trim = rtrim($line);
				if (!$inNote && preg_match('/^\[\*+/u', ltrim($line))) {
					$inNote = true;
				}
				if ($inNote && substr($trim, -1) === ']') {
					$inNote = false;
				}
			} elseif ($kind === 'block_open' || $kind === 'info_open' || $kind === 'block_open_inline') {
				$stack[] = $meta['block'] ?: substr(trim($line), 0, 1);
			} elseif (($kind === 'block_close' || $kind === 'info_close') && $stack) {
				array_pop($stack);
			}
			$prevMeta = $meta;
		}
		return rtrim(implode("\n", $out)) . "\n";
	}

	/**
	 * @return array{kind:string,level:int,block:?string}
	 */
	private function blankLineMeta(string $line): array {
		$t = rtrim($line);
		$trim = trim($line);
		if ($trim === '* * *' || $trim === '***' || $trim === '*  *  *') {
			return ['kind' => 'separator', 'level' => 0, 'block' => null];
		}
		if (preg_match('/^(>{1,5})\t/u', $t, $m) || preg_match('/^(>{1,5})$/u', $trim, $m)) {
			return ['kind' => 'section', 'level' => strlen($m[1]), 'block' => null];
		}
		if (preg_match('/^\|\t/u', $t) || $trim === '|') {
			return ['kind' => 'title', 'level' => 0, 'block' => null];
		}
		if (preg_match('/^@@?\t/u', $t) || $trim === '@' || $trim === '@@') {
			return ['kind' => 'author', 'level' => 0, 'block' => null];
		}
		if (preg_match('/^#\t/u', $t) || $trim === '#') {
			return ['kind' => 'subtitle', 'level' => 0, 'block' => null];
		}
		if (preg_match('/^\[\*+/u', $trim)) {
			return ['kind' => 'note', 'level' => 0, 'block' => null];
		}
		if (preg_match('/^([ACDEFIPMTS])>$/u', $trim, $m)) {
			return [
				'kind' => $m[1] === 'I' ? 'info_open' : 'block_open',
				'level' => 0,
				'block' => $m[1],
			];
		}
		if (preg_match('/^([ACDEFIPMTS])\$$/u', $trim, $m)) {
			return [
				'kind' => $m[1] === 'I' ? 'info_close' : 'block_close',
				'level' => 0,
				'block' => $m[1],
			];
		}
		if (preg_match('/^([ACDEFIPMTS])>\t/u', $t, $m)) {
			return ['kind' => 'block_open_inline', 'level' => 0, 'block' => $m[1]];
		}
		return ['kind' => 'body', 'level' => 0, 'block' => null];
	}

	/**
	 * @param array{kind:string,level:int,block:?string} $prev
	 * @param array{kind:string,level:int,block:?string} $next
	 */
	private function blanksBetween(
		array $prev,
		array $next,
		int $depthBeforeNext,
		$blockTop,
		bool $nextIsFinalInfo
	): int {
		$pk = $prev['kind'];
		$nk = $next['kind'];

		// Inside X>…X$: packed. Stanza gaps in P>/F> are preserved separately.
		if ($depthBeforeNext > 0
			&& !in_array($pk, ['block_open', 'info_open', 'block_open_inline'], true)
			&& !in_array($nk, ['block_close', 'info_close'], true)
		) {
			return 0;
		}

		$headerish = ['title', 'author', 'subtitle'];

		// | / @ / # cluster — no blanks between parts of the title block
		if (in_array($pk, $headerish, true) && in_array($nk, $headerish, true)) {
			return 0;
		}

		// Footnotes stick to host (docs/sfb/footnote)
		if ($pk === 'note' || $nk === 'note') {
			if ($pk === 'separator' || $nk === 'separator') {
				return 1;
			}
			if ($nk === 'section') {
				return 2;
			}
			return 0;
		}

		// No blank right after X> / before X$ (forum: don’t frame blocks with empties)
		if (in_array($pk, ['block_open', 'info_open', 'block_open_inline'], true)) {
			return 0;
		}
		if (in_array($nk, ['block_close', 'info_close'], true)) {
			return 0;
		}

		// docs/sfb/section: multi-line same-level titles glued; different levels → 1
		if ($pk === 'section' && $nk === 'section') {
			return ((int) $prev['level'] === (int) $next['level']) ? 0 : 1;
		}

		// docs/sfb/divider: one blank above/below * * *
		if ($pk === 'separator' || $nk === 'separator') {
			return 1;
		}

		// docs/sfb/section: 2 before section, 1 after
		if ($nk === 'section') {
			return 2;
		}
		if ($pk === 'section') {
			return 1;
		}

		if ($nk === 'info_open' && $nextIsFinalInfo) {
			return 2;
		}
		if ($pk === 'info_close') {
			return 1;
		}

		// After |/@/# before body or annotation — one visual gap
		if (in_array($pk, $headerish, true)) {
			return 1;
		}

		// body↔body / body↔block: 0 (plot separators = blank_single → exactly 2)
		return 0;
	}

	/**
	 * Chitanka: местоимението ѝ → й
	 * Also и/И + combining acute (U+0301), common from Word.
	 */
	public function replaceYi(string $s): string {
		$s = str_replace(['ѝ', 'Ѝ'], ['й', 'Й'], $s);
		$s = str_replace(["и\xCC\x81", "И\xCC\x81"], ['й', 'Й'], $s); // combining acute
		$s = str_replace(["и\xCD\x81", "И\xCD\x81"], ['й', 'Й'], $s); // combining acute tone
		return $s;
	}

	/**
	 * Apply a character-level replace to paragraph plain/runs/cells
	 * so the Word view matches the SFB text.
	 *
	 * Quotes MUST run on the whole paragraph (joined runs). Per-run replace
	 * flips a closing “ at the start of a run into „ → dozens of “unclosed „”.
	 */
	public function applyToDocument(array $document, string $action): array {
		if (in_array($action, ['blank_lines', 'blanks', 'blank_single', 'single_blank', 'tabs'], true)) {
			return $document;
		}
		$fn = $this->transformCallable($action);
		$joinFirst = in_array($action, ['quotes_bg', 'quotes_fr', 'quotes_straight'], true);
		$paras = $document['paragraphs'] ?? [];
		foreach ($paras as &$p) {
			if ($joinFirst && !empty($p['runs']) && is_array($p['runs'])) {
				$this->applyFnToJoinedRuns($p, $fn);
			} else {
				if (isset($p['plain'])) {
					$p['plain'] = $fn((string) $p['plain']);
				}
				if (!empty($p['runs']) && is_array($p['runs'])) {
					foreach ($p['runs'] as &$run) {
						if (isset($run['text'])) {
							$run['text'] = $fn((string) $run['text']);
						}
						if (!empty($run['sfb'])) {
							$run['sfb'] = $fn((string) $run['sfb']);
						}
					}
					unset($run);
				}
			}
			if (!empty($p['rows']) && is_array($p['rows'])) {
				foreach ($p['rows'] as &$row) {
					if (!is_array($row)) {
						continue;
					}
					foreach ($row as &$cell) {
						// Cells are short; still join-safe to apply whole cell string
						$cell = $fn((string) $cell);
					}
					unset($cell);
				}
				unset($row);
			}
		}
		unset($p);
		$document['paragraphs'] = $paras;
		return $document;
	}

	/**
	 * Transform plain + runs as one string, then slice result back into runs.
	 * Prefer length-preserving transforms (quote char ↔ quote char).
	 */
	private function applyFnToJoinedRuns(array &$p, callable $fn): void {
		$runs = $p['runs'];
		$parts = [];
		$lens = [];
		foreach ($runs as $run) {
			// Prefer sfb when present (already marked); else raw text
			$t = !empty($run['sfb']) ? (string) $run['sfb'] : (string) ($run['text'] ?? '');
			$parts[] = $t;
			$lens[] = mb_strlen($t, 'UTF-8');
		}
		$joined = implode('', $parts);
		if ($joined === '' && isset($p['plain'])) {
			$p['plain'] = $fn((string) $p['plain']);
			return;
		}
		$fixed = $fn($joined);
		$p['plain'] = $fixed;

		$fixedLen = mb_strlen($fixed, 'UTF-8');
		$sum = array_sum($lens);
		if ($fixedLen === $sum) {
			$offset = 0;
			foreach ($runs as $i => &$run) {
				$chunk = mb_substr($fixed, $offset, $lens[$i], 'UTF-8');
				$offset += $lens[$i];
				if (!empty($run['sfb'])) {
					$run['sfb'] = $chunk;
				}
				$run['text'] = $chunk;
			}
			unset($run);
			$p['runs'] = $runs;
			return;
		}
		// Length changed (OCR ,,→“) — put whole result on first run, clear the rest
		$first = true;
		foreach ($runs as &$run) {
			if ($first) {
				$run['text'] = $fixed;
				if (!empty($run['sfb'])) {
					$run['sfb'] = $fixed;
				}
				$first = false;
			} else {
				$run['text'] = '';
				if (isset($run['sfb'])) {
					$run['sfb'] = '';
				}
			}
		}
		unset($run);
		$p['runs'] = $runs;
		$p['plain'] = $fixed;
	}

	/** Bound transform for one replace action — avoids switch-per-string in applyToDocument. */
	private function transformCallable(string $action): callable {
		switch ($action) {
			case 'dashes':
				return function (string $s) { return $this->replaceDashes($s); };
			case 'quotes_bg':
				return function (string $s) { return $this->replaceQuotes($s, self::QUOTE_BG); };
			case 'quotes_fr':
				return function (string $s) { return $this->replaceQuotes($s, self::QUOTE_FR); };
			case 'quotes_straight':
				return function (string $s) { return $this->replaceQuotes($s, self::QUOTE_STRAIGHT); };
			case 'spaces':
				return function (string $s) { return $this->replaceSpaces($s); };
			case 'misc':
				return function (string $s) { return $this->replaceMisc($s); };
			case 'ellipsis':
			case 'dots':
				return function (string $s) { return $this->replaceEllipsis($s); };
			case 'optimize':
				return function (string $s) { return $this->optimizeModifiers($s); };
			case 'case_upper':
				return function (string $s) { return mb_strtoupper($s, 'UTF-8'); };
			case 'case_lower':
				return function (string $s) { return mb_strtolower($s, 'UTF-8'); };
			case 'case_sentence':
				return function (string $s) { return $this->toSentenceCase($s); };
			case 'yi':
				return function (string $s) { return $this->replaceYi($s); };
			default:
				return function (string $s) use ($action) { return $this->apply($s, $action); };
		}
	}

	/**
	 * After normalizeBlankLines(): rebuild paragraph list so Word view shows
	 * the empty rows (2 before section, 1 after, etc.). Keeps content paras.
	 */
	public function rebuildParagraphsForBlankLines(array $document, string $normalizedText): array {
		$old = $document['paragraphs'] ?? [];
		$content = [];
		foreach ($old as $p) {
			if ($this->isContentParagraph($p)) {
				$content[] = $p;
			}
		}

		$lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $normalizedText));
		$new = [];
		$qi = 0;
		$pendingEmpty = 0;
		$flushEmpty = function () use (&$new, &$pendingEmpty) {
			for ($i = 0; $i < $pendingEmpty; $i++) {
				$new[] = $this->makeEmptyParagraph();
			}
			$pendingEmpty = 0;
		};

		$blockDepth = 0;
		foreach ($lines as $line) {
			$trim = trim($line);
			if (preg_match('/^[ACDEFIPMTS]>$/u', $trim)) {
				$blockDepth++;
				continue; // open is an attribute, not a Word row
			}
			if (preg_match('/^[ACDEFIPMTS]\$$/u', $trim)) {
				if ($blockDepth > 0) {
					$blockDepth--;
				}
				continue;
			}
			if ($trim === '') {
				// Never insert spacer rows inside X>…X$ — they tear blocks on rebuild
				if ($blockDepth > 0) {
					$pendingEmpty = 0;
					continue;
				}
				$pendingEmpty++;
				continue;
			}
			// Footnote bodies are emitted from the host paragraph's footnoteRefs —
			// not separate Word rows. Consuming a content para here shifts everything
			// and re-introduces bogus blanks on the next Word→SFB sync.
			if (preg_match('/^\s*\[\*/u', $line)) {
				$pendingEmpty = 0;
				continue;
			}
			$flushEmpty();
			if ($qi < count($content)) {
				$new[] = $content[$qi];
				$qi++;
			} else {
				$new[] = $this->paragraphFromSfbLine($line);
			}
		}
		// Trailing blanks after last content are not kept as Word rows
		$pendingEmpty = 0;
		while ($qi < count($content)) {
			$new[] = $content[$qi];
			$qi++;
		}

		$document['paragraphs'] = $new;
		return $document;
	}

	private function isContentParagraph(array $p): bool {
		if (($p['type'] ?? '') === 'table') {
			return true;
		}
		if (!empty($p['image'])) {
			return true;
		}
		$plain = trim((string) ($p['plain'] ?? ''));
		if ($plain !== '') {
			return true;
		}
		if (!empty($p['manualMarker']) || !empty($p['blockMarker']) || !empty($p['blocks'])) {
			return true;
		}
		if (!empty($p['applied']['heading']) || !empty($p['applied']['centered'])) {
			return true;
		}
		if (!empty($p['headingLevel'])) {
			return true;
		}
		if (!empty($p['footnoteRefs'])) {
			return true;
		}
		return false;
	}

	private function makeEmptyParagraph(): array {
		return [
			'id' => 'blank-' . uniqid('', true),
			'type' => 'paragraph',
			'plain' => '',
			'runs' => [[
				'text' => '',
				'flags' => [
					'bold' => false, 'italic' => false, 'underline' => false,
					'strike' => false, 'sup' => false, 'sub' => false,
				],
			]],
			'styleId' => null,
			'headingLevel' => null,
			'centered' => false,
			'image' => null,
			'footnoteRefs' => [],
			'manualMarker' => null,
			'blockMarker' => null,
			'blockId' => null,
			'blocks' => [],
			'applied' => [],
		];
	}

	private function paragraphFromSfbLine(string $line): array {
		$p = $this->makeEmptyParagraph();
		$t = $line;
		if (preg_match('/^(>{1,5}|@@|[|#@!FN]|Fline)\t(.*)$/us', $t, $m)) {
			$p['manualMarker'] = $m[1] === 'F' ? 'Fline' : $m[1];
			$t = $m[2];
		} elseif (preg_match('/^\t(.*)$/us', $t, $m)) {
			$t = $m[1];
		}
		$p['plain'] = $t;
		$p['runs'] = [[
			'text' => $t,
			'flags' => [
				'bold' => false, 'italic' => false, 'underline' => false,
				'strike' => false, 'sup' => false, 'sub' => false,
			],
		]];
		return $p;
	}

	/**
	 * ПЪРВА ГЛАВА → Първа глава (per line; keep SFB prefixes/tabs).
	 */
	public function toSentenceCase(string $s): string {
		$lines = explode("\n", $s);
		foreach ($lines as &$line) {
			if ($line === '') {
				continue;
			}
			if (preg_match('/^((?:[ACDEFIPMST][>$]|>>>>>|>>>>|>>>|>>|>|@@|[|#@!FN])?\t*)(.*)$/us', $line, $m)) {
				$line = $m[1] . $this->sentenceCaseChunk($m[2]);
			} else {
				$line = $this->sentenceCaseChunk($line);
			}
		}
		unset($line);
		return implode("\n", $lines);
	}

	private function sentenceCaseChunk(string $t): string {
		$t = mb_strtolower($t, 'UTF-8');
		if ($t === '') {
			return $t;
		}
		return preg_replace_callback('/^(\P{L}*)(\p{L})/u', function ($m) {
			return $m[1] . mb_strtoupper($m[2], 'UTF-8');
		}, $t, 1);
	}

	/**
	 * NormalizeDashes (SFBReplace) + replaceDashes (sfb-check).
	 */
	public function replaceDashes(string $s): string {
		// Soft hyphen / discretionary hyphen
		$s = str_replace(["\xC2\xAD", '¬'], '', $s);
		// Horizontal bar → em dash
		$s = str_replace("\xE2\x80\x95", '—', $s);
		// Number/roman ranges → en dash
		$s = preg_replace('/\b([\d,. ]+)-([\d,.]+)\b/u', '$1–$2', $s);
		$s = preg_replace('/\b(\d+)\s*[—\-]\s*(\d+)\b/u', '$1–$2', $s);
		$s = preg_replace('/\b([IXV]+)[—\-]([IXV]+)\b/u', '$1–$2', $s);
		// Speech / dash between spaces → em dash (macros: " - " → " — ")
		$s = preg_replace('/([\s(«„"])[-–\xC2\xAD](\s)/u', '$1—$2', $s);
		$s = str_replace(' - ', ' — ', $s);
		$s = preg_replace('/ -$/um', ' —', $s);
		$s = str_replace('(- ', '(— ', $s);
		// Tab / line-start speech dashes → em dash (Word often uses en-dash –)
		$s = preg_replace('/^\t- /um', "\t— ", $s);
		$s = preg_replace('/^\t– /um', "\t— ", $s);
		$s = preg_replace('/^– /um', '— ', $s);
		$s = str_replace(' – ', ' — ', $s);
		// «- → «—
		$s = str_replace('«- ', '«— ', $s);
		$s = str_replace('„- ', '„— ', $s);
		return $s;
	}

	/**
	 * Quotes: first simplify all to ", then assign open/close by context (sfb-check Replacer).
	 * Must stay O(n) — mb_substr-per-char on a whole book is effectively unusable.
	 */
	public function replaceQuotes(string $s, string $mode = self::QUOTE_BG): string {
		$open = '„';
		$close = '“';
		if ($mode === self::QUOTE_FR) {
			$open = '«';
			$close = '»';
		} elseif ($mode === self::QUOTE_STRAIGHT) {
			$s = $this->normalizeOcrFakeQuotes($s);
			return preg_replace('/[«»„“”‚‟❝❞]/u', '"', $s);
		}

		// OCR often closes with ,, or ‚‚ instead of “
		$s = $this->normalizeOcrFakeQuotes($s);

		// Simplify all curly/french (and lookalikes) to "
		$s = preg_replace('/[«»„“”‚‟❝❞]/u', '"', $s);
		if ($s === null || $s === '') {
			return (string) $s;
		}
		if (strpos($s, '"') === false) {
			return $s;
		}

		$chars = preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY);
		if ($chars === false || $chars === []) {
			return $s;
		}

		$out = [];
		$quotesOpen = 0;
		$len = count($chars);
		for ($i = 0; $i < $len; $i++) {
			$ch = $chars[$i];
			if ($ch !== '"') {
				$out[] = $ch;
				continue;
			}
			$prev = $i > 0 ? $chars[$i - 1] : null;
			$next = $i + 1 < $len ? $chars[$i + 1] : null;
			if ($this->quoteOpens($prev, $next)) {
				$quotesOpen++;
				$out[] = $open;
			} elseif ($this->quoteCloses($prev, $next)) {
				$quotesOpen = max(0, $quotesOpen - 1);
				$out[] = $close;
			} else {
				$out[] = $quotesOpen > 0 ? $close : $open;
				$quotesOpen = $quotesOpen > 0 ? $quotesOpen - 1 : $quotesOpen + 1;
			}
		}
		return implode('', $out);
	}

	/**
	 * Scanned books: „фраза,, / „фраза‚‚ / „фраза'' → real quote char for the stack.
	 */
	private function normalizeOcrFakeQuotes(string $s): string {
		$s = preg_replace('/(?<=[\p{L}\p{N}!?….:;])(?:,,|‚‚|\'\')(?=[\s\p{P}]|$)/u', '"', $s) ?? $s;
		$s = preg_replace('/(?<=[\s:(—–\-])(?:,,|‚‚)(?=[\p{L}\p{N}])/u', '"', $s) ?? $s;
		return $s;
	}
	private function quoteOpens(?string $prev, ?string $next): bool {
		return $prev === null || preg_match('/[\s_(\[\{„«]/u', $prev);
	}

	private function quoteCloses(?string $prev, ?string $next): bool {
		if ($next === null) {
			return true;
		}
		if (preg_match('/[\s,;:.!?…_)\]\}"»\*]/u', $next)) {
			return true;
		}
		// "дума"- → closing before hyphen after letter
		if ($next === '-' && $prev !== null && preg_match('/\p{L}/u', $prev)) {
			return true;
		}
		return false;
	}

	public function replaceSpaces(string $s): string {
		$s = str_replace(["\r\n", "\r"], "\n", $s);
		// nbsp → space, then Mandor / sfb-check: leading, trailing, doubles
		$s = str_replace("\xC2\xA0", ' ', $s);
		$s = preg_replace('/\t +| +\t/u', "\t", $s);
		$s = $this->stripEolSpaces($s);
		$s = preg_replace('/\n +/u', "\n", $s);
		// Compress multiple spaces (F>/F$ keep doubles — skip roughly via line walk)
		$s = $this->compressSpacesOutsidePre($s);
		$s = preg_replace("/\n\t\n/", "\n\n", $s);
		return $s;
	}

	/** Trailing spaces/tabs/nbsp at EOL — we must never leave these (Mandor: „празен знак в края“). */
	public function stripEolSpaces(string $s): string {
		$s = str_replace(["\r\n", "\r"], "\n", $s);
		$s = preg_replace('/[ \t\x{00A0}]+$/um', '', $s);
		return $s;
	}

	private function compressSpacesOutsidePre(string $s): string {
		$lines = explode("\n", $s);
		$out = [];
		$inF = false;
		foreach ($lines as $line) {
			$trim = trim($line);
			if ($trim === 'F>' || preg_match('/^F>\t/u', $trim)) {
				$inF = true;
				$out[] = $line;
				continue;
			}
			if ($trim === 'F$') {
				$inF = false;
				$out[] = $line;
				continue;
			}
			if ($inF || preg_match('/^F\t/u', $line)) {
				$out[] = $line;
				continue;
			}
			$out[] = preg_replace('/ {2,}/u', ' ', $line) ?? $line;
		}
		return implode("\n", $out);
	}

	/**
	 * InsertSFBTABs (SFBPreprocess) / insertTabs (sfb_master.js).
	 */
	public function insertTabs(string $s): string {
		$s = "\t" . str_replace("\n", "\n\t", $s);
		$s = preg_replace("/\n\t\n/", "\n\n", $s);
		$s = preg_replace("/\n\t\t/", "\n\t", $s);
		// One-line markers
		$s = preg_replace('/\t([|#@FS!\^]\t)/u', '$1', $s);
		$s = preg_replace('/\t(@@\t)/u', '$1', $s);
		// Block markers
		$s = preg_replace('/\t([ACEDFILPSTNM][>$]\n)/u', '$1', $s);
		// Sections
		$s = preg_replace('/\t(>+[\t\n])/u', '$1', $s);
		return $s;
	}

	/**
	 * FixElipsis (SFBReplace.bas): "..." / ". . ." → … (U+2026).
	 */
	public function replaceEllipsis(string $s): string {
		return str_replace(['...', '. . .'], '…', $s);
	}

	public function replaceMisc(string $s): string {
		// Ellipsis (same as dedicated FixElipsis)
		$s = $this->replaceEllipsis($s);
		// Apostrophes → '
		$s = preg_replace('/[‘’‛′]/u', "'", $s);
		// Soft hyphens
		$s = str_replace(["\xC2\xAD", '¬'], '', $s);
		// Extended symbol replacements from SFBExt
		$s = str_replace([' .', ' ,', ' ?', ' !', ' …'], ['.', ',', '?', '!', '…'], $s);
		// Chitanka: ѝ → й
		$s = $this->replaceYi($s);
		return $s;
	}

	/**
	 * Accents → only short _ / __. Convert every {e}/{s}; speech spacing; leave glue to checker.
	 */
	public function optimizeModifiers(string $s): string {
		$dash = '[-\x{2013}\x{2014}]';

		// Combined / collision → __
		$s = preg_replace('/\{s\}\{e\}([^\n]+?)\{\/e\}\{\/s\}/u', '__$1__', $s);
		$s = preg_replace('/\{e\}\{s\}([^\n]+?)\{\/s\}\{\/e\}/u', '__$1__', $s);
		$s = preg_replace('/\{s\}_([^\n]+?)_\{\/s\}/u', '__$1__', $s);
		$s = preg_replace('/\{e\}__([^\n]+?)__\{\/e\}/u', '__$1__', $s);
		$s = preg_replace('/(?<!_)___([^\n]+?)___(?!_)/u', '__$1__', $s);
		// ALL {e}/{s} → _ / __
		$s = preg_replace_callback('/\{e\}([^\n]*?)\{\/e\}/u', function ($m) {
			$inner = $m[1];
			if (preg_match('/^__(.*)__$/us', $inner, $im) || preg_match('/^_(.*)_$/us', $inner, $im)) {
				$inner = $im[1];
			}
			return '_' . $inner . '_';
		}, $s);
		$s = preg_replace_callback('/\{s\}([^\n]*?)\{\/s\}/u', function ($m) {
			$inner = $m[1];
			if (preg_match('/^__(.*)__$/us', $inner, $im) || preg_match('/^_(.*)_$/us', $inner, $im)) {
				$inner = $im[1];
			}
			return '__' . $inner . '__';
		}, $s);

		// Speech spacing around short markers only
		$s = preg_replace('/^\t +(' . $dash . ')/um', "\t$1", $s);
		$s = preg_replace('/^(\t?)(_{1,2})\s*(' . $dash . ')\s*/um', '$1$3 $2', $s);
		$s = preg_replace('/(' . $dash . ')(_{1,2})/u', '$1 $2', $s);
		$s = preg_replace('/(_{1,2})(' . $dash . ')/u', '$1 $2', $s);
		$s = preg_replace('/(' . $dash . '\s*)(_{1,2})(\s+)(?=[\p{L}\p{N}])/u', '$1$2', $s);
		$s = preg_replace('/(' . $dash . ')\s{2,}(_{1,2})/u', '$1 $2', $s);

		// Orphan "_" after speech dash → paired _…_
		$s = preg_replace(
			'/(' . $dash . ' )_([^_\n]+?)(?=\s*' . $dash . '|\s*$)/u',
			'$1_$2_',
			$s
		);

		return $this->stripEolSpaces($s);
	}
}
