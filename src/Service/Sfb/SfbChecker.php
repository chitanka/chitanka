<?php namespace App\Service\Sfb;

/**
 * SFB checks: structure + Mandor MarkFishyPlaces (SFBCheck.bas /
 * tools.chitanka.info/sfb-check) + TOCChecker-style section/TOC rules.
 *
 * Issues use kind/label like format findings so the check screen can filter
 * and walk them one-by-one.
 */
class SfbChecker {

	/** Default “често срещани некоректни думи” from Mandor / sfb-check. */
	const DEFAULT_BAD_WORDS = [
		'ие', 'йе', 'иа', 'йа', 'ог', 'ое', 'ее', 'сс', 'па', 'ио', 'йо', 'пе', 'ше', 'сн',
		'нешо', 'нишо', 'зашо', 'току що', 'конто', 'понита',
		'горе долу', 'долу горе', 'насам натам',
	];

	/** Soft cap so huge books stay usable in the one-by-one UI. */
	const MAX_ISSUES = 1200;
	const MAX_PER_KIND = [
		'latin' => 60,
		'digit' => 40,
		'typography' => 500,
		'paragraph' => 150,
		'blank' => 80,
		'word' => 80,
		'quote' => 80,
		'footnote' => 40,
		'modifier' => 120,
		'block' => 80,
		'toc' => 80,
	];

	/** Inline modifiers recognised by SfbConverter / MyLibToFB2. */
	const KNOWN_MODIFIERS = ['e', 's', 'del', 'sup', 'sub', 'pre', 'm'];

	/** Block markers from SfbConverter (incl. N notice, R raw). */
	const BLOCK_CODES = 'ACDEFINPRSTM';

	/** @var list<int>|null byte offset of each line start (for PCRE offsets → line #) */
	private $lineByteStarts = null;

	public function check(string $text, array $meta = []): array {
		$text = str_replace(["\r\n", "\r"], "\n", $text);
		$lines = explode("\n", $text);
		$this->lineByteStarts = $this->buildLineByteStarts($lines);
		$issues = [];
		$this->lastGamebookMap = null;

		// Structure first (MyLibToFB2 / SfbConverter), then Mandor fishy places.
		// Footnotes last so „Следваща“ doesn’t drown in [*].
		$issues = array_merge($issues, $this->checkModifiers($lines));
		$issues = array_merge($issues, $this->checkUnclosedBlocks($lines));
		$issues = array_merge($issues, $this->checkUnknownMarkers($lines));
		$issues = array_merge($issues, $this->checkEmptyOneLiners($lines));
		$issues = array_merge($issues, $this->checkBadLineStarts($lines));
		$issues = array_merge($issues, $this->checkSectionHierarchyAndGlue($lines));
		$issues = array_merge($issues, $this->checkMissingImages($text, $meta['imageFiles'] ?? []));
		$issues = array_merge($issues, $this->checkInfoBlockPosition($lines));
		$issues = array_merge($issues, $this->checkTocStructure($lines, $meta));
		$issues = array_merge($issues, $this->checkQuotes($text, $lines));
		$issues = array_merge($issues, $this->checkLatinAndDigits($text, $lines));
		$issues = array_merge($issues, $this->checkFishyPlaces($text, $lines));
		$issues = array_merge($issues, $this->checkParagraphEndPunctuation($lines));
		$issues = array_merge($issues, $this->checkSingleBlankLines($lines));
		$issues = array_merge($issues, $this->checkBadWords($text, $lines, $meta['badWords'] ?? null));
		$issues = array_merge($issues, $this->checkShortMarkerInsideWord($text, $lines));
		$issues = array_merge($issues, $this->checkFootnotes($lines));

		if (($meta['mode'] ?? '') === 'gamebook') {
			$issues = array_merge($issues, $this->checkGamebookRefs($lines));
		}
		$this->lineByteStarts = null;

		$issues = $this->capIssues($issues);

		foreach ($issues as $i => &$issue) {
			$issue['id'] = 'i' . $i;
			$issue['status'] = 'pending';
			if (empty($issue['kind'])) {
				$issue['kind'] = 'structure';
			}
			if (empty($issue['label'])) {
				$issue['label'] = $issue['source'] ?? $issue['kind'];
			}
			if (empty($issue['group'])) {
				$issue['group'] = $issue['source'] ?? $issue['kind'];
			}
			// Exact hit for apply/replace; snippet = wider context for the popup
			if (!isset($issue['hit']) && isset($issue['snippet'])) {
				$issue['hit'] = $issue['snippet'];
			}
			$issue['snippet'] = $this->enrichSnippet(
				$lines,
				isset($issue['line']) ? $issue['line'] : null,
				(string) ($issue['snippet'] ?? '')
			);
			// Never leave blank rows in the check list (short UTF-8 hits used to wipe display)
			if (trim((string) ($issue['hit'] ?? '')) === '' && trim((string) $issue['snippet']) !== '') {
				$issue['hit'] = mb_substr(trim(preg_replace('/\s+/u', ' ', $issue['snippet']) ?? $issue['snippet']), 0, 80);
			}
			$issue['fragment'] = trim((string) ($issue['hit'] ?? '')) !== ''
				? $issue['hit']
				: ($issue['snippet'] ?? '');
		}
		unset($issue);

		return $issues;
	}

	/** UTF-8-safe window around a PCRE byte offset. */
	private function contextAroundByte(string $text, int $byteOff, string $snip, int $padChars = 28): string {
		if ($byteOff < 0) {
			return $snip;
		}
		$prefix = substr($text, 0, $byteOff);
		$charPos = mb_strlen($prefix, 'UTF-8');
		$start = max(0, $charPos - $padChars);
		$len = $padChars + mb_strlen($snip, 'UTF-8') + $padChars;
		$chunk = mb_substr($text, $start, $len, 'UTF-8');
		$chunk = trim(preg_replace('/\s+/u', ' ', $chunk) ?? $chunk);
		return $chunk !== '' ? $chunk : $snip;
	}

	private function issue(
		string $kind,
		string $source,
		string $label,
		string $message,
		string $hit,
		$line,
		string $severity = ''
	): array {
		$hit = $this->utf8Clean($hit);
		if ($severity === '') {
			$severity = $this->defaultSeverity($kind, $label);
		}
		return [
			'kind' => $kind,
			'source' => $source,
			'label' => $label,
			'message' => $message,
			'snippet' => $hit,
			'hit' => $hit,
			'line' => $line,
			'group' => $source,
			'severity' => $severity === 'critical' ? 'critical' : 'warn',
		];
	}

	private function defaultSeverity(string $kind, string $label): string {
		if (in_array($kind, ['modifier', 'structure', 'block'], true)) {
			return 'critical';
		}
		if ($kind === 'quote' && in_array($label, ['„“', '«»'], true)) {
			return 'critical';
		}
		if (in_array($label, ['_ в дума', '__ в дума', 'слепен маркер', 'начало на ред', 'кирилица в маркер'], true)) {
			return 'critical';
		}
		return 'warn';
	}

	private function utf8Clean(string $s): string {
		if ($s === '' || mb_check_encoding($s, 'UTF-8')) {
			return $s;
		}
		$fixed = @iconv('UTF-8', 'UTF-8//IGNORE', $s);
		return is_string($fixed) ? $fixed : '';
	}

	private function capIssues(array $issues): array {
		$counts = [];
		$out = [];
		$omitted = [];
		foreach ($issues as $issue) {
			$k = $issue['kind'] ?? 'other';
			$counts[$k] = ($counts[$k] ?? 0) + 1;
			$max = self::MAX_PER_KIND[$k] ?? null;
			if ($max !== null && $counts[$k] > $max) {
				$omitted[$k] = ($omitted[$k] ?? 0) + 1;
				continue;
			}
			if (count($out) >= self::MAX_ISSUES) {
				$omitted['_total'] = ($omitted['_total'] ?? 0) + 1;
				continue;
			}
			$out[] = $issue;
		}
		foreach ($omitted as $k => $n) {
			if ($n <= 0) {
				continue;
			}
			$label = $k === '_total' ? 'лимит' : $k;
			$out[] = $this->issue(
				'summary',
				'обобщение',
				'Още…',
				"Пропуснати още $n забележки ($label) — оправи показаните и пусни пак",
				$label,
				null
			);
		}
		return $out;
	}

