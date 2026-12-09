<?php namespace App\Service\Sfb;

/**
 * Reads .docx as zip/XML (no Word). Produces paragraphs with runs and raw findings.
 * Spec: SFBPreprocess.bas / SFBExt.bas — headings, inline formats, images, tables, footnotes.
 */
class DocxParser {

	const NS_W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
	const NS_R = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
	const NS_A = 'http://schemas.openxmlformats.org/drawingml/2006/main';
	const NS_REL = 'http://schemas.openxmlformats.org/package/2006/relationships';

	/** @var string */
	private $imagesDir;

	public function parseFile(string $docxPath, string $imagesDir): array {
		$this->imagesDir = $imagesDir;
		if (!is_dir($imagesDir)) {
			@mkdir($imagesDir, 0775, true);
		}
		$zip = new \ZipArchive();
		if ($zip->open($docxPath) !== true) {
			throw new \RuntimeException('Неуспешно отваряне на Word файла (docx).');
		}

		$rels = $this->loadRels($zip, 'word/_rels/document.xml.rels');
		$styles = $this->loadStyles($zip);
		$notes = [
			'footnote' => $this->loadNotes($zip, 'word/footnotes.xml', 'footnote'),
			'endnote' => $this->loadNotes($zip, 'word/endnotes.xml', 'endnote'),
		];
		$documentXml = $zip->getFromName('word/document.xml');
		if ($documentXml === false) {
			$zip->close();
			throw new \RuntimeException('Липсва word/document.xml в файла.');
		}

		$paragraphs = [];
		$findings = [];
		$imageFiles = [];
		$imageCounter = 0;

		$xml = $this->loadXml($documentXml);
		$body = $xml->children(self::NS_W)->body;
		if (!$body) {
			$zip->close();
			throw new \RuntimeException('Празен Word документ.');
		}

		$pid = 0;
		foreach ($body->children(self::NS_W) as $child) {
			$name = $child->getName();
			if ($name === 'p') {
				$para = $this->parseParagraph($child, $styles, $rels, $zip, $notes, $imageCounter, $imageFiles);
				$para['id'] = 'p' . $pid;
				$paragraphs[] = $para;
				foreach ($this->findingsForParagraph($para) as $f) {
					$findings[] = $f;
				}
				$pid++;
			} elseif ($name === 'tbl') {
				$table = $this->parseTable($child, $styles);
				$table['id'] = 'p' . $pid;
				$paragraphs[] = $table;
				$findings[] = [
					'id' => 'f' . count($findings),
					'paraId' => $table['id'],
					'kind' => 'table',
					'label' => 'таблица T',
					'group' => 'Блокови',
					'manual' => false,
					'fragment' => mb_substr($table['plain'] ?? '', 0, 80),
					'toSfb' => $table['sfbPreview'] ?? '',
					'status' => 'pending',
				];
				$pid++;
			}
		}

		$zip->close();

		return [
			'paragraphs' => $paragraphs,
			'findings' => $this->reindexFindings($findings),
			'imageFiles' => $imageFiles,
		];
	}

	private function findingsForParagraph(array $para): array {
		$out = [];
		$id = $para['id'];
		$plain = $para['plain'] ?? '';

		if (!empty($para['headingLevel'])) {
			$level = (int) $para['headingLevel'];
			$marker = str_repeat('>', max(1, min(5, $level)));
			$out[] = [
				'paraId' => $id,
				'kind' => 'heading',
				'label' => 'секция ' . $marker,
				'group' => 'Едноредови',
				'manual' => false,
				'fragment' => $plain,
				'toSfb' => $marker . "\t" . $plain,
				'meta' => ['level' => $level],
				'status' => 'pending',
			];
		} elseif (!empty($para['centered']) && trim($plain) !== '' && !$this->isAsteriskSeparator($plain)) {
			$out[] = [
				'paraId' => $id,
				'kind' => 'centered',
				'label' => 'секция >',
				'group' => 'Едноредови',
				'manual' => false,
				'fragment' => $plain,
				'toSfb' => ">\t" . $this->stripSurroundingStrongMarkers($plain),
				'status' => 'pending',
			];
		}

		if (!empty($para['image'])) {
			$out[] = [
				'paraId' => $id,
				'kind' => 'image',
				'label' => 'картинка {img:…}',
				'group' => 'Още',
				'manual' => false,
				'fragment' => $para['image'],
				'toSfb' => "\t{img:" . $para['image'] . '}',
				'status' => 'pending',
			];
		}

		if (!empty($para['footnoteRefs'])) {
			foreach ($para['footnoteRefs'] as $fn) {
				$isEnd = (($fn['type'] ?? 'footnote') === 'endnote');
				$mark = (string) ($fn['mark'] ?? '*');
				$note = trim((string) ($fn['text'] ?? ''));
				$out[] = [
					'paraId' => $id,
					'kind' => 'footnote',
					'label' => $isEnd ? 'бележка в края' : 'бележка под линия',
					'group' => 'Още',
					'manual' => false,
					'fragment' => mb_substr($note, 0, 120),
					// ConvertFootnotesToSFB: text* / text*1  +  [* …] / [*1 …]
					'toSfb' => '[' . $mark . ($note !== '' ? ' ' . $note : '') . ']',
					'meta' => $fn,
					'status' => 'pending',
				];
			}
		}

		// Word often bolds Heading/Title/Author — in SFB the line marker is enough.
		$skipBoldForStructure = !empty($para['headingLevel']) || !empty($para['centered']);
		foreach ([
			'italic' => ['акцентиране _…_', 'e'],
			'bold' => ['силен акцент __…__', 's'],
			'strike' => ['зачертан текст {del}', 'del'],
			'sup' => ['горен индекс {sup}', 'sup'],
			'sub' => ['долен индекс {sub}', 'sub'],
		] as $flag => $meta) {
			if ($flag === 'bold' && $skipBoldForStructure) {
				continue;
			}
			foreach ($this->mergedInlineSpans($para['runs'] ?? [], $flag) as $span) {
				// Footnote/endnote markers are already a „бележка“ finding — not {sup}
				if ($flag === 'sup' && $this->isFootnoteMarkSpan($para, $span)) {
					continue;
				}
				$insideWord = ($flag === 'italic' || $flag === 'bold')
					&& $this->spanTouchesWord($para['runs'] ?? [], $span['start'], $span['end']);
				$out[] = $this->inlineFinding($id, $span['start'], $flag, $meta[0], $span['text'], $meta[1], $span['end'], $insideWord);
			}
		}
		foreach ($this->mergedInlineSpans($para['runs'] ?? [], 'underline') as $span) {
			$out[] = [
				'paraId' => $id,
				'runIndex' => $span['start'],
				'runIndexEnd' => $span['end'],
				'kind' => 'underline',
				'label' => 'подчертано (ръчно)',
				'group' => 'Още',
				'manual' => true,
				'fragment' => $span['text'],
				'toSfb' => '(ръчно решение — без отделен маркер в docs)',
				'status' => 'pending',
			];
		}

		return $out;
	}

	/** Merge consecutive runs with the same flag (Word often splits phrases). */
	private function mergedInlineSpans(array $runs, string $flag): array {
		$spans = [];
		$n = count($runs);
		$i = 0;
		while ($i < $n) {
			$text = $runs[$i]['text'] ?? '';
			$on = !empty($runs[$i]['flags'][$flag]) && $text !== '';
			if (!$on) {
				$i++;
				continue;
			}
			$start = $i;
			$buf = $text;
			$j = $i + 1;
			while ($j < $n && !empty($runs[$j]['flags'][$flag])) {
				$buf .= $runs[$j]['text'] ?? '';
				$j++;
			}
			$spans[] = ['start' => $start, 'end' => $j - 1, 'text' => $buf];
			$i = $j;
		}
		return $spans;
	}

	/**
	 * Superscript that belongs to a Word footnote mark — not a real {sup}.
	 * ConvertFootnotesToSFB runs before ConvertInlineFormatToSFB (superscript).
	 */
	private function isFootnoteMarkSpan(array $para, array $span): bool {
		$runs = $para['runs'] ?? [];
		$start = (int) $span['start'];
		$end = (int) $span['end'];
		for ($i = $start; $i <= $end; $i++) {
			if (!empty($runs[$i]['isNoteMark'])) {
				return true;
			}
		}
		$t = trim((string) ($span['text'] ?? ''));
		if ($t === '') {
			return false;
		}
		if (preg_match('/^\[\d+\]$/u', $t) || preg_match('/^\[\*{0,1}\d*\]$/u', $t)) {
			return true;
		}
		if (empty($para['footnoteRefs'])) {
			return false;
		}
		// Leftover footnote number glyph
		if (preg_match('/^[\d\x{00B2}\x{00B3}\x{2070}-\x{2079}]+$/u', $t)) {
			return true;
		}
		// Punctuation-only next to a note mark (?, !, …)
		if (preg_match('/^[\p{P}\p{S}]+$/u', $t)) {
			return $this->spanTouchesNoteMark($runs, $start, $end);
		}
		// Short neighbor of the note mark (Word sometimes superscripts "Be" beside ²⁶)
		if (mb_strlen($t, 'UTF-8') <= 6 && $this->spanTouchesNoteMark($runs, $start, $end)) {
			return true;
		}
		return false;
	}

	private function spanTouchesNoteMark(array $runs, int $start, int $end): bool {
		$n = count($runs);
		for ($i = max(0, $start - 1); $i <= min($n - 1, $end + 1); $i++) {
			if (!empty($runs[$i]['isNoteMark'])) {
				return true;
			}
		}
		return false;
	}

	private function inlineFinding(
		string $paraId,
		int $runIndex,
		string $kind,
		string $label,
		string $text,
		string $code,
		?int $runIndexEnd = null,
		bool $insideWord = false
	): array {
		$preview = $this->previewInlineMarker($text, $code, $insideWord);
		return [
			'paraId' => $paraId,
			'runIndex' => $runIndex,
			'runIndexEnd' => $runIndexEnd !== null ? $runIndexEnd : $runIndex,
			'kind' => $kind,
			'label' => $label,
			'group' => 'В ред',
			'manual' => false,
			'fragment' => $text,
			'toSfb' => $preview,
			'meta' => ['code' => $code, 'insideWord' => $insideWord],
			'status' => 'pending',
		];
	}

	/** True when letters/digits sit immediately before/after the span (mid-word accent). */
	public function spanTouchesWord(array $runs, int $start, int $end): bool {
		$before = '';
		$after = '';
		$n = count($runs);
		for ($i = 0; $i < $start && $i < $n; $i++) {
			$before .= (string) ($runs[$i]['text'] ?? '');
		}
		for ($i = $end + 1; $i < $n; $i++) {
			$after .= (string) ($runs[$i]['text'] ?? '');
		}
		if ($before !== '' && preg_match('/[\p{L}\p{N}]$/u', $before)) {
			return true;
		}
		if ($after !== '' && preg_match('/^[\p{L}\p{N}]/u', $after)) {
			return true;
		}
		return false;
	}

	/**
	 * Accents: ONLY short _…_ (italic) / __…__ (bold). Never {e}/{s}.
	 * Mid-word / glue mess → left for the checker. Both → __…__.
	 */
	public function previewInlineMarker(string $text, string $code, bool $insideWord = false): string {
		$text = trim($text);
		// Speech/em dash belongs outside the marker: — _Word_ —  not  _Word_—
		$text = preg_replace('/^[-\x{2013}\x{2014}]+\s*/u', '', $text);
		$text = preg_replace('/\s*[-\x{2013}\x{2014}]+\s*$/u', '', $text);
		$text = trim($text);
		if ($text === '') {
			return '';
		}
		if ($code === 'e' || $code === 's') {
			return $this->emphasisSfb($text, $code === 'e', $code === 's');
		}
		return '{' . $code . '}' . $text . '{/' . $code . '}';
	}