	/**
	 * MyLibToFB2 modifier checks: unknown, re-open, close without open,
	 * wrong close order, unclosed at EOF. Also {#style}…{/#}.
	 */
	private function checkModifiers(array $lines): array {
		$issues = [];
		$stack = []; // list of ['tag'=>, 'line'=>, 'hit'=>]
		$known = array_fill_keys(self::KNOWN_MODIFIERS, true);
		$known['#'] = true; // style name via {#…} / {/#} ; also {#id}…{/#} links

		foreach ($lines as $i => $line) {
			// Cyrillic lookalikes in braces — break converters
			if (preg_match_all('/\{(\/?)([а-яА-ЯёЁ]+)\}/u', $line, $cm, PREG_SET_ORDER)) {
				foreach ($cm as $cyr) {
					$issues[] = $this->issue(
						'modifier',
						'MyLibToFB2',
						'кирилица в маркер',
						'Модификатор с кирилица (трябва латиница): ' . $cyr[0],
						$cyr[0],
						$i,
						'critical'
					);
				}
			}
			// Glued to letters: {e}аз / {/e}съм / аз{e}
			if (preg_match_all('/\{\/?[A-Za-z#][A-Za-z0-9_#-]*\}(?=\p{L})|(?<=\p{L})\{\/?[A-Za-z#][A-Za-z0-9_#-]*\}/u', $line, $gm)) {
				foreach (array_slice($gm[0], 0, 20) as $g) {
					$issues[] = $this->issue(
						'modifier',
						'MyLibToFB2',
						'слепен маркер',
						'Модификатор залепен за буква (трябва интервал или _…_): ' . $g,
						$g,
						$i,
						'critical'
					);
				}
			}

			if (!preg_match_all('/\{(\/?)([#a-zA-Z0-9_-]+)\}/u', $line, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
				continue;
			}
			foreach ($mm as $m) {
				$full = $m[0][0];
				$closing = ($m[1][0] === '/');
				$rawTag = $m[2][0];
				// {#name} opens style/link; {/#} closes — normalise tag to '#'
				if (!$closing && isset($rawTag[0]) && $rawTag[0] === '#') {
					$tag = '#';
				} elseif ($closing && ($rawTag === '#' || $rawTag === '')) {
					$tag = '#';
				} else {
					$tag = $rawTag;
				}

				$tagLower = strtolower($tag);
				if ($tag !== $tagLower && isset($known[$tagLower])) {
					$issues[] = $this->issue(
						'modifier',
						'MyLibToFB2',
						'регистър',
						'Модификатор с главна буква — трябва {' . ($closing ? '/' : '') . $tagLower . '}, намерено ' . $full,
						$full,
						$i,
						'critical'
					);
					$tag = $tagLower;
				}

				if (!isset($known[$tag])) {
					$issues[] = $this->issue(
						'modifier',
						'MyLibToFB2',
						$full,
						($closing ? 'Неизвестен модификатор (затваряне): ' : 'Неизвестен модификатор: ') . $full,
						$full,
						$i,
						'critical'
					);
					continue;
				}

				if (!$closing) {
					foreach ($stack as $open) {
						if ($open['tag'] === $tag) {
							$issues[] = $this->issue(
								'modifier',
								'MyLibToFB2',
								$full,
								'Повторно отваряне на модификатор {' . $tag . '} (вече отворен на ред ' . ($open['line'] + 1) . ')',
								$full,
								$i,
								'critical'
							);
							break;
						}
					}
					$stack[] = ['tag' => $tag, 'line' => $i, 'hit' => $full];
					continue;
				}

				// closing
				if (!$stack) {
					$issues[] = $this->issue(
						'modifier',
						'MyLibToFB2',
						$full,
						'Затваряне на неотворен модификатор ' . $full,
						$full,
						$i,
						'critical'
					);
					continue;
				}
				$top = $stack[count($stack) - 1];
				if ($top['tag'] !== $tag) {
					$issues[] = $this->issue(
						'modifier',
						'MyLibToFB2',
						$full,
						'Неправилно затваряне на модификатор: очаква се {/' . $top['tag'] . '}, намерено ' . $full
							. ' (отворен на ред ' . ($top['line'] + 1) . ')',
						$full,
						$i,
						'critical'
					);
					continue;
				}
				array_pop($stack);
			}
		}

		foreach ($stack as $left) {
			$issues[] = $this->issue(
				'modifier',
				'MyLibToFB2',
				'{' . $left['tag'] . '}',
				'Незатворени модификатори: {' . $left['tag'] . '} от ред ' . ($left['line'] + 1),
				$left['hit'],
				$left['line'],
				'critical'
			);
		}

		return $issues;
	}

	/**
	 * Block markers (MyLibToFB2 / SfbConverter): stack open/close, re-open,
	 * unexpected close, unclosed at EOF, text on block-marker line.
	 */
	private function checkUnclosedBlocks(array $lines): array {
		$issues = [];
		$stack = [];
		$codes = self::BLOCK_CODES;
		$openRe = '/^([' . $codes . '])>(.*)$/u';
		$closeRe = '/^([' . $codes . '])\$(.*)$/u';

		foreach ($lines as $i => $line) {
			$trim = rtrim($line);
			if ($trim === '') {
				continue;
			}

			if (preg_match($openRe, $trim, $m)) {
				$code = $m[1];
				$rest = $m[2];
				// docs: alone on line; converter allows X>\tpara — flag only garbage without tab
				if ($rest !== '' && !preg_match('/^\t/u', $rest)) {
					$issues[] = $this->issue(
						'block',
						'MyLibToFB2',
						$code . '>',
						'Текст на ред с блоков маркер ' . $code . '>',
						$trim,
						$i
					);
				}
				foreach ($stack as $open) {
					if ($open['code'] === $code) {
						$issues[] = $this->issue(
							'block',
							'MyLibToFB2',
							$code . '>',
							'Повторно отваряне на маркер за "' . $code . '>" (вече отворен на ред ' . ($open['line'] + 1) . ')',
							$trim,
							$i
						);
						break;
					}
				}
				$stack[] = ['code' => $code, 'line' => $i];
				continue;
			}

			if (preg_match($closeRe, $trim, $m)) {
				$code = $m[1];
				$rest = $m[2];
				if ($rest !== '') {
					$issues[] = $this->issue(
						'block',
						'MyLibToFB2',
						$code . '$',
						'Текст на ред с блоков маркер ' . $code . '$',
						$trim,
						$i
					);
				}
				if (!$stack) {
					$issues[] = $this->issue(
						'block',
						'MyLibToFB2',
						$code . '$',
						'Неочакван затварящ маркер за "' . $code . '$"',
						$trim,
						$i
					);
				} else {
					$top = array_pop($stack);
					if ($top['code'] !== $code) {
						$issues[] = $this->issue(
							'block',
							'MyLibToFB2',
							$code . '$',
							'Неочакван затварящ маркер за "' . $code . '$" (отворен ' . $top['code'] . '> на ред ' . ($top['line'] + 1) . ')',
							$trim,
							$i
						);
						// push back mismatched open — still unclosed
						$stack[] = $top;
					}
				}
				continue;
			}
		}

		foreach ($stack as $left) {
			$issues[] = $this->issue(
				'block',
				'MyLibToFB2',
				$left['code'] . '>',
				'край на файла; незатворен елемент "' . $left['code'] . '>"',
				$left['code'] . '>',
				$left['line']
			);
		}
		return $issues;
	}

	/** Непознат маркер — letter(s)+>/$ that aren’t valid block codes. */
	private function checkUnknownMarkers(array $lines): array {
		$issues = [];
		$known = array_fill_keys(str_split(self::BLOCK_CODES), true);
		foreach ($lines as $i => $line) {
			$trim = rtrim($line);
			if ($trim === '' || (isset($trim[0]) && $trim[0] === "\t")) {
				continue;
			}
			if (!preg_match('/^([A-Za-z]{1,3})([>$])/u', $trim, $m)) {
				continue;
			}
			$code = $m[1];
			if (strlen($code) === 1 && isset($known[$code])) {
				continue;
			}
			$issues[] = $this->issue(
				'structure',
				'MyLibToFB2',
				$m[0],
				'Непознат маркер: ' . $m[0],
				mb_substr($trim, 0, 40),
				$i
			);
		}
		return $issues;
	}

	/**
	 * Empty | / # / @ — always wrong.
	 * Bare > / >> alone is VALID (docs/sfb/section, „Дюн“) — not flagged here;
	 * see checkSectionHierarchyAndGlue for glue / parent rules.
	 */
	private function checkEmptyOneLiners(array $lines): array {
		$issues = [];
		foreach ($lines as $i => $line) {
			if (preg_match('/^[|#@!]\t?\s*$/u', $line) || preg_match('/^@@\t?\s*$/u', $line)) {
				$issues[] = $this->issue(
					'structure',
					'структура',
					'празен маркер',
					'Празен едноредов маркер',
					rtrim($line) !== '' ? rtrim($line) : trim($line),
					$i
				);
			}
		}
		return $issues;
	}

	/**
	 * Mandor / SfbConverter criticals for section markers (FB2-like):
	 *  - >> без предшестващо > / скок на ниво → critical
	 *  - нова подсекция СЛЕД като родителската секция вече има абзаци → critical
	 *    (подсекциите са преди тялото; няколко празни „>“ подред са OK)
	 *  - празна секция (без заглавие) слепена със следващия ред (абзац или секция);
	 *    празен ред преди следващия абзац → critical; празни в края на файла — OK
	 *  - заглавие с интервал вместо таб → critical
	 */
	private function checkSectionHierarchyAndGlue(array $lines): array {
		$issues = [];
		$n = count($lines);
		$seenLevel = [1 => false, 2 => false, 3 => false, 4 => false, 5 => false];
		$prevLevel = 0;
		/** @var array<int, array{level:int,hasBody:bool,line:int,raw:string}> */
		$stack = [];

		for ($i = 0; $i < $n; $i++) {
			$line = $lines[$i];

			// Space instead of tab after >… (common Word / OCR slip)
			if (preg_match('/^(>{1,5})[ \x{00a0}]+(\S.*)$/u', $line, $bad)) {
				$issues[] = $this->issue(
					'structure',
					'Mandor',
					'секция',
					'Заглавие на секция с интервал вместо табулатор — трябва ' . $bad[1] . "\t…",
					rtrim($line),
					$i,
					'critical'
				);
				continue;
			}

			if (preg_match('/^(>{1,5})(?:\t(.*))?$/u', rtrim($line), $m)) {
				$level = strlen($m[1]);
				$title = isset($m[2]) ? trim($m[2]) : '';
				$raw = rtrim($line);
				if ($raw === '') {
					$raw = $m[1];
				}

				// Close siblings / deeper — new section at this level
				while ($stack && $stack[count($stack) - 1]['level'] >= $level) {
					array_pop($stack);
				}

				// Подсекция след абзаци в родителя (не след празни > > >)
				if ($stack && !empty($stack[count($stack) - 1]['hasBody'])) {
					$parent = $stack[count($stack) - 1];
					$issues[] = $this->issue(
						'structure',
						'Mandor',
						'секция',
						sprintf(
							'Подсекция %s след абзаци в секция ниво %d — подсекциите са преди текста на родителската',
							$m[1],
							$parent['level']
						),
						$raw,
						$i,
						'critical'
					);
				}

				if ($level >= 2 && empty($seenLevel[$level - 1])) {
					$issues[] = $this->issue(
						'structure',
						'Mandor',
						'секция',
						sprintf(
							'Секция ниво %d (%s) без предшестваща ниво %d — не може да има >> без >',
							$level,
							$m[1],
							$level - 1
						),
						$raw,
						$i,
						'critical'
					);
				}
				if ($prevLevel > 0 && $level > $prevLevel + 1) {
					$issues[] = $this->issue(
						'structure',
						'Mandor',
						'секция',
						'Некоректно ниво на секция: ' . $level . ' след ' . $prevLevel,
						$raw,
						$i,
						'critical'
					);
				}

				$seenLevel[$level] = true;
				for ($L = $level + 1; $L <= 5; $L++) {
					$seenLevel[$L] = false;
				}
				$prevLevel = $level;
				$stack[] = [
					'level' => $level,
					'hasBody' => false,
					'line' => $i,
					'raw' => $raw,
				];

				// Празна секция → слепена със следващия непразен ред (секция или абзац).
				// Няколко „>“ подред са OK; празни в края на файла — OK (не флаграме).
				if ($title === '') {
					$next = null;
					$gap = 0;
					for ($j = $i + 1; $j < $n; $j++) {
						if (trim($lines[$j]) === '') {
							$gap++;
							continue;
						}
						$next = $lines[$j];
						break;
					}
					if ($next !== null && $gap > 0
						&& !preg_match('/^>{1,5}(?:\t|$)/u', rtrim($next))
					) {
						// Празен ред само преди абзац (не преди следваща секция)
						$issues[] = $this->issue(
							'structure',
							'Mandor',
							'секция',
							'Празна секция (' . $m[1] . ') не е слепена със следващия абзац — махни празния ред',
							$raw . "\n…\n" . mb_substr($next, 0, 40),
							$i,
							'critical'
						);
					}
				}
				continue;
			}

			// Body content under the deepest open section
			if (trim($line) === '') {
				continue;
			}
			// Skip pure block open/close chrome? Still “content” for section structure.
			if ($stack) {
				$stack[count($stack) - 1]['hasBody'] = true;
			}
		}

		return $issues;
	}

	/**
	 * Line without leading tab / marker (breaks SFB).
	 * Exception: „номер + табулация + текст“ (1\t… / 12.\t…) — допустимо.
	 */
	private function checkBadLineStarts(array $lines): array {
		$issues = [];
		foreach ($lines as $i => $line) {
			if ($line === '' || $line === "\t") {
				continue;
			}
			if (preg_match('/^[\t|>ACDEFILMPSTNM#@]/u', $line)) {
				continue;
			}
			if (preg_match('/^\[\*+/u', $line)) {
				continue;
			}
			// номер, табулация, текст — ок
			if (preg_match('/^\d+\.?\t\S/u', $line)) {
				continue;
			}
			$hit = mb_substr($line, 0, 40);
			$issues[] = $this->issue(
				'structure',
				'Mandor',
				'начало на ред',
				'Ред без табулатор или маркер в началото (счупва SFB)',
				$hit,
				$i,
				'critical'
			);
		}
		return $issues;
	}

	private function checkShortMarkerInsideWord(string $text, array $lines): array {
		$issues = [];
		if (preg_match_all('/(\p{L})_(?!\s)(\p{L})/u', $text, $mm, PREG_OFFSET_CAPTURE)) {
			foreach ($mm[0] as $hit) {
				$snippet = $hit[0];
				$ctx = $this->contextAroundByte($text, (int) $hit[1], $snippet, 20);
				$issues[] = $this->issue(
					'modifier',
					'проверка',
					'_ в дума',
					'Слепено _ вътре в дума (wo_r_d) — чупи акцента',
					$ctx !== '' ? $ctx : $snippet,
					$this->findLineContaining($lines, $snippet),
					'critical'
				);
			}
		}
		if (preg_match_all('/(\p{L})__(?!\s)(\p{L})/u', $text, $mm, PREG_OFFSET_CAPTURE)) {
			foreach ($mm[0] as $hit) {
				$snippet = $hit[0];
				$ctx = $this->contextAroundByte($text, (int) $hit[1], $snippet, 20);
				$issues[] = $this->issue(
					'modifier',
					'проверка',
					'__ в дума',
					'Слепено __ вътре в дума — чупи силния акцент',
					$ctx !== '' ? $ctx : $snippet,
					$this->findLineContaining($lines, $snippet),
					'critical'
				);
			}
		}
		return $issues;
	}

	/**
	 * TOCChecker-style: section level jumps, numbered chapter sequence,
	 * optional external TOC titles from meta['tocTitles'].
	 */
	private function checkTocStructure(array $lines, array $meta): array {
		$issues = [];
		$sections = [];
		foreach ($lines as $i => $line) {
			if (!preg_match('/^(>{1,5})\t(.*)$/u', $line, $m)) {
				continue;
			}
			$level = strlen($m[1]);
			$title = trim($m[2]);
			$sections[] = [
				'level' => $level,
				'title' => $title,
				'line' => $i,
				'raw' => rtrim($line),
			];
		}

		// Level jumps / >> without > → checkSectionHierarchyAndGlue (critical)

		// Numbered titles per level: „Глава N“, „Част N“, bare „N.“
		$byLevel = [];
		foreach ($sections as $sec) {
			$byLevel[$sec['level']][] = $sec;
		}
		foreach ($byLevel as $level => $list) {
			$expect = null;
			foreach ($list as $sec) {
				$num = $this->extractSectionNumber($sec['title']);
				if ($num === null) {
					continue;
				}
				if ($expect === null) {
					$expect = $num + 1;
					continue;
				}
				if ($num !== $expect) {
					$issues[] = $this->issue(
						'toc',
						'TOC',
						'номер',
						"Некоректен номер; очаква се: $expect (намерено: {$sec['title']})",
						$sec['raw'],
						$sec['line']
					);
				}
				$expect = $num + 1;
			}
		}

		// External TOC titles (if user/meta provided a contents list)
		$tocTitles = $meta['tocTitles'] ?? [];
		if (is_array($tocTitles) && $tocTitles) {
			$normBody = [];
			foreach ($sections as $sec) {
				if ($sec['title'] !== '') {
					$normBody[$this->normalizeTocTitle($sec['title'])] = $sec;
				}
			}
			foreach ($tocTitles as $tocTitle) {
				$t = trim((string) $tocTitle);
				if ($t === '') {
					continue;
				}
				$key = $this->normalizeTocTitle($t);
				if (!isset($normBody[$key])) {
					$issues[] = $this->issue(
						'toc',
						'TOC',
						'заглавие',
						'Неидентифицирано заглавие от съдържанието: ' . $t,
						$t,
						null
					);
				}
			}
		}

		return $issues;
	}

	private function extractSectionNumber(string $title): ?int {
		$title = trim($title);
		if ($title === '') {
			return null;
		}
		if (preg_match('/^(?:Глава|Част|Книга|Том)\s+(\d+)\b/ui', $title, $m)) {
			return (int) $m[1];
		}
		if (preg_match('/^(\d+)\.\s*$/u', $title, $m)) {
			return (int) $m[1];
		}
		if (preg_match('/^(\d+)\.\s+\S/u', $title, $m)) {
			return (int) $m[1];
		}
		return null;
	}

	private function normalizeTocTitle(string $t): string {
		$t = mb_strtolower(trim($t), 'UTF-8');
		$t = preg_replace('/\s+/u', ' ', $t) ?? $t;
		return $t;
	}

	/**
	 * Port of SfbMaster.hiliteChunks / MarkFishyPlaces (high-signal patterns).
	 */
	private function checkFishyPlaces(string $text, array $lines): array {
		$issues = [];
		$patterns = [
			// Em dash spacing: _ / {e} after (or before) the dash is a marker, not an error.
			// Real noise is —дума / дума— ; speech italic place is separate below.
			['/—(?![ \n_]|\{)/u', 'тире', 'Дълго тире без интервал отзад'],
			['/[^ \t>_\}]—/u', 'тире', 'Дълго тире без интервал отпред'],
			// Mandor MarkFishyPlaces: sentence lowercase first (high signal; don’t lose under cap)
			['/[.!?][ \x{00A0}]+[а-я]/u', 'изречение', 'Изречение с малка буква'],
			['/[.!?][ \x{00A0}]*[—–-][ \x{00A0}]*[а-я]/u', 'изречение', 'Изречение/реч с малка буква след точка'],
			['/[!?]…[ \x{00A0}]+[а-я]/u', 'изречение', 'Изречение с малка буква'],
			['/…[!?][ \x{00A0}]+[а-я]/u', 'изречение', 'Изречение с малка буква'],
			['/\?[ \x{00A0}]+[а-я]/u', 'изречение', 'Въпрос + малка буква'],
			['/\. — [а-я]/u', 'реч', 'Точка преди пряка реч с малка'],
			['/\t_?— [а-я]/u', 'реч', 'Пряка реч с малка буква'],
			['/\t— _?[а-я]/u', 'реч', 'Пряка реч с малка буква'],
			// —дума or —_Дума (no space); —_ / —__ alone is fine (closing marker)
			['/\t—(?=\p{L})/u', 'реч', 'Пряка реч без интервал след тирето'],
			['/\t—_{1,2}(?=\p{L})/u', 'реч', 'Пряка реч: —_Дума → — _Дума_'],
			// _ — Грешно  vs  — _Правилно_
			['/\t_{1,2}\s*[—–-]/u', 'реч', 'Наклонен преди тирето (трябва — _…_)'],
			['/, — [А-Я]/u', 'реч', 'Запетая преди пряка реч с главна'],
			['/ {2,}/u', 'интервали', 'Няколко поредни празни знака'],
			['/[^\n|>ACEDFILPSTNM#@]\t/u', 'таб', 'Табулатор не в началото'],
			['/ \n/u', 'интервал', 'Празен знак в края на реда'],
			['/…\./u', 'многоточие', 'Точка след многоточие'],
			['/\.\./u', 'точки', 'Две точки (слято)'],
			['/\. \./u', 'точки', 'Две точки (разделени)'],
			['/[^—] …/u', 'многоточие', 'Интервал пред многоточие'],
			['/…[а-яА-Я]/u', 'многоточие', 'Буква след многоточие'],
			['/[«„(]_? /u', 'кавички', 'Интервал след отварящ знак'],
			['/ _?[.,!?;:»“)]/u', 'интервал', 'Интервал преди затварящ/препинателен знак'],
			['/,_/u', 'маркер', 'Невалиден маркер след запетая'],
			['/[!?][^ \x02»“)…_\n]/u', 'препинателен', 'Препинателен знак без разделител'],
			['/[a-zA-Z1245789][а-яА-Я]/u', 'смес', 'Смесена латиница/цифра и кирилица'],
			['/[а-яА-Я][a-zA-Z1245789]/u', 'смес', 'Смесена кирилица и латиница/цифра'],
			['/[а-я][А-Я]/u', 'регистър', 'Смесен регистър — малка-голяма'],
			['/-_? | _?-/u', 'дефис', 'Интервал около късо тире'],
			["/['’] | ['’]/u", 'апостроф', 'Интервал около апостроф'],
			['/[-—–] ?[-—–]/u', 'тирета', 'Две тирета'],
			['/[а-яА-Яa-zA-Z]-[а-яА-Яa-zA-Z]+-[а-яА-Яa-zA-Z]/u', 'тирета', 'Две тирета в дума'],
			['/[ьЬ][^оО ,\.…!?]/u', 'ер', '„ер малък“ без „о“ отзад'],
			['/\s_{1,2}\s/u', 'маркер', 'Интервали около маркер _ / __'],
			// Mid-word glued _ / __ → critical via checkShortMarkerInsideWord
			['/\s\{\/?e\}\s/u', 'маркер', 'Интервали около {e}'],
			['/\s\{\/?s\}\s/u', 'маркер', 'Интервали около {s}'],
			['/\{e\}[^{]+?\{\/e\}[^_\n]*_/u', 'маркер', 'Смесен {e}…{/e} и опашна _'],
			['/_[^_\n]*\{e\}/u', 'маркер', 'Смесен _ и {e}'],
			['/[^\t( _„][«„]/u', 'кавички', 'Лошо начало на кавички'],
			['/[»“][а-яА-Я]/u', 'кавички', 'Лош край на кавички'],
			['/[\x{05F4}\x{201D}\x{2033}\x{2032}\x{201A}\x{2018}\x{2015}]/u', 'кавички', 'Некоректни кавички/апостроф'],
		];

		$skipUnmark = [
			'/г-н/u', '/г-жа/u', '/д-р/u', '/!\?/u', '/!!/u', '/\?!/u',
		];

		$maxTypo = self::MAX_PER_KIND['typography'] ?? 500;
		$typoN = 0;
		foreach ($patterns as $p) {
			if ($typoN >= $maxTypo) {
				break;
			}
			list($re, $label, $msg) = $p;
			if (!@preg_match_all($re, $text, $mm, PREG_OFFSET_CAPTURE)) {
				continue;
			}
			foreach ($mm[0] as $hit) {
				if ($typoN >= $maxTypo) {
					break 2;
				}
				$snip = $hit[0];
				$byteOff = isset($hit[1]) ? (int) $hit[1] : -1;
				if ($snip === '' || $snip === "\n") {
					continue;
				}
				$ok = false;
				foreach ($skipUnmark as $su) {
					if (preg_match($su, $snip)) {
						$ok = true;
						break;
					}
				}
				if ($ok) {
					continue;
				}
				if ($label === 'начало') {
					continue;
				}
				// Exact snip as hit (UI highlights it); line from byte offset — not O(lines) scan
				$lineIdx = $this->lineIndexFromByte($byteOff);
				$iss = $this->issue(
					'typography',
					'Mandor',
					$label,
					$msg,
					$snip,
					$lineIdx
				);
				// Slightly wider mark so a lone "—" / "," is still visible in context
				$iss['mark'] = $this->contextAroundByte($text, $byteOff, $snip, 6);
				$issues[] = $iss;
				$typoN++;
			}
		}

		// Paragraph starting with lowercase (outside poems/info — approximate: skip italic-ish by skipping inside P>/D>/I>)
		$inSkip = 0;
		foreach ($lines as $i => $line) {
			$trim = trim($line);
			if (preg_match('/^([PDI])>$/u', $trim)) {
				$inSkip++;
				continue;
			}
			if (preg_match('/^([PDI])\$$/u', $trim) && $inSkip > 0) {
				$inSkip--;
				continue;
			}
			if ($inSkip > 0) {
				continue;
			}
			if (preg_match('/^\t[а-я]/u', $line)) {
				$issues[] = $this->issue(
					'typography',
					'Mandor',
					'малка буква',
					'Параграф с малка буква',
					mb_substr($line, 0, 60),
					$i
				);
			}
			if (preg_match('/^\t\d+$/u', $line)) {
				$issues[] = $this->issue(
					'typography',
					'Mandor',
					'само число',
					'Ред, съдържащ само числа',
					trim($line),
					$i
				);
			}
		}

		return $issues;
	}

	/**
	 * Body paragraph / line that does not end with . ? ! or … (after peeling
	 * trailing _ / {/e} / quotes). Not always wrong (e.g. attribution), but must surface.
	 * Skips titles, notes, poems/preformatted interiors.
	 */
	private function checkParagraphEndPunctuation(array $lines): array {
		$issues = [];
		$skipDepth = 0; // P>/F>/T>
		$n = 0;
		$max = 150;
		foreach ($lines as $i => $line) {
			$trim = trim($line);
			if (preg_match('/^([PFT])>$/u', $trim)) {
				$skipDepth++;
				continue;
			}
			if (preg_match('/^([PFT])\$$/u', $trim) && $skipDepth > 0) {
				$skipDepth--;
				continue;
			}
			if ($skipDepth > 0) {
				continue;
			}
			if ($trim === '' || $trim === '* * *' || $trim === '***') {
				continue;
			}
			// Structural / title / block chrome — not prose paragraphs
			if (preg_match('/^(>{1,5}|[|#@N]|@@|F)(\t|$)/u', $trim)) {
				continue;
			}
			if (preg_match('/^[ACDEFINPRSTM][>$]/u', $trim)) {
				continue;
			}
			if (preg_match('/^[ACDEFINPRSTM]>\t/u', $trim)) {
				continue;
			}
			if (preg_match('/^\[\*+/u', $trim) || preg_match('/^\{img:/u', $trim)) {
				continue;
			}
			if (preg_match('/^I>/u', $trim) || preg_match('/^I\$/u', $trim)) {
				continue;
			}

			$content = preg_replace('/^\t+/u', '', $line) ?? $line;
			$content = rtrim($content);
			if ($content === '') {
				continue;
			}

			$core = $content;
			$guard = 0;
			while ($guard++ < 8) {
				$next = preg_replace(
					'/(?:_{1,2}|\{\/[a-zA-Z]+\}|[»“”"\'\)\]]|[`´\x{0300}\x{0301}])+$/u',
					'',
					$core
				);
				$next = rtrim($next ?? $core);
				if ($next === $core) {
					break;
				}
				$core = $next;
			}
			if ($core === '' || !preg_match('/\p{L}|\p{N}/u', $core)) {
				continue;
			}
			// Terminal . ? ! … or ...
			if (preg_match('/[.!?…]$/u', $core) || preg_match('/\.\.\.$/u', $core)) {
				continue;
			}

			$hit = mb_strlen($content) > 70 ? ('…' . mb_substr($content, -70)) : $content;
			$issues[] = $this->issue(
				'paragraph',
				'Mandor',
				'абзац',
				'Край на абзац без . ? ! или …',
				$hit,
				$i
			);
			if (++$n >= $max) {
				break;
			}
		}
		return $issues;
	}

	/**
	 * Macro FindOneEmptyRow: exactly one blank between two body paragraphs
	 * (candidate for plot “два празни”). Show line before + after so it’s clear.
	 */
	private function checkSingleBlankLines(array $lines): array {
		$issues = [];
		$n = count($lines);
		$max = 80;
		$found = 0;
		$i = 0;
		while ($i < $n) {
			if (trim($lines[$i]) !== '') {
				$i++;
				continue;
			}
			// count run of blanks
			$start = $i;
			while ($i < $n && trim($lines[$i]) === '') {
				$i++;
			}
			$blankCount = $i - $start;
			if ($blankCount !== 1 || $start === 0 || $i >= $n) {
				continue;
			}
			$prev = $lines[$start - 1];
			$next = $lines[$i];
			if (!$this->isBodyProseLine($prev) || !$this->isBodyProseLine($next)) {
				continue;
			}
			// skip if inside open P>/F> (verse gaps are intentional singles)
			if ($this->lineInsidePoemOrPre($lines, $start)) {
				continue;
			}
			$prevShow = $this->shortLineForBlankCtx($prev);
			$nextShow = $this->shortLineForBlankCtx($next);
			$hit = $prevShow . "\n‹празен ред›\n" . $nextShow;
			$issues[] = $this->issue(
				'blank',
				'Mandor',
				'единичен празен',
				'Единичен празен ред между абзаци (макрос FindOneEmptyRow — често → два за сюжет)',
				$hit,
				$start
			);
			if (++$found >= $max) {
				break;
			}
		}
		return $issues;
	}

	private function isBodyProseLine(string $line): bool {
		$trim = trim($line);
		if ($trim === '' || $trim === '* * *' || $trim === '***') {
			return false;
		}
		if (preg_match('/^(>{1,5}|[|#@N]|@@|F)(\t|$)/u', $trim)) {
			return false;
		}
		if (preg_match('/^[ACDEFINPRSTM][>$]/u', $trim)) {
			return false;
		}
		if (preg_match('/^[ACDEFINPRSTM]>\t/u', $trim)) {
			return false;
		}
		if (preg_match('/^\[\*+/u', $trim) || preg_match('/^\{img:/u', $trim)) {
			return false;
		}
		return true;
	}

	private function lineInsidePoemOrPre(array $lines, int $at): bool {
		$depth = 0;
		for ($j = 0; $j < $at; $j++) {
			$t = trim($lines[$j]);
			if (preg_match('/^([PF])>$/u', $t)) {
				$depth++;
			} elseif (preg_match('/^([PF])\$$/u', $t) && $depth > 0) {
				$depth--;
			}
		}
		return $depth > 0;
	}

	private function shortLineForBlankCtx(string $line): string {
		$t = preg_replace('/^\t+/u', '', $line) ?? $line;
		$t = trim(preg_replace('/\s+/u', ' ', $t) ?? $t);
		if (mb_strlen($t) > 72) {
			$t = mb_substr($t, 0, 69) . '…';
		}
		return $t !== '' ? $t : '·';
	}

	private function checkBadWords(string $text, array $lines, $extra): array {
		$words = self::DEFAULT_BAD_WORDS;
		if (is_array($extra) && $extra) {
			foreach ($extra as $w) {
				$w = trim((string) $w);
				if ($w !== '') {
					$words[] = $w;
				}
			}
		}
		$issues = [];
		foreach ($words as $word) {
			$re = '/[ (](' . $word . ')(?=[\s,.:;!?])/u';
			if (!@preg_match_all($re, $text, $mm, PREG_SET_ORDER)) {
				continue;
			}
			foreach ($mm as $hit) {
				$issues[] = $this->issue(
					'word',
					'Mandor',
					'дума',
					'Съмнителна/често грешна дума: ' . $hit[1],
					$hit[1],
					$this->findLineContaining($lines, $hit[1])
				);
			}
		}
		// „един|една|едно единствен“
		if (preg_match_all('/[ (]((?:един|една|едно) единствен\w*)(?=[\s,.:;!?])/u', $text, $mm, PREG_SET_ORDER)) {
			foreach ($mm as $hit) {
				$issues[] = $this->issue(
					'word',
					'Mandor',
					'дума',
					'Съмнителна фраза: ' . $hit[1],
					$hit[1],
					$this->findLineContaining($lines, $hit[1])
				);
			}
		}
		return $issues;
	}

	/**
	 * Quote balance (Mandor / common SFB proofing): „…“ and «…» counts,
	 * leftover ASCII ", and obvious bad neighbours.
	 */
	private function checkQuotes(string $text, array $lines): array {
		$issues = [];
		$openBg = preg_match_all('/„/u', $text);
		$closeBg = preg_match_all('/“/u', $text);
		$openFr = preg_match_all('/«/u', $text);
		$closeFr = preg_match_all('/»/u', $text);
		$straight = preg_match_all('/"/u', $text);
		$englishClose = preg_match_all('/”/u', $text);

		if ($openBg !== $closeBg) {
			$delta = $openBg - $closeBg;
			$hint = $delta > 0
				? ('липсват ' . $delta . ' затварящи “')
				: ('има ' . abs($delta) . ' излишни затварящи “');
			$located = $this->locateUnbalancedQuotes($lines, '„', '“', 'български');
			if ($located) {
				$issues = array_merge($issues, $located);
			} else {
				$issues[] = $this->issue(
					'quote',
					'кавички',
					'„“',
					"Неравен брой български кавички: отварящи „ = $openBg, затварящи “ = $closeBg ($hint)",
					'„…“',
					$this->findLineContaining($lines, '„') ?? $this->findLineContaining($lines, '“'),
					'critical'
				);
			}
		}
		if ($openFr !== $closeFr) {
			$delta = $openFr - $closeFr;
			$hint = $delta > 0
				? ('липсват ' . $delta . ' затварящи »')
				: ('има ' . abs($delta) . ' излишни затварящи »');
			$located = $this->locateUnbalancedQuotes($lines, '«', '»', 'френски');
			if ($located) {
				$issues = array_merge($issues, $located);
			} else {
				$issues[] = $this->issue(
					'quote',
					'кавички',
					'«»',
					"Неравен брой френски кавички: « = $openFr, » = $closeFr ($hint)",
					'«…»',
					$this->findLineContaining($lines, '«') ?? $this->findLineContaining($lines, '»'),
					'critical'
				);
			}
		}
		if ($straight > 0) {
			$issues[] = $this->issue(
				'quote',
				'кавички',
				'"',
				"Остават $straight клавиатурни кавички \" — ползвай Замяна → Кавички",
				'"',
				$this->findLineContaining($lines, '"')
			);
			// Also list a few concrete spots
			if (preg_match_all('/.{0,20}".{0,20}/u', $text, $mm)) {
				$seen = 0;
				foreach ($mm[0] as $hit) {
					$issues[] = $this->issue(
						'quote',
						'кавички',
						'"',
						'Клавиатурна кавичка "',
						mb_substr(trim($hit), 0, 60),
						$this->findLineContaining($lines, '"')
					);
					if (++$seen >= 15) {
						break;
					}
				}
			}
		}
		if ($englishClose > 0) {
			$issues[] = $this->issue(
				'quote',
				'кавички',
				'”',
				"Има $englishClose английски затварящи ” — в SFB се ползва “",
				'”',
				$this->findLineContaining($lines, '”')
			);
		}

		// Local bad neighbours (same as Mandor chunks)
		if (preg_match_all('/[^\t( _„][«„]/u', $text, $mm, PREG_OFFSET_CAPTURE)) {
			foreach (array_slice($mm[0], 0, 40) as $hit) {
				$issues[] = $this->issue(
					'quote',
					'кавички',
					'начало',
					'Лошо начало на кавички',
					$hit[0],
					$this->findLineContaining($lines, $hit[0])
				);
			}
		}
		if (preg_match_all('/[»“][а-яА-Я]/u', $text, $mm, PREG_OFFSET_CAPTURE)) {
			foreach (array_slice($mm[0], 0, 40) as $hit) {
				$issues[] = $this->issue(
					'quote',
					'кавички',
					'край',
					'Лош край на кавички (буква залепена)',
					$hit[0],
					$this->findLineContaining($lines, $hit[0])
				);
			}
		}

		return $issues;
	}

	private function checkLatinAndDigits(string $text, array $lines): array {
		$issues = [];
		$maxLatin = self::MAX_PER_KIND['latin'] ?? 60;
		$maxDigit = self::MAX_PER_KIND['digit'] ?? 40;
		$nLatin = 0;
		$nDigit = 0;
		// One report per (line, word) — same footnote with soda/OCR used to flood the list
		$seenLatin = [];
		$seenDigit = [];
		// Latin letters outside tags / block markers
		if (preg_match_all('/(?<![{:\/.])([a-zA-Z]+)(?![>$\t}])/u', $text, $mm, PREG_OFFSET_CAPTURE)) {
			foreach ($mm[1] as $hit) {
				if ($nLatin >= $maxLatin) {
					break;
				}
				$w = $hit[0];
				$byteOff = isset($hit[1]) ? (int) $hit[1] : -1;
				if (preg_match('/^(img|e|s|del|sup|sub|pre|m)$/u', $w)) {
					continue;
				}
				$lineIdx = $this->lineIndexFromByte($byteOff);
				$key = ($lineIdx === null ? 'x' : (string) $lineIdx) . "\0" . strtolower($w);
				if (isset($seenLatin[$key])) {
					continue;
				}
				$seenLatin[$key] = true;
				$iss = $this->issue(
					'latin',
					'Mandor',
					'латиница',
					'Латински букви (OCR/смес?): ' . $w,
					$w,
					$lineIdx
				);
				$iss['mark'] = $this->contextAroundByte($text, $byteOff, $w, 8);
				$issues[] = $iss;
				$nLatin++;
			}
		}
		// Problem digits 0,3,6 (OCR lookalikes) — skip pure multi-digit numbers somewhat
		if (preg_match_all('/(?<![\d.,–-])([036]+)(?![\d.,–-])/u', $text, $mm, PREG_OFFSET_CAPTURE)) {
			foreach ($mm[1] as $hit) {
				if ($nDigit >= $maxDigit) {
					break;
				}
				$d = $hit[0];
				$byteOff = isset($hit[1]) ? (int) $hit[1] : -1;
				$lineIdx = $this->lineIndexFromByte($byteOff);
				$key = ($lineIdx === null ? 'x' : (string) $lineIdx) . "\0" . $d;
				if (isset($seenDigit[$key])) {
					continue;
				}
				$seenDigit[$key] = true;
				$iss = $this->issue(
					'digit',
					'Mandor',
					'цифра',
					'Съмнителна цифра 0/3/6 (прилича на О/З/б): ' . $d,
					$d,
					$lineIdx
				);
				$iss['mark'] = $this->contextAroundByte($text, $byteOff, $d, 6);
				$issues[] = $iss;
				$nDigit++;
			}
		}
		return $issues;
	}

	private function checkFootnotes(array $lines): array {
		$issues = [];
		$refs = [];
		$notes = [];
		$inNote = false;
		$noteMarker = '';
		$noteStartLine = 0;
		$noteBuf = '';

		foreach ($lines as $i => $line) {
			$content = preg_replace('/^\t+/', '', $line) ?? $line;

			if ($inNote) {
				$noteBuf .= "\n" . $content;
				if ($this->noteLineEnds($content)) {
					$notes[] = [
						'marker' => $noteMarker,
						'line' => $noteStartLine,
						'text' => $this->noteBodyText($noteBuf, $noteMarker),
					];
					$inNote = false;
					$noteBuf = '';
				}
				continue;
			}

			if (preg_match('/^\[(\*+)(\d*)(?:\s|(?=\]))/u', $content, $m)) {
				$noteMarker = $m[1] . $m[2];
				$noteStartLine = $i;
				$noteBuf = $content;
				if ($this->noteLineEnds($content)) {
					$notes[] = [
						'marker' => $noteMarker,
						'line' => $noteStartLine,
						'text' => $this->noteBodyText($noteBuf, $noteMarker),
					];
					$noteBuf = '';
				} else {
					$inNote = true;
				}
				continue;
			}

			if (preg_match_all('/(?<=[^\s\\\\(])(\*+)(\d*)/u', $content, $mm, PREG_SET_ORDER)) {
				foreach ($mm as $hit) {
					$refs[] = [
						'marker' => $hit[1] . $hit[2],
						'line' => $i,
						'snippet' => $hit[0],
					];
				}
			}

			if (preg_match_all('/\[(\d+)\]/u', $content, $wm, PREG_SET_ORDER)) {
				foreach ($wm as $hit) {
					$issues[] = $this->issue(
						'footnote',
						'бележки',
						'Word [*]',
						'Остатък от Word бележка ' . $hit[0] . ' — трябва * в текста и [* …] (литерална звезда: \\*)',
						$hit[0],
						$i
					);
				}
			}
		}

		if ($inNote) {
			$issues[] = $this->issue(
				'footnote',
				'бележки',
				'[*',
				'Незатворена бележка под линия (липсва ] в края)',
				mb_substr($noteBuf, 0, 60),
				$noteStartLine
			);
		}

		foreach ($notes as $note) {
			if (trim($note['text']) === '') {
				$issues[] = $this->issue(
					'footnote',
					'бележки',
					'празна',
					'Празна бележка под линия [' . $note['marker'] . ' …]',
					'[' . $note['marker'] . ']',
					$note['line']
				);
			}
		}

		$waiting = [];
		foreach ($refs as $ri => $ref) {
			$waiting[$ri] = $ref['marker'];
		}

		$usedRefs = [];
		$usedNotes = [];
		foreach ($notes as $ni => $note) {
			$matched = false;
			foreach ($waiting as $ri => $marker) {
				if ($marker === $note['marker']) {
					$usedRefs[$ri] = true;
					$usedNotes[$ni] = true;
					unset($waiting[$ri]);
					$matched = true;
					break;
				}
			}
			if (!$matched) {
				if ($ni === 0 && !$refs) {
					$usedNotes[$ni] = true;
					continue;
				}
				if ($ni === 0 && $this->looksLikeTitleNote($lines, $note['line'])) {
					$usedNotes[$ni] = true;
					continue;
				}
			}
		}

		foreach ($refs as $ri => $ref) {
			if (!empty($usedRefs[$ri])) {
				continue;
			}
			$issues[] = $this->issue(
				'footnote',
				'бележки',
				'*',
				'Знак за бележка ' . $ref['snippet'] . ' без [' . $ref['marker'] . ' …]'
					. ' (литерална звезда: \\*)',
				$ref['snippet'],
				$ref['line']
			);
		}

		foreach ($notes as $ni => $note) {
			if (!empty($usedNotes[$ni])) {
				continue;
			}
			$issues[] = $this->issue(
				'footnote',
				'бележки',
				'[*',
				'Текст на бележка [' . $note['marker'] . ' …] без знак ' . $note['marker'] . ' в текста',
				'[' . $note['marker'] . ' …]',
				$note['line']
			);
		}

		return $issues;
	}

	private function noteLineEnds(string $content): bool {
		return substr(rtrim($content), -1) === ']';
	}

	private function noteBodyText(string $raw, string $marker): string {
		$t = preg_replace('/^\[' . preg_quote($marker, '/') . '\s*/u', '', ltrim($raw), 1) ?? $raw;
		$t = preg_replace('/\]\s*$/u', '', $t) ?? $t;
		return trim($t);
	}

	private function looksLikeTitleNote(array $lines, int $noteLine): bool {
		for ($i = $noteLine - 1; $i >= 0; $i--) {
			$t = trim($lines[$i]);
			if ($t === '') {
				continue;
			}
			if (preg_match('/^\|\t/', $lines[$i]) || (isset($t[0]) && $t[0] === '|')) {
				return true;
			}
			return false;
		}
		return $noteLine === 0;
	}

	private function checkMissingImages(string $text, array $imageFiles): array {
		$issues = [];
		$have = array_fill_keys($imageFiles, true);
		if (preg_match_all('/\{img:([^}]+)\}/', $text, $mm)) {
			foreach ($mm[1] as $name) {
				$name = trim($name);
				if ($name !== '' && !isset($have[$name])) {
					$issues[] = $this->issue(
						'image',
						'структура',
						'картинка',
						'Картинка без файл: ' . $name,
						'{img:' . $name . '}',
						null
					);
				}
			}
		}
		return $issues;
	}

	private function checkInfoBlockPosition(array $lines): array {
		$issues = [];
		$infoStart = null;
		$infoEnd = null;
		foreach ($lines as $i => $line) {
			if (trim($line) === 'I>') {
				$infoStart = $i;
			}
			if (trim($line) === 'I$') {
				$infoEnd = $i;
			}
		}
		if ($infoStart !== null && $infoEnd !== null) {
			$after = false;
			for ($j = $infoEnd + 1; $j < count($lines); $j++) {
				if (trim($lines[$j]) !== '') {
					$after = true;
					break;
				}
			}
			if ($after) {
				$issues[] = $this->issue(
					'info',
					'инфо',
					'I$',
					'Големият I>…I$ трябва да е в самия край на файла',
					'I$',
					$infoEnd
				);
			}
		}
		return $issues;
	}

	/** @var array|null */
	private $lastGamebookMap;

	public function getLastGamebookMap(): ?array {
		return $this->lastGamebookMap;
	}

	private function checkGamebookRefs(array $lines): array {
		$issues = [];
		$targets = []; // episode => line
		$refsIn = []; // episode => count
		$refHits = []; // list of [n, line] capped
		$episodesHeaderLine = null;

		foreach ($lines as $i => $line) {
			if (preg_match('/^>\t\s*Епизоди\b/ui', $line)) {
				$episodesHeaderLine = $i;
			}
			if (preg_match('/^>{1,5}\t\s*(\d+)\s*$/u', $line, $m)) {
				$targets[(int) $m[1]] = $i;
			}
		}

		// Без „> Епизоди“ prepareGamebook() в text.js не крие секциите — всичко се вижда
		if ($targets && $episodesHeaderLine === null) {
			$issues[] = $this->issue(
				'gamebook',
				'книга-игра',
				'Епизоди',
				'Липсва „> Епизоди“ преди епизодите — сайтът няма да ги скрие (мелето не почва нормално). Във форматирането: първи епизод → „Епизоди оттук“',
				'> Епизоди',
				null,
				'critical'
			);
		}

		foreach ($lines as $i => $line) {
			// Skip episode heading lines themselves
			if (preg_match('/^>{1,5}\t\s*\d+\s*$/u', $line)) {
				continue;
			}
			if (!preg_match_all('/#(\d+)/u', $line, $mm, PREG_OFFSET_CAPTURE)) {
				continue;
			}
			foreach ($mm[1] as $hit) {
				$n = (int) $hit[0];
				$refsIn[$n] = ($refsIn[$n] ?? 0) + 1;
				if (count($refHits) < 200) {
					$refHits[] = ['n' => $n, 'line' => $i];
				}
				if (!isset($targets[$n])) {
					$issues[] = $this->issue(
						'gamebook',
						'книга-игра',
						'#' . $n,
						"Препратка към липсващ епизод #$n",
						'#' . $n,
						$i,
						'critical'
					);
				}
			}
		}

		// Plain „отиди на 12“ / „на 12“ without # — suggestion (scanned leftovers)
		$sug = 0;
		$covered = []; // line => list of [start, end] already claimed (prefer longer/stronger)
		$sugPatterns = [
			'/(?<!#)\b((?:отиди|мини|върни\s+се|прехвърли(?:\s+се)?|обърни|иди|продължи)(?:\s+(?:на|към))?\s+)(\d{1,4})\b(?!\s*[.,]\d)/ui',
			'/(?<!#)\b((?:епизод|ep(?:isode)?)\s+)(\d{1,4})\b(?!\s*[.,]\d)/ui',
			'/(?<!#)\b((?:на|към)\s+)(\d{1,4})\b(?!\s*[.,]\d)/ui',
		];
		foreach ($lines as $i => $line) {
			if (preg_match('/^>{1,5}\t/u', $line) || preg_match('/^[ACDEFILMPSTNM]/u', ltrim($line))) {
				continue;
			}
			foreach ($sugPatterns as $pi => $re) {
				if (!preg_match_all($re, $line, $mm, PREG_OFFSET_CAPTURE)) {
					continue;
				}
				$count = count($mm[0]);
				for ($mi = 0; $mi < $count; $mi++) {
					$full = $mm[0][$mi][0];
					$off = (int) $mm[0][$mi][1];
					$end = $off + strlen($full);
					$n = (int) $mm[2][$mi][0];
					if ($n < 1 || ($pi === 2 && $n >= 1900 && $n <= 2099)) {
						continue;
					}
					$overlap = false;
					foreach ($covered[$i] ?? [] as $span) {
						if ($off < $span[1] && $end > $span[0]) {
							$overlap = true;
							break;
						}
					}
					if ($overlap) {
						continue;
					}
					$covered[$i][] = [$off, $end];
					$prefix = $mm[1][$mi][0];
					$to = $prefix . '#' . $n;
					$iss = $this->issue(
						'gamebook',
						'книга-игра',
						'#' . $n . ($pi === 2 ? '?' : ''),
						'Предложение: „' . $full . '“ → „' . $to . '“ (сканиран/plain текст)',
						$full,
						$i,
						'warn'
					);
					$iss['replace'] = $to;
					$iss['suggestion'] = true;
					$issues[] = $iss;
					if (++$sug >= 60) {
						break 3;
					}
				}
			}
		}

		$orphans = [];
		foreach ($targets as $ep => $line) {
			if (empty($refsIn[$ep])) {
				$orphans[] = $ep;
				if (count($orphans) <= 40) {
					$iss = $this->issue(
						'gamebook',
						'книга-игра',
						'сирак ' . $ep,
						"Епизод $ep няма входяща препратка # — може да е нарочно (старт/тайна)",
						">>\t" . $ep,
						$line,
						'warn'
					);
					$iss['actionable'] = false;
					$issues[] = $iss;
				}
			}
		}

		ksort($targets);
		$broken = array_values(array_filter(array_keys($refsIn), function ($n) use ($targets) {
			return !isset($targets[$n]);
		}));
		$this->lastGamebookMap = [
			'episodes' => count($targets),
			'refs' => array_sum($refsIn),
			'orphans' => $orphans,
			'orphanCount' => count($orphans),
			'broken' => $broken,
			'refsIn' => $refsIn,
			'episodeLines' => $targets,
			'refSample' => $refHits,
		];

		$iss = $this->issue(
			'gamebook',
			'книга-игра',
			'карта',
			sprintf(
				'Епизоди: %d · препратки #: %d · сираци (без входяща): %d · мъртви #: %d',
				count($targets),
				array_sum($refsIn),
				count($orphans),
				count($broken)
			),
			'карта епизоди',
			null,
			'warn'
		);
		$iss['actionable'] = false;
		$issues[] = $iss;

		return $issues;
	}

	/**
	 * Walk „…“ / «…» with a stack and emit concrete issues for the
	 * unmatched quotes — a global count alone always jumped to the first „.
	 *
	 * @return list<array>
	 */
	private function locateUnbalancedQuotes(array $lines, string $openCh, string $closeCh, string $kindBg): array {
		$stack = []; // list of ['line'=>int,'col'=>int,'hit'=>string]
		$issues = [];
		$maxConcrete = 25;
		$pairLabel = $openCh . $closeCh;

		foreach ($lines as $i => $line) {
			// Linear: preg_split once — mb_substr-per-char was freezing big books
			$chars = preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY);
			if ($chars === false || $chars === []) {
				continue;
			}
			$len = count($chars);
			for ($c = 0; $c < $len; $c++) {
				$ch = $chars[$c];
				if ($ch === $openCh) {
					$from = max(0, $c - 8);
					$hit = implode('', array_slice($chars, $from, 28));
					$stack[] = ['line' => $i, 'col' => $c, 'hit' => $hit !== '' ? $hit : $openCh];
				} elseif ($ch === $closeCh) {
					if ($stack) {
						array_pop($stack);
					} elseif (count($issues) < $maxConcrete) {
						$from = max(0, $c - 8);
						$hit = implode('', array_slice($chars, $from, 28));
						$iss = $this->issue(
							'quote',
							'кавички',
							$pairLabel,
							'Затваряща ' . $closeCh . ' без отваряща ' . $openCh . ' (' . $kindBg . ', ред ' . ($i + 1) . ')',
							$closeCh,
							$i,
							'critical'
						);
						$iss['mark'] = $hit !== '' ? $hit : $closeCh;
						$issues[] = $iss;
					}
				}
			}
		}

		$left = count($stack);
		if ($left > 0) {
			// Prefer the most recent unclosed opens — usually the ones still open at EOF.
			$report = array_slice($stack, -$maxConcrete);
			foreach ($report as $idx => $item) {
				$n = $idx + 1;
				$iss = $this->issue(
					'quote',
					'кавички',
					$pairLabel,
					'Незатворена ' . $openCh . ' (' . $kindBg . ', ред ' . ($item['line'] + 1)
						. ') — липсва ' . $closeCh
						. ($left > 1 ? " · $n/$left" : ''),
					$openCh,
					$item['line'],
					'critical'
				);
				$iss['mark'] = (string) ($item['hit'] !== '' ? $item['hit'] : $openCh);
				$issues[] = $iss;
			}
			if ($left > $maxConcrete) {
				$iss = $this->issue(
					'quote',
					'кавички',
					$pairLabel,
					'Още ' . ($left - $maxConcrete) . ' незатворени ' . $openCh . ' (не са показани)',
					$openCh . '…',
					$report[0]['line'] ?? null,
					'critical'
				);
				$iss['actionable'] = false;
				$issues[] = $iss;
			}
		}

		return $issues;
	}