	/** Italic → _…_ ; bold or bold+italic → __…__. Never long {e}/{s}. */
	public function emphasisSfb(string $text, bool $italic, bool $bold): string {
		$text = trim($text);
		if ($text === '') {
			return '';
		}
		$text = $this->unwrapEmphasis($text);
		if ($bold) {
			return '__' . $text . '__';
		}
		if ($italic) {
			return '_' . $text . '_';
		}
		return $text;
	}

	/** Strip outer _ / __ / {e} / {s} wrappers (repeat for light nesting). */
	public function unwrapEmphasis(string $text): string {
		$t = trim($text);
		for ($n = 0; $n < 4; $n++) {
			$prev = $t;
			if (preg_match('/^\{s\}_(.+)_\{\/s\}$/us', $t, $m)) {
				$t = $m[1];
			} elseif (preg_match('/^\{e\}__(.+)__\{\/e\}$/us', $t, $m)) {
				$t = $m[1];
			} elseif (preg_match('/^\{s\}\{e\}(.+)\{\/e\}\{\/s\}$/us', $t, $m)) {
				$t = $m[1];
			} elseif (preg_match('/^\{e\}\{s\}(.+)\{\/s\}\{\/e\}$/us', $t, $m)) {
				$t = $m[1];
			} elseif (preg_match('/^__(.+)__$/us', $t, $m)) {
				$t = $m[1];
			} elseif (preg_match('/^_(.+)_$/us', $t, $m)) {
				$t = $m[1];
			} elseif (preg_match('/^\{s\}(.+)\{\/s\}$/us', $t, $m)) {
				$t = $m[1];
			} elseif (preg_match('/^\{e\}(.+)\{\/e\}$/us', $t, $m)) {
				$t = $m[1];
			}
			$t = trim($t);
			if ($t === $prev) {
				break;
			}
		}
		return $t;
	}

	public function sfbHasItalic(string $sfb): bool {
		return (bool) preg_match('/\{e\}|(?<!_)_(?!_)/u', $sfb);
	}

	public function sfbHasBold(string $sfb): bool {
		return (bool) preg_match('/\{s\}|__/u', $sfb);
	}

	private function reindexFindings(array $findings): array {
		$out = [];
		foreach ($findings as $i => $f) {
			$f['id'] = 'f' . $i;
			$out[] = $f;
		}
		return $out;
	}

	private function parseParagraph(\SimpleXMLElement $p, array $styles, array $rels, \ZipArchive $zip, array $notes, &$imageCounter, array &$imageFiles): array {
		$pPr = $p->children(self::NS_W)->pPr;
		$styleId = null;
		$align = null;
		if ($pPr) {
			if (isset($pPr->pStyle)) {
				$attrs = $pPr->pStyle->attributes(self::NS_W);
				$styleId = (string) ($attrs['val'] ?? '');
			}
			if (isset($pPr->jc)) {
				$attrs = $pPr->jc->attributes(self::NS_W);
				$align = (string) ($attrs['val'] ?? '');
			}
		}

		$headingLevel = $this->headingLevelFromStyle($styleId, $styles);
		$paraStyle = $styleId ? $this->resolvedStyle($styleId, $styles) : $this->emptyStyleFlags();
		$centered = ($align === 'center') || !empty($paraStyle['center']);
		$paraFlags = [
			'bold' => !empty($paraStyle['bold']),
			'italic' => !empty($paraStyle['italic']),
			'underline' => !empty($paraStyle['underline']),
			'strike' => !empty($paraStyle['strike']),
			'sup' => !empty($paraStyle['sup']),
			'sub' => !empty($paraStyle['sub']),
		];

		$runs = [];
		$plainParts = [];
		$footnoteRefs = [];
		$imageName = null;
		$noteSeq = 0;

		$consumeRun = function (\SimpleXMLElement $rNode) use (
			$styles, $paraFlags, $notes, &$runs, &$plainParts, &$footnoteRefs, &$noteSeq, $rels, $zip, &$imageCounter, &$imageFiles, &$imageName
		) {
			$run = $this->parseRun($rNode, $styles, $paraFlags);
			$placeholders = [];
			foreach ($run['noteRefs'] as $nr) {
				$noteSeq++;
				$type = $nr['type'];
				$fid = $nr['id'];
				$mark = (string) $noteSeq;
				$text = $notes[$type][$fid]['text'] ?? '';
				$footnoteRefs[] = [
					'id' => $fid,
					'type' => $type,
					'mark' => $mark,
					'text' => $text,
				];
				$placeholders[] = '[' . $mark . ']';
			}
			unset($run['noteRefs']);
			// SFBPreprocess ConvertFootnotesToSFB: the ref run is the mark only —
			// discard Word's superscript glyph ("26") / shared rPr text.
			if ($placeholders) {
				$run['text'] = implode('', $placeholders);
				$run['flags'] = [
					'bold' => false, 'italic' => false, 'underline' => false,
					'strike' => false, 'sup' => false, 'sub' => false,
				];
				$run['isNoteMark'] = true;
			}
			if ($run['text'] !== '' || $this->runHasFormat($run['flags'])) {
				$runs[] = $run;
				$plainParts[] = $run['text'];
			}
			$img = $this->extractImageFromRun($rNode, $rels, $zip, $imageCounter, $imageFiles);
			if ($img) {
				$imageName = $img;
			}
		};

		foreach ($p->children(self::NS_W) as $child) {
			$n = $child->getName();
			if ($n === 'r') {
				$consumeRun($child);
			} elseif ($n === 'hyperlink') {
				$before = count($runs);
				foreach ($child->children(self::NS_W) as $inner) {
					if ($inner->getName() === 'r') {
						$consumeRun($inner);
					}
				}
				// Gamebook / TOC: Word hyperlink → SFB #N when target/text is an episode number
				$wAttrs = $child->attributes(self::NS_W);
				$rAttrs = $child->attributes(self::NS_R);
				$anchor = (string) ($wAttrs['anchor'] ?? '');
				$rId = (string) ($rAttrs['id'] ?? '');
				$url = ($rId !== '' && isset($rels[$rId])) ? (string) $rels[$rId] : '';
				$linkText = '';
				for ($hi = $before; $hi < count($runs); $hi++) {
					$linkText .= (string) ($runs[$hi]['text'] ?? '');
				}
				$ep = $this->episodeFromHyperlink($linkText, $anchor, $url);
				if ($ep !== null && $before < count($runs)) {
					$fixed = $this->injectEpisodeHash($linkText, $ep);
					if ($fixed !== $linkText) {
						$runs[$before]['text'] = $fixed;
						$runs[$before]['hyperlink'] = ['episode' => $ep, 'anchor' => $anchor, 'url' => $url];
						for ($hi = $before + 1; $hi < count($runs); $hi++) {
							$runs[$hi]['text'] = '';
						}
					}
				}
			} elseif ($n === 'footnoteReference' || $n === 'endnoteReference') {
				// Rare: note ref directly under paragraph
				$noteSeq++;
				$attrs = $child->attributes(self::NS_W);
				$fid = (string) ($attrs['id'] ?? '');
				$type = $n === 'endnoteReference' ? 'endnote' : 'footnote';
				$mark = (string) $noteSeq;
				$text = $notes[$type][$fid]['text'] ?? '';
				$footnoteRefs[] = [
					'id' => $fid,
					'type' => $type,
					'mark' => $mark,
					'text' => $text,
				];
				$plainParts[] = '[' . $mark . ']';
				$runs[] = [
					'text' => '[' . $mark . ']',
					'flags' => [
						'bold' => false, 'italic' => false, 'underline' => false,
						'strike' => false, 'sup' => false, 'sub' => false,
					],
					'isNoteMark' => true,
				];
			}
		}

		// Also look for drawings directly under paragraph (rare)
		if (!$imageName) {
			$img = $this->extractImageFromElement($p, $rels, $zip, $imageCounter, $imageFiles);
			if ($img) {
				$imageName = $img;
			}
		}

		// Drop leftover superscript digit glyphs next to the note mark (Word UI number).
		$runs = $this->stripFootnoteGlyphRuns($runs);
		$footnoteRefs = $this->assignSfbFootnoteMarks($footnoteRefs);
		$plainParts = [];
		foreach ($runs as $r) {
			$plainParts[] = $r['text'] ?? '';
		}
		$plain = $this->normalizeSpaces(implode('', $plainParts));

		return [
			'type' => 'paragraph',
			'plain' => $plain,
			'runs' => $runs,
			'styleId' => $styleId,
			'headingLevel' => $headingLevel,
			'centered' => $centered,
			'image' => $imageName,
			'footnoteRefs' => $footnoteRefs,
			'manualMarker' => null,
			'applied' => [],
		];
	}

	/**
	 * Footnote marks are per paragraph (docs/sfb/footnote + ConvertFootnotesToSFB):
	 * one note → *; several → *1, *2, *3 (not *, **, *** and never Word's global 26).
	 * Bodies sit on the following lines: [* …] / [*1 …] / [*2 …].
	 *
	 * @param array<int, array> $refs
	 * @return array<int, array>
	 */
	public function assignSfbFootnoteMarks(array $refs): array {
		$n = count($refs);
		if ($n === 0) {
			return $refs;
		}
		foreach ($refs as $i => &$fn) {
			// Keep Word id in meta for debugging; SFB mark is always local to the paragraph.
			$fn['wordId'] = (string) ($fn['id'] ?? '');
			$fn['mark'] = ($n === 1) ? '*' : ('*' . ($i + 1));
			$fn['placeholder'] = '[' . ($i + 1) . ']';
		}
		unset($fn);
		return $refs;
	}

	/** @param array<int, array> $runs */
	private function stripFootnoteGlyphRuns(array $runs): array {
		$out = [];
		$n = count($runs);
		for ($i = 0; $i < $n; $i++) {
			$run = $runs[$i];
			$t = (string) ($run['text'] ?? '');
			$isGlyph = !empty($run['flags']['sup'])
				&& empty($run['isNoteMark'])
				&& preg_match('/^[\d\x{00B2}\x{00B3}\x{2070}-\x{2079}]+$/u', $t);
			if ($isGlyph) {
				$prev = $out ? $out[count($out) - 1] : null;
				$next = ($i + 1 < $n) ? $runs[$i + 1] : null;
				if (($prev && !empty($prev['isNoteMark'])) || ($next && !empty($next['isNoteMark']))) {
					continue;
				}
			}
			$out[] = $run;
		}
		return $out;
	}

	private function parseRun(\SimpleXMLElement $r, array $styles = [], array $paraFlags = []): array {
		$flags = array_merge([
			'bold' => false,
			'italic' => false,
			'underline' => false,
			'strike' => false,
			'sup' => false,
			'sub' => false,
		], $paraFlags);

		$rPr = $r->children(self::NS_W)->rPr;
		if ($rPr) {
			// Character style (e.g. 0Text → italic) — many export tools use styles, not <w:i>
			if (isset($rPr->rStyle)) {
				$attrs = $rPr->rStyle->attributes(self::NS_W);
				$rStyleId = (string) ($attrs['val'] ?? '');
				if ($rStyleId !== '') {
					$rs = $this->resolvedStyle($rStyleId, $styles);
					foreach (['bold', 'italic', 'underline', 'strike', 'sup', 'sub'] as $k) {
						if (!empty($rs[$k])) {
							$flags[$k] = true;
						}
					}
				}
			}
			if (isset($rPr->b) || isset($rPr->bCs)) {
				$el = isset($rPr->b) ? $rPr->b : $rPr->bCs;
				$flags['bold'] = !$this->isValFalse($el);
			}
			if (isset($rPr->i) || isset($rPr->iCs)) {
				$el = isset($rPr->i) ? $rPr->i : $rPr->iCs;
				$flags['italic'] = !$this->isValFalse($el);
			}
			$flags['strike'] = (isset($rPr->strike) && !$this->isValFalse($rPr->strike))
				|| (isset($rPr->dstrike) && !$this->isValFalse($rPr->dstrike))
				|| !empty($flags['strike']);
			if (isset($rPr->u)) {
				$attrs = $rPr->u->attributes(self::NS_W);
				$uVal = (string) ($attrs['val'] ?? 'single');
				$flags['underline'] = ($uVal !== '' && $uVal !== 'none');
			}
			if (isset($rPr->vertAlign)) {
				$attrs = $rPr->vertAlign->attributes(self::NS_W);
				$v = (string) ($attrs['val'] ?? '');
				if ($v === 'superscript') {
					$flags['sup'] = true;
					$flags['sub'] = false;
				} elseif ($v === 'subscript') {
					$flags['sub'] = true;
					$flags['sup'] = false;
				}
			}
		}

		$text = '';
		$noteRefs = [];
		foreach ($r->children(self::NS_W) as $child) {
			$n = $child->getName();
			if ($n === 't') {
				$text .= (string) $child;
			} elseif ($n === 'tab') {
				$text .= "\t";
			} elseif ($n === 'br') {
				$text .= "\n";
			} elseif ($n === 'noBreakHyphen') {
				$text .= '-';
			} elseif ($n === 'footnoteReference' || $n === 'endnoteReference') {
				$attrs = $child->attributes(self::NS_W);
				$noteRefs[] = [
					'type' => $n === 'endnoteReference' ? 'endnote' : 'footnote',
					'id' => (string) ($attrs['id'] ?? ''),
				];
			} elseif ($n === 'footnoteRef' || $n === 'endnoteRef') {
				// Marker glyph inside the note body itself — ignore in document runs
			}
		}

		// Literal * in Word prose must stay escaped in SFB (\*), otherwise it is a footnote mark.
		return ['text' => $this->escapeSfbLiterals($text), 'flags' => $flags, 'noteRefs' => $noteRefs];
	}