	/** @return list<int> */
	private function buildLineByteStarts(array $lines): array {
		$starts = [];
		$off = 0;
		foreach ($lines as $line) {
			$starts[] = $off;
			$off += strlen($line) + 1; // + "\n" (text was normalized to \n)
		}
		return $starts;
	}

	private function lineIndexFromByte(int $byteOff): ?int {
		if ($byteOff < 0 || $this->lineByteStarts === null || $this->lineByteStarts === []) {
			return null;
		}
		$starts = $this->lineByteStarts;
		$lo = 0;
		$hi = count($starts) - 1;
		while ($lo <= $hi) {
			$mid = (int) (($lo + $hi) / 2);
			$start = $starts[$mid];
			$next = $mid + 1 < count($starts) ? $starts[$mid + 1] : PHP_INT_MAX;
			if ($byteOff < $start) {
				$hi = $mid - 1;
			} elseif ($byteOff >= $next) {
				$lo = $mid + 1;
			} else {
				return $mid;
			}
		}
		return null;
	}

	private function findLineContaining(array $lines, string $needle): ?int {
		foreach ($lines as $i => $line) {
			if ($needle !== '' && mb_strpos($line, $needle) !== false) {
				return $i;
			}
		}
		return null;
	}

	/**
	 * Tight window around the hit — never dump a whole chapter into the modal.
	 * Old ±1 full-line context blew up on long paragraphs / duplicated SFB.
	 */
	private function enrichSnippet(array $lines, $lineIdx, string $snippet): string {
		if ($lineIdx === null || $lineIdx === '' || !isset($lines[(int) $lineIdx])) {
			if ($snippet !== '') {
				$lineIdx = $this->findLineContaining($lines, $snippet);
			}
		}
		if ($lineIdx === null || !isset($lines[(int) $lineIdx])) {
			return $this->clipAround($snippet, $snippet, 90);
		}
		$line = $lines[(int) $lineIdx];
		$needle = $snippet !== '' ? $snippet : '';
		return $this->clipAround($line, $needle, 90);
	}

	/** ~pad chars before/after needle; ellipsis when clipped. */
	private function clipAround(string $hay, string $needle, int $pad = 90): string {
		$hay = preg_replace("/\r\n?/", "\n", $hay) ?? $hay;
		if ($hay === '') {
			return $needle;
		}
		$max = $pad * 2 + max(8, mb_strlen($needle, 'UTF-8'));
		if ($needle !== '' && ($pos = mb_strpos($hay, $needle, 0, 'UTF-8')) !== false) {
			$start = max(0, $pos - $pad);
			$chunk = mb_substr($hay, $start, $max, 'UTF-8');
			if ($start > 0) {
				$chunk = '…' . $chunk;
			}
			if ($start + $max < mb_strlen($hay, 'UTF-8')) {
				$chunk .= '…';
			}
			return $chunk;
		}
		$one = trim(preg_replace('/\s+/u', ' ', $hay) ?? $hay);
		if (mb_strlen($one, 'UTF-8') > $max) {
			return mb_substr($one, 0, $max - 1, 'UTF-8') . '…';
		}
		return $one !== '' ? $one : $needle;
	}
}