	private function runHasFormat(array $flags): bool {
		foreach (['bold', 'italic', 'underline', 'strike', 'sup', 'sub'] as $k) {
			if (!empty($flags[$k])) {
				return true;
			}
		}
		return false;
	}

	private function parseTable(\SimpleXMLElement $tbl, array $styles): array {
		$rows = [];
		$plainRows = [];
		foreach ($tbl->children(self::NS_W) as $child) {
			if ($child->getName() !== 'tr') {
				continue;
			}
			$cells = [];
			foreach ($child->children(self::NS_W) as $tc) {
				if ($tc->getName() !== 'tc') {
					continue;
				}
				$cellText = [];
				foreach ($tc->children(self::NS_W) as $p) {
					if ($p->getName() !== 'p') {
						continue;
					}
					$t = '';
					foreach ($p->children(self::NS_W) as $r) {
						if ($r->getName() !== 'r') {
							continue;
						}
						foreach ($r->children(self::NS_W) as $n) {
							if ($n->getName() === 't') {
								$t .= (string) $n;
							}
						}
					}
					$cellText[] = trim($t);
				}
				$cells[] = trim(implode(' ', $cellText));
			}
			$rows[] = $cells;
			$plainRows[] = implode("\t", $cells);
		}

		return [
			'type' => 'table',
			'plain' => implode(' | ', $plainRows),
			'rows' => $rows,
			'sfbPreview' => self::rowsToSfb($rows),
			'runs' => [],
			'headingLevel' => null,
			'centered' => false,
			'image' => null,
			'footnoteRefs' => [],
			'manualMarker' => null,
			'applied' => [],
		];
	}

	/**
	 * Real SFB tables (docs/sfb/table): T> / # / ! header row / | cells / T$.
	 * Emits leading+trailing | as recommended.
	 * First row gets ! only when $headerFirst is true OR every cell has th=true —
	 * never assume all Word tables have a header row.
	 */
	public static function rowsToSfb(array $rows, bool $headerFirst = false): string {
		$lines = ['T>'];
		foreach (array_values($rows) as $i => $rawCells) {
			if (!is_array($rawCells)) {
				$rawCells = [$rawCells];
			}
			$texts = [];
			$allTh = count($rawCells) > 0;
			foreach ($rawCells as $c) {
				if (is_array($c)) {
					$texts[] = trim(str_replace(["\t", "\n", "\r"], ' ', (string) ($c['text'] ?? '')));
					if (empty($c['th'])) {
						$allTh = false;
					}
				} else {
					$texts[] = trim(str_replace(["\t", "\n", "\r"], ' ', (string) $c));
					$allTh = false;
				}
			}
			$body = '| ' . implode(' | ', $texts) . ' |';
			if (($i === 0 && $headerFirst) || $allTh) {
				$lines[] = "!\t" . $body;
			} else {
				$lines[] = "\t" . $body;
			}
		}
		$lines[] = 'T$';
		return implode("\n", $lines);
	}

	/**
	 * Episode number from a Word hyperlink (display text / bookmark / URL).
	 */
	private function episodeFromHyperlink(string $text, string $anchor, string $url): ?int {
		$text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
		$blob = trim($anchor . ' ' . $url);
		if (preg_match('/^#?(\d{1,4})$/u', $text, $m)) {
			return (int) $m[1];
		}
		if (preg_match('/#(\d{1,4})\b/u', $blob, $m)) {
			return (int) $m[1];
		}
		if (preg_match('/(?:ep(?:isode)?|епизод)[\s_-]*(\d{1,4})/ui', $blob, $m)) {
			return (int) $m[1];
		}
		// Linked phrase that already names the episode
		if ($text !== '' && preg_match('/\b(\d{1,4})\b/u', $text, $m)
			&& preg_match('/отиди|мини|върни|прехвърли|обърни|иди|продължи|епизод|#/ui', $text . ' ' . $blob)
		) {
			return (int) $m[1];
		}
		return null;
	}

	/** Ensure episode number appears as #N inside the linked text. */
	private function injectEpisodeHash(string $text, int $ep): string {
		$n = (string) $ep;
		if (preg_match('/#' . preg_quote($n, '/') . '\b/u', $text)) {
			return $text;
		}
		if (preg_match('/^#?' . preg_quote($n, '/') . '$/u', trim($text))) {
			return '#' . $n;
		}
		$once = preg_replace('/(?<!#)\b' . preg_quote($n, '/') . '\b/u', '#' . $n, $text, 1);
		return is_string($once) ? $once : ('#' . $n);
	}

	/**
	 * Gamebook format findings / suggestions.
	 * Word hyperlinks → already rewritten to #N in parse.
	 * Scanned / plain text → proposals (отиди на 12, на 12, епизод 12…) — apply or skip.
	 *
	 * @param array $paragraphs
	 * @return array
	 */
	public function gamebookFindings(array $paragraphs): array {
		$out = [];
		$episodesHeaderIdx = null;
		foreach ($paragraphs as $i => $p) {
			if ($this->isEpisodesHeaderPara($p)) {
				$episodesHeaderIdx = $i;
				break;
			}
		}
		if ($episodesHeaderIdx === null) {
			$out[] = [
				'paraId' => null,
				'kind' => 'episode',
				'label' => 'Епизоди',
				'group' => 'Книга-игра',
				'manual' => true,
				'fragment' => '> Епизоди',
				'toSfb' => ">\tЕпизоди",
				'meta' => [
					'needHeader' => true,
					'hint' => 'Кликни първия епизод → „Епизоди оттук“. Без това сайтът не крие епизодите.',
				],
				'status' => 'pending',
			];
		}

		foreach ($paragraphs as $i => $p) {
			if (($p['type'] ?? '') === 'table' || !empty($p['image'])) {
				continue;
			}
			$id = (string) ($p['id'] ?? '');
			$plain = (string) ($p['plain'] ?? '');
			$trim = trim($plain);
			if ($trim === '') {
				continue;
			}

			// Lone episode number → >>N (only after „Епизоди“ when present)
			if (preg_match('/^\d{1,4}$/u', $trim)) {
				if ($episodesHeaderIdx !== null && $i <= $episodesHeaderIdx) {
					continue;
				}
				$already = !empty($p['headingLevel']) || !empty($p['centered']);
				$mk = (string) ($p['manualMarker'] ?? '');
				if ($mk === '>>' || preg_match('/^>{2,5}$/', $mk)) {
					continue; // already an episode heading
				}
				if (!$already || (int) ($p['headingLevel'] ?? 0) === 1) {
					$out[] = [
						'paraId' => $id,
						'kind' => 'episode',
						'label' => 'епизод >>',
						'group' => 'Книга-игра',
						'manual' => false,
						'fragment' => $trim,
						'toSfb' => ">>\t" . $trim,
						'meta' => [
							'level' => 2,
							'episode' => (int) $trim,
							'replaceHeading' => ((int) ($p['headingLevel'] ?? 0) === 1),
							'afterEpisodesHeader' => $episodesHeaderIdx !== null,
						],
						'status' => 'pending',
					];
				}
			}

			foreach ($this->suggestEpisodeRefsInPlain($plain) as $sug) {
				$sug['paraId'] = $id;
				$out[] = $sug;
			}
		}
		return $out;
	}

	/** „> Епизоди“ — required so the site can hide episodes until play starts. */
	private function isEpisodesHeaderPara(array $p): bool {
		$plain = trim((string) ($p['plain'] ?? ''));
		if ($plain === '') {
			return false;
		}
		if (!preg_match('/^епизоди\b/ui', $plain)) {
			return false;
		}
		$mk = (string) ($p['manualMarker'] ?? '');
		$lvl = (int) ($p['headingLevel'] ?? 0);
		if ($mk === '>' || $lvl === 1 || !empty($p['centered'])) {
			return true;
		}
		// Plain “Епизоди” waiting to become >
		return preg_match('/^епизоди$/ui', $plain) === 1;
	}

	/**
	 * Build gamebook suggestions from raw SFB/txt lines (scanned books, no Word runs).
	 *
	 * @return array
	 */
	public function gamebookFindingsFromText(string $text): array {
		$text = str_replace(["\r\n", "\r"], "\n", $text);
		$lines = explode("\n", $text);
		$out = [];
		$pseudo = [];
		foreach ($lines as $i => $line) {
			$content = preg_replace('/^\t+/u', '', $line) ?? $line;
			// Skip structure / already-marked episode headings
			if (preg_match('/^>{1,5}\t\s*\d+\s*$/u', $line)) {
				continue;
			}
			if (preg_match('/^[ACDEFILMPSTNM#@|!]/u', ltrim($line))) {
				continue;
			}
			$id = 't' . $i;
			$pseudo[] = ['id' => $id, 'plain' => $content, 'type' => 'paragraph', '_line' => $i];
			$trim = trim($content);
			if (preg_match('/^\d{1,4}$/u', $trim)) {
				$out[] = [
					'paraId' => $id,
					'kind' => 'episode',
					'label' => 'епизод >>',
					'group' => 'Книга-игра',
					'manual' => false,
					'fragment' => $trim,
					'toSfb' => ">>\t" . $trim,
					'meta' => ['level' => 2, 'episode' => (int) $trim, 'line' => $i],
					'status' => 'pending',
				];
			}
			foreach ($this->suggestEpisodeRefsInPlain($content) as $sug) {
				$sug['paraId'] = $id;
				$sug['meta']['line'] = $i;
				$out[] = $sug;
			}
		}
		unset($pseudo);
		return $out;
	}

	/**
	 * Plain-text episode-ref suggestions (OCR / scanned, no hyperlink).
	 * Strong nav verbs → normal epref; weaker „на 12“ → still a proposal (apply/skip).
	 *
	 * @return array
	 */
	private function suggestEpisodeRefsInPlain(string $plain): array {
		$out = [];
		$seen = [];
		$patterns = [
			// Strong: отиди / прехвърли се / придвижи се на 12
			'/(?<!#)\b((?:отиди|мини|върни\s+се|прехвърли(?:\s+се)?|придвижи(?:\s+се)?|обърни|иди|продължи|тръгни)(?:\s+(?:на|към))?\s+)(\d{1,4})\b/ui',
			// Mid: епизод 12 / № 12 as jump
			'/(?<!#)\b((?:епизод|ep(?:isode)?)\s+)(\d{1,4})\b/ui',
			// Weak scanned: „на 12“ / „към 12“ (not years like 1995 — cap 1–4 digits already)
			'/(?<!#)\b((?:на|към)\s+)(\d{1,4})\b(?!\s*[.,]\d)/ui',
		];
		$covered = [];
		foreach ($patterns as $pi => $re) {
			if (!preg_match_all($re, $plain, $mm, PREG_OFFSET_CAPTURE)) {
				continue;
			}
			$count = count($mm[0]);
			for ($mi = 0; $mi < $count; $mi++) {
				$full = $mm[0][$mi][0];
				$off = (int) $mm[0][$mi][1];
				$end = $off + strlen($full);
				$num = $mm[2][$mi][0];
				$n = (int) $num;
				if ($n < 1) {
					continue;
				}
				// Skip likely money / stats: 10,0 or 2.5 already excluded; also skip 19xx/20xx years in weak pattern
				if ($pi === 2 && $n >= 1900 && $n <= 2099) {
					continue;
				}
				$overlap = false;
				foreach ($covered as $span) {
					if ($off < $span[1] && $end > $span[0]) {
						$overlap = true;
						break;
					}
				}
				if ($overlap || isset($seen[$full])) {
					continue;
				}
				$seen[$full] = true;
				$covered[] = [$off, $end];
				$to = $mm[1][$mi][0] . '#' . $num;
				$out[] = [
					'kind' => 'epref',
					'label' => '#' . $num . ($pi === 2 ? '?' : ''),
					'group' => 'Книга-игра',
					'manual' => false,
					'fragment' => $full,
					'toSfb' => $to,
					'meta' => [
						'from' => $full,
						'to' => $to,
						'episode' => $n,
						'suggestion' => true,
						'confidence' => $pi === 0 ? 'high' : ($pi === 1 ? 'mid' : 'low'),
					],
					'status' => 'pending',
				];
			}
		}
		return $out;
	}

	private function extractImageFromRun(\SimpleXMLElement $r, array $rels, \ZipArchive $zip, &$imageCounter, array &$imageFiles): ?string {
		return $this->extractImageFromElement($r, $rels, $zip, $imageCounter, $imageFiles);
	}

	private function extractImageFromElement(\SimpleXMLElement $el, array $rels, \ZipArchive $zip, &$imageCounter, array &$imageFiles): ?string {
		$xml = $el->asXML();
		if ($xml === false || strpos($xml, 'blip') === false) {
			return null;
		}
		if (!preg_match('/r:embed="(rId[^"]+)"/', $xml, $m) && !preg_match('/embed="(rId[^"]+)"/', $xml, $m)) {
			return null;
		}
		$rId = $m[1];
		if (!isset($rels[$rId])) {
			return null;
		}
		$target = 'word/' . ltrim($rels[$rId], '/');
		if (strpos($rels[$rId], 'word/') === 0) {
			$target = $rels[$rId];
		} elseif (strpos($rels[$rId], '/') === 0) {
			$target = ltrim($rels[$rId], '/');
		} else {
			$target = 'word/' . $rels[$rId];
		}
		// normalize ../
		$target = preg_replace('#word/\.\./#', '', $target);

		$bin = $zip->getFromName($target);
		if ($bin === false) {
			// try media path variants
			$base = basename($rels[$rId]);
			$bin = $zip->getFromName('word/media/' . $base);
			$target = 'word/media/' . $base;
		}
		if ($bin === false) {
			return null;
		}

		$imageCounter++;
		$ext = strtolower(pathinfo($target, PATHINFO_EXTENSION) ?: 'png');
		if ($ext === 'jpeg') {
			$ext = 'jpg';
		}
		$name = 'img' . $imageCounter . '.' . $ext;
		file_put_contents($this->imagesDir . '/' . $name, $bin);
		$imageFiles[] = $name;
		return $name;
	}

	private function loadRels(\ZipArchive $zip, string $path): array {
		$xml = $zip->getFromName($path);
		if ($xml === false) {
			return [];
		}
		$sx = $this->loadXml($xml);
		$out = [];
		foreach ($sx->Relationship as $rel) {
			$attrs = $rel->attributes();
			$id = (string) ($attrs['Id'] ?? '');
			$target = (string) ($attrs['Target'] ?? '');
			if ($id !== '') {
				$out[$id] = $target;
			}
		}
		return $out;
	}

	private function loadStyles(\ZipArchive $zip): array {
		$xml = $zip->getFromName('word/styles.xml');
		if ($xml === false) {
			return [];
		}
		$sx = $this->loadXml($xml);
		$out = [];
		foreach ($sx->children(self::NS_W) as $style) {
			if ($style->getName() !== 'style') {
				continue;
			}
			$attrs = $style->attributes(self::NS_W);
			$styleId = (string) ($attrs['styleId'] ?? '');
			if ($styleId === '') {
				continue;
			}
			$name = '';
			if (isset($style->name)) {
				$nAttrs = $style->name->attributes(self::NS_W);
				$name = (string) ($nAttrs['val'] ?? '');
			}
			$basedOn = '';
			if (isset($style->basedOn)) {
				$bAttrs = $style->basedOn->attributes(self::NS_W);
				$basedOn = (string) ($bAttrs['val'] ?? '');
			}
			$entry = [
				'name' => $name,
				'basedOn' => $basedOn,
				'bold' => false,
				'italic' => false,
				'underline' => false,
				'strike' => false,
				'sup' => false,
				'sub' => false,
				'center' => false,
			];
			$rPr = $style->children(self::NS_W)->rPr;
			if ($rPr) {
				if ((isset($rPr->b) && !$this->isValFalse($rPr->b)) || (isset($rPr->bCs) && !$this->isValFalse($rPr->bCs))) {
					$entry['bold'] = true;
				}
				if ((isset($rPr->i) && !$this->isValFalse($rPr->i)) || (isset($rPr->iCs) && !$this->isValFalse($rPr->iCs))) {
					$entry['italic'] = true;
				}
				if ((isset($rPr->strike) && !$this->isValFalse($rPr->strike)) || (isset($rPr->dstrike) && !$this->isValFalse($rPr->dstrike))) {
					$entry['strike'] = true;
				}
				if (isset($rPr->u)) {
					$uAttrs = $rPr->u->attributes(self::NS_W);
					$uVal = (string) ($uAttrs['val'] ?? 'single');
					$entry['underline'] = ($uVal !== '' && $uVal !== 'none');
				}
				if (isset($rPr->vertAlign)) {
					$vAttrs = $rPr->vertAlign->attributes(self::NS_W);
					$v = (string) ($vAttrs['val'] ?? '');
					if ($v === 'superscript') {
						$entry['sup'] = true;
					} elseif ($v === 'subscript') {
						$entry['sub'] = true;
					}
				}
			}
			$pPr = $style->children(self::NS_W)->pPr;
			if ($pPr && isset($pPr->jc)) {
				$jAttrs = $pPr->jc->attributes(self::NS_W);
				$entry['center'] = ((string) ($jAttrs['val'] ?? '')) === 'center';
			}
			$out[$styleId] = $entry;
		}
		return $out;
	}

	private function emptyStyleFlags(): array {
		return [
			'name' => '',
			'basedOn' => '',
			'bold' => false,
			'italic' => false,
			'underline' => false,
			'strike' => false,
			'sup' => false,
			'sub' => false,
			'center' => false,
		];
	}

	private function resolvedStyle(string $styleId, array $styles, array $seen = []): array {
		$empty = $this->emptyStyleFlags();
		if ($styleId === '' || !isset($styles[$styleId]) || isset($seen[$styleId])) {
			return $empty;
		}
		$seen[$styleId] = true;
		$st = $styles[$styleId];
		$base = !empty($st['basedOn'])
			? $this->resolvedStyle($st['basedOn'], $styles, $seen)
			: $empty;
		return [
			'name' => $st['name'] !== '' ? $st['name'] : $base['name'],
			'basedOn' => $st['basedOn'],
			'bold' => !empty($st['bold']) || !empty($base['bold']),
			'italic' => !empty($st['italic']) || !empty($base['italic']),
			'underline' => !empty($st['underline']) || !empty($base['underline']),
			'strike' => !empty($st['strike']) || !empty($base['strike']),
			'sup' => !empty($st['sup']) || !empty($base['sup']),
			'sub' => !empty($st['sub']) || !empty($base['sub']),
			'center' => !empty($st['center']) || !empty($base['center']),
		];
	}

	/** @return array<string, array{text: string}> */
	private function loadNotes(\ZipArchive $zip, string $path, string $nodeName): array {
		$xml = $zip->getFromName($path);
		if ($xml === false) {
			return [];
		}
		$sx = $this->loadXml($xml);
		$out = [];
		foreach ($sx->children(self::NS_W) as $fn) {
			if ($fn->getName() !== $nodeName) {
				continue;
			}
			$attrs = $fn->attributes(self::NS_W);
			$id = (string) ($attrs['id'] ?? '');
			$type = (string) ($attrs['type'] ?? '');
			if ($type === 'separator' || $type === 'continuationSeparator') {
				continue;
			}
			$parts = [];
			foreach ($fn->children(self::NS_W) as $p) {
				if ($p->getName() !== 'p') {
					continue;
				}
				foreach ($p->children(self::NS_W) as $r) {
					if ($r->getName() !== 'r') {
						continue;
					}
					foreach ($r->children(self::NS_W) as $n) {
						$nn = $n->getName();
						if ($nn === 't') {
							$parts[] = (string) $n;
						} elseif ($nn === 'tab') {
							$parts[] = "\t";
						}
					}
				}
			}
			$out[$id] = ['text' => $this->escapeSfbLiterals(trim(implode('', $parts)))];
		}
		return $out;
	}

	private function headingLevelFromStyle(?string $styleId, array $styles): ?int {
		if (!$styleId) {
			return null;
		}
		$name = is_array($styles[$styleId] ?? null)
			? (string) ($styles[$styleId]['name'] ?? $styleId)
			: (string) ($styles[$styleId] ?? $styleId);
		if (preg_match('/heading\s*([1-5])/i', $name, $m) || preg_match('/^Heading([1-5])$/i', $styleId, $m)) {
			return (int) $m[1];
		}
		// Bulgarian / localized style ids sometimes keep Heading1
		if (preg_match('/([1-5])$/', $styleId, $m) && stripos($styleId, 'heading') !== false) {
			return (int) $m[1];
		}
		return null;
	}

	private function isValFalse(\SimpleXMLElement $el): bool {
		$attrs = $el->attributes(self::NS_W);
		$val = isset($attrs['val']) ? strtolower((string) $attrs['val']) : '';
		return in_array($val, ['0', 'false', 'off'], true);
	}

	private function isAsteriskSeparator(string $plain): bool {
		$t = trim($plain);
		return in_array($t, ['* * *', '***', '*  *  *'], true);
	}

	/**
	 * Escape bare * → \* (SFB literal star). Keep existing escapes.
	 * Footnote marks are separate runs ([1] / isNoteMark), not escaped here.
	 */
	private function escapeSfbLiterals(string $s): string {
		if ($s === '' || strpos($s, '*') === false) {
			return $s;
		}
		// Separator lines stay as * * * (not footnotes — stars after spaces)
		if ($this->isAsteriskSeparator($s)) {
			return $s;
		}
		$parts = [];
		$s = preg_replace_callback('/\\\\./u', function ($m) use (&$parts) {
			$key = "\x01" . count($parts) . "\x01";
			$parts[$key] = $m[0];
			return $key;
		}, $s);
		$s = str_replace('*', '\*', $s);
		return strtr($s, $parts);
	}

	private function stripSurroundingStrongMarkers(string $plain): string {
		$t = trim($plain);
		if (preg_match('/^\{s\}(.*?)\{\/s\}$/u', $t, $m)) {
			return trim($m[1]);
		}
		return $t;
	}

	private function normalizeSpaces(string $s): string {
		$s = str_replace("\xC2\xA0", ' ', $s); // nbsp
		return $s;
	}

	private function loadXml(string $xml): \SimpleXMLElement {
		$prev = libxml_use_internal_errors(true);
		$sx = simplexml_load_string($xml);
		libxml_clear_errors();
		libxml_use_internal_errors($prev);
		if ($sx === false) {
			throw new \RuntimeException('Невалиден XML в docx.');
		}
		return $sx;
	}
}
