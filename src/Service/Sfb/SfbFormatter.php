<?php namespace App\Service\Sfb;

/**
 * Applies SFB markers to a parsed document and rebuilds text.
 * Rules from SFBPreprocess / SFBReplace / SFBExt (macros = spec, not executed).
 */
class SfbFormatter {

	/** @var DocxParser */
	private $parser;

	/** @var SfbReplacer */
	private $replacer;

	public function __construct(DocxParser $parser, SfbReplacer $replacer) {
		$this->parser = $parser;
		$this->replacer = $replacer;
	}

	public function applyFindings(array $document, array $findings, array $ids, string $mode = 'apply'): array {
		$idSet = array_fill_keys($ids, true);
		$kindsToBulk = [];
		$touched = [];
		$changed = [];
		$paraIndex = [];
		foreach ($document['paragraphs'] as $i => $p) {
			if (!empty($p['id'])) {
				$paraIndex[$p['id']] = $i;
			}
		}

		foreach ($findings as &$f) {
			if (!isset($idSet[$f['id']])) {
				continue;
			}
			if ($mode === 'skip') {
				$f['status'] = 'skipped';
				$changed[] = $f;
				if (!empty($f['paraId'])) {
					$touched[$f['paraId']] = true;
				}
				continue;
			}
			// Explicit modal apply / apply_rest also covers "manual" kinds (underline, etc.)
			if ($mode === 'apply_rest') {
				$kindsToBulk[$f['kind']] = true;
			}
			$pid = $this->applyOneIndexed($document, $paraIndex, $f);
			if ($pid) {
				$touched[$pid] = true;
			}
			$f['status'] = 'applied';
			$changed[] = $f;
		}
		unset($f);

		if ($mode === 'apply_rest' && $kindsToBulk) {
			foreach ($findings as &$f) {
				if (($f['status'] ?? '') !== 'pending') {
					continue;
				}
				if (!isset($kindsToBulk[$f['kind']])) {
					continue;
				}
				$pid = $this->applyOneIndexed($document, $paraIndex, $f);
				if ($pid) {
					$touched[$pid] = true;
				}
				$f['status'] = 'applied';
				$changed[] = $f;
			}
			unset($f);
		}

		if (!empty($kindsToBulk['epref'])) {
			$this->repairAppliedEprefs($document, $findings);
		}

		// Skip / one-by-one apply (incl. small batches): don't rebuild whole-book SFB
		// on every click — text stays stale until download / explicit refresh.
		$oneStep = ($mode === 'skip')
			|| ($mode === 'apply' && !$kindsToBulk && count($idSet) <= 40);
		if ($oneStep) {
			return [
				'document' => $document,
				'findings' => $findings,
				'changedFindings' => $changed,
				'text' => null,
				'touchedParaIds' => array_keys($touched),
				'textStale' => $mode !== 'skip',
				'documentDirty' => $mode !== 'skip',
			];
		}

		return [
			'document' => $document,
			'findings' => $findings,
			'changedFindings' => $changed,
			'text' => $this->rebuildText($document),
			'touchedParaIds' => array_keys($touched),
			'textStale' => false,
			'documentDirty' => true,
		];
	}

	/** Full SFB text from document (used after bulk apply / before download). */
	public function rebuildText(array $document): string {
		$document = $this->dedupeParagraphsById($document);
		$text = $this->documentToSfb($document);
		$baseLen = strlen($text);
		$text = $this->optimizeModifiers($text);
		$text = $this->normalizeSpeechMarkers($text);
		// Collapse accidental ##320 from repeated epref apply
		$next = preg_replace('/#{2,}(\d{1,4})\b/u', '#$1', $text);
		if ($next !== null) {
			$text = $next;
		}
		// docs/sfb: * * * always has one blank line above and below
		$text = $this->ensurePlotSeparatorBlanks($text);
		// Section gaps every Word→SFB sync (keep body/plot blanks)
		$text = $this->replacer->normalizeBlankLines($text, false);
		// Guard: never return a wiped book if a regex failed mid-pipeline
		if ($baseLen > 1000 && strlen($text) < (int) ($baseLen * 0.2)) {
			$fallback = $this->ensurePlotSeparatorBlanks($this->documentToSfb($document));
			return $this->replacer->normalizeBlankLines($fallback, false);
		}
		return $text;
	}

	/**
	 * Ensure plot separators (* * * / *** / *  *  *) have exactly one blank
	 * above/below — only outside X>…X$ blocks (never tear or pad inside).
	 */
	public function ensurePlotSeparatorBlanks(string $text): string {
		$text = str_replace(["\r\n", "\r"], "\n", $text);
		$lines = explode("\n", $text);
		$out = [];
		$n = count($lines);
		$depth = 0;
		for ($i = 0; $i < $n; $i++) {
			$line = $lines[$i];
			$trim = trim($line);
			if (preg_match('/^[ACDEFIPMTS]>$/u', $trim)) {
				$depth++;
				$out[] = $line;
				continue;
			}
			if (preg_match('/^[ACDEFIPMTS]\$$/u', $trim)) {
				if ($depth > 0) {
					$depth--;
				}
				$out[] = $line;
				continue;
			}
			if ($depth > 0 || !$this->isPlotSeparatorLine($line)) {
				$out[] = $line;
				continue;
			}
			while ($out && trim(end($out)) === '') {
				array_pop($out);
			}
			if ($out) {
				$out[] = '';
			}
			$out[] = $line;
			$j = $i + 1;
			while ($j < $n && trim($lines[$j]) === '') {
				$j++;
			}
			if ($j < $n) {
				$out[] = '';
			}
			$i = $j - 1;
		}
		$text = implode("\n", $out);
		$text = preg_replace("/\n{4,}/", "\n\n\n", $text);
		return rtrim($text) . "\n";
	}

	private function isPlotSeparatorLine(string $line): bool {
		$t = trim($line);
		// Only real plot separators — never a lone * (footnote mark)
		return $t === '* * *' || $t === '***' || $t === '*  *  *';
	}

	/**
	 * Editor chrome / pending placeholder for an image para — not real body text.
	 * Matches "", "картинка · img1.jpg", "{img:img1.jpg}", bare filename.
	 */
	private function isImagePlaceholderPlain(string $plain, $imageName = null): bool {
		$t = trim(str_replace("\xc2\xa0", ' ', $plain));
		if ($t === '') {
			return true;
		}
		if (preg_match('/^\{img:([^}]+)\}$/u', $t, $m)) {
			$inner = trim($m[1]);
			$file = explode('|', $inner, 2)[0];
			return $imageName === null || $imageName === '' || $file === (string) $imageName;
		}
		if (preg_match('/^картинка\s*[·.:\-–]?\s*(.+)$/ui', $t, $m)) {
			$name = trim($m[1]);
			return $imageName === null || $imageName === '' || $name === (string) $imageName;
		}
		if ($imageName !== null && $imageName !== '' && $t === (string) $imageName) {
			return true;
		}
		return false;
	}

	/**
	 * docs/sfb/images:
	 *   {img:file}
	 *   {img:file|Alt}
	 *   {img:file|#Caption}
	 *   {img:file|…|-left} / {img:file|…|-right}
	 */
	private function formatImageSfbMarker(array $p): string {
		$name = (string) ($p['image'] ?? '');
		if ($name === '') {
			return '';
		}
		$parts = [$name];
		$caption = trim((string) ($p['imageCaption'] ?? ''));
		$alt = trim((string) ($p['imageAlt'] ?? ''));
		$float = strtolower(trim((string) ($p['imageFloat'] ?? '')));
		if ($float !== 'left' && $float !== 'right') {
			$float = '';
		}
		if ($caption !== '') {
			$parts[] = '#' . ltrim($caption, '#');
		} elseif ($alt !== '') {
			$parts[] = $alt;
		}
		if ($float !== '') {
			$parts[] = '-' . $float;
		}
		return "\t{img:" . implode('|', $parts) . '}';
	}

	/** Empty spacer paragraph (no text, markers, notes, image). */
	private function isBlankParagraph(array $p): bool {
		if (($p['type'] ?? '') === 'table' || !empty($p['image'])) {
			return false;
		}
		if (trim((string) ($p['plain'] ?? '')) !== '') {
			return false;
		}
		if (!empty($p['manualMarker']) || !empty($p['blockMarker']) || !empty($p['blocks'])) {
			return false;
		}
		if (!empty($p['footnoteRefs']) || !empty($p['applied']['heading']) || !empty($p['applied']['centered'])) {
			return false;
		}
		if (!empty($p['headingLevel'])) {
			return false;
		}
		return true;
	}

	public function applyAllAuto(array $document, array $findings): array {
		$ids = [];
		foreach ($findings as $f) {
			if (($f['status'] ?? '') === 'pending' && empty($f['manual'])) {
				$ids[] = $f['id'];
			}
		}
		// Force full SFB rebuild (mode apply + many ids), never leave textStale.
		$result = $this->applyFindings($document, $findings, $ids, 'apply');
		$this->repairAppliedEprefs($result['document'], $result['findings']);
		$result['text'] = $this->rebuildText($result['document']);
		$result['textStale'] = false;
		$result['documentDirty'] = true;
		return $result;
	}

	/**
	 * Re-apply epref text swaps that were marked applied but missed because the
	 * needle was split across Word runs (otiди на|320).
	 */
	private function repairAppliedEprefs(array &$document, array $findings): void {
		$paraIndex = [];
		foreach ($document['paragraphs'] ?? [] as $i => $p) {
			if (!empty($p['id'])) {
				$paraIndex[$p['id']] = $i;
			}
		}
		foreach ($findings as $f) {
			if (($f['kind'] ?? '') !== 'epref') {
				continue;
			}
			if (($f['status'] ?? '') !== 'applied') {
				continue;
			}
			$from = (string) ($f['meta']['from'] ?? $f['fragment'] ?? '');
			$to = (string) ($f['meta']['to'] ?? $f['toSfb'] ?? '');
			$epNum = (string) ($f['meta']['episode'] ?? '');
			if ($from === '' || $to === '' || $from === $to) {
				continue;
			}
			$pid = (string) ($f['paraId'] ?? '');
			if ($pid === '' || !isset($paraIndex[$pid])) {
				continue;
			}
			$p = &$document['paragraphs'][$paraIndex[$pid]];
			if ($this->paraAlreadyHasEpisodeHash($p, $epNum, $to)) {
				unset($p);
				continue;
			}
			$blob = (string) ($p['plain'] ?? '');
			if ($blob === '' && !empty($p['runs'])) {
				$blob = $this->plainFromRuns($p['runs']);
			}
			if ($blob !== '' && mb_strpos($blob, $from) !== false) {
				$this->replacePlainInPara($p, $from, $to);
			}
			unset($p);
		}
	}

	/** True if para already has #N / target text — avoids ##320 on re-apply. */
	private function paraAlreadyHasEpisodeHash(array $p, string $epNum, string $to): bool {
		$blob = (string) ($p['plain'] ?? '');
		if ($blob === '' && !empty($p['runs'])) {
			$blob = $this->plainFromRuns($p['runs']);
		}
		if ($blob === '') {
			return false;
		}
		if ($to !== '' && mb_strpos($blob, $to) !== false) {
			return true;
		}
		if ($epNum !== '' && preg_match('/#' . preg_quote($epNum, '/') . '\b/u', $blob)) {
			return true;
		}
		return false;
	}

	public function setManualMarker(array $document, string $paraId, ?string $marker): array {
		foreach ($document['paragraphs'] as &$p) {
			if (($p['id'] ?? '') === $paraId) {
				$p['manualMarker'] = $marker ?: null;
				break;
			}
		}
		unset($p);
		$text = $this->optimizeModifiers($this->documentToSfb($document));
		return ['document' => $document, 'text' => $text];
	}

	/**
	 * Apply editor paragraph order/content onto the parsed document.
	 * Keeps original runs (and finding run indexes) when plain text is unchanged.
	 *
	 * @param array $editorParas list of {id, plain, manualMarker?, blockMarker?, blockId?, fline?}
	 */
	/**
	 * Drop duplicate paragraph ids (keep last). Overlapping chunked Word renders
	 * used to insert the same data-pid twice → SFB with plain + marked copies.
	 */
	public function dedupeParagraphsById(array $document): array {
		$paras = $document['paragraphs'] ?? [];
		if (!$paras) {
			return $document;
		}
		$last = [];
		$order = [];
		$anon = 0;
		foreach ($paras as $p) {
			if (!is_array($p)) {
				continue;
			}
			$id = (string) ($p['id'] ?? '');
			if ($id === '') {
				$key = '__anon_' . ($anon++);
				$order[] = $key;
				$last[$key] = $p;
				continue;
			}
			if (!isset($last[$id])) {
				$order[] = $id;
			}
			$last[$id] = $p;
		}
		$out = [];
		foreach ($order as $key) {
			if (isset($last[$key])) {
				$out[] = $last[$key];
			}
		}
		$document['paragraphs'] = $out;
		return $document;
	}

	public function syncParagraphsFromEditor(array $document, array $editorParas): array {
		$document = $this->dedupeParagraphsById($document);
		$byId = [];
		foreach ($document['paragraphs'] ?? [] as $p) {
			if (!empty($p['id'])) {
				$byId[$p['id']] = $p;
			}
		}
		$next = [];
		$nextIds = [];
		foreach ($editorParas as $ep) {
			if (!is_array($ep)) {
				continue;
			}
			$id = (string) ($ep['id'] ?? '');
			if ($id === '') {
				continue;
			}
			$plain = (string) ($ep['plain'] ?? '');
			$markers = $this->normalizeEditorMarkers($ep);
			$epType = (string) ($ep['type'] ?? '');
			if ($epType === 'table' || (isset($byId[$id]) && ($byId[$id]['type'] ?? '') === 'table') || !empty($ep['rows'])) {
				$rows = isset($ep['rows']) && is_array($ep['rows']) ? $ep['rows'] : (($byId[$id]['rows'] ?? []) ?: []);
				$tp = isset($byId[$id]) ? $byId[$id] : [
					'id' => $id,
					'runs' => [],
					'styleId' => null,
					'headingLevel' => null,
					'centered' => false,
					'image' => null,
					'footnoteRefs' => [],
				];
				$tp['type'] = 'table';
				$tp['rows'] = $rows;
				$tp['plain'] = $plain !== '' ? $plain : implode(' | ', array_map(function ($r) {
					return is_array($r) ? implode(' | ', $r) : (string) $r;
				}, $rows));
				$tp['sfbPreview'] = DocxParser::rowsToSfb($rows, false);
				$tp['manualMarker'] = $markers['manualMarker'];
				$tp['blockMarker'] = $markers['blockMarker'];
				$tp['blockId'] = $markers['blockId'];
				$tp['blocks'] = $markers['blocks'];
				if (!isset($tp['applied']) || !is_array($tp['applied'])) {
					$tp['applied'] = [];
				}
				if (!empty($ep['applied']['table']) || $epType === 'table') {
					$tp['applied']['table'] = true;
				}
				if (isset($nextIds[$id])) {
					$next[$nextIds[$id]] = $tp;
				} else {
					$nextIds[$id] = count($next);
					$next[] = $tp;
				}
				unset($byId[$id]);
				continue;
			}
			if (isset($byId[$id])) {
				$p = $byId[$id];
				// Image paras: never let editor chrome ("картинка · img1.jpg") wipe the image.
				$epImage = isset($ep['image']) ? (string) $ep['image'] : '';
				if ($epImage !== '') {
					$p['image'] = $epImage;
				}
				$imgName = (string) ($p['image'] ?? '');
				if ($imgName !== '' && $this->isImagePlaceholderPlain($plain, $imgName)) {
					$p['plain'] = '';
					$p['runs'] = [];
					if (!isset($p['applied']) || !is_array($p['applied'])) {
						$p['applied'] = [];
					}
					if (!empty($ep['applied']['image'])) {
						$p['applied']['image'] = true;
					}
					if (array_key_exists('imageAlt', $ep)) {
						$p['imageAlt'] = (string) ($ep['imageAlt'] ?? '');
					}
					if (array_key_exists('imageCaption', $ep)) {
						$p['imageCaption'] = (string) ($ep['imageCaption'] ?? '');
					}
					if (array_key_exists('imageFloat', $ep)) {
						$fl = strtolower(trim((string) ($ep['imageFloat'] ?? '')));
						$p['imageFloat'] = ($fl === 'left' || $fl === 'right') ? $fl : '';
					}
					$p['manualMarker'] = $markers['manualMarker'];
					$p['blockMarker'] = $markers['blockMarker'];
					$p['blockId'] = $markers['blockId'];
					$p['blocks'] = $markers['blocks'];
					$this->syncAppliedFromLineMarker($p);
					if (isset($nextIds[$id])) {
						$next[$nextIds[$id]] = $p;
					} else {
						$nextIds[$id] = count($next);
						$next[] = $p;
					}
					unset($byId[$id]);
					continue;
				}
				$oldPlain = (string) ($p['plain'] ?? '');
				$joinedRuns = '';
				foreach ($p['runs'] ?? [] as $run) {
					if (!empty($run['sfb'])) {
						$joinedRuns .= (string) $run['sfb'];
					} else {
						$joinedRuns .= (string) ($run['text'] ?? '');
					}
				}
				$sameContent = $this->plainEqual($plain, $oldPlain)
					|| $this->plainEqual($plain, $joinedRuns)
					|| $this->plainEqual($plain, preg_replace('/\{[^}]+\}/', '', $joinedRuns) ?? '');
				if (!$sameContent) {
					$p['plain'] = $plain;
					// Real edit — collapse to one run (findings for this para may be stale)
					$p['runs'] = [[
						'text' => $plain,
						'flags' => [
							'bold' => false,
							'italic' => false,
							'underline' => false,
							'strike' => false,
							'sup' => false,
							'sub' => false,
						],
					]];
				} elseif ($plain !== $oldPlain) {
					// Whitespace / nbsp only — keep runs, refresh plain
					$p['plain'] = $oldPlain !== '' ? $oldPlain : $plain;
				}
				$p['manualMarker'] = $markers['manualMarker'];
				$p['blockMarker'] = $markers['blockMarker'];
				$p['blockId'] = $markers['blockId'];
				$p['blocks'] = $markers['blocks'];
				$this->syncAppliedFromLineMarker($p);
				if (isset($nextIds[$id])) {
					$next[$nextIds[$id]] = $p;
				} else {
					$nextIds[$id] = count($next);
					$next[] = $p;
				}
				unset($byId[$id]);
			} else {
				$np = [
					'id' => $id,
					'type' => 'paragraph',
					'plain' => $plain,
					'runs' => [[
						'text' => $plain,
						'flags' => [
							'bold' => false,
							'italic' => false,
							'underline' => false,
							'strike' => false,
							'sup' => false,
							'sub' => false,
						],
					]],
					'styleId' => null,
					'headingLevel' => null,
					'centered' => false,
					'image' => null,
					'footnoteRefs' => [],
					'manualMarker' => $markers['manualMarker'],
					'blockMarker' => $markers['blockMarker'],
					'blockId' => $markers['blockId'],
					'blocks' => $markers['blocks'],
					'applied' => [],
				];
				$this->syncAppliedFromLineMarker($np);
				if (isset($nextIds[$id])) {
					$next[$nextIds[$id]] = $np;
				} else {
					$nextIds[$id] = count($next);
					$next[] = $np;
				}
			}
		}
		$document['paragraphs'] = $next;
		return $document;
	}

	/**
	 * Keep applied.heading / centered in sync with the editor's line marker.
	 * Otherwise rebuildText (e.g. after footnotes) restores the old auto level and
	 * the user's >/>>/@ changes look “unsaved”.
	 */
	private function syncAppliedFromLineMarker(array &$p): void {
		if (!isset($p['applied']) || !is_array($p['applied'])) {
			$p['applied'] = [];
		}
		$m = $p['manualMarker'] ?? null;
		if (is_string($m) && preg_match('/^(>{1,5})$/', $m, $mm)) {
			$level = strlen($mm[1]);
			$p['applied']['heading'] = ['level' => $level];
			$p['headingLevel'] = $level;
			unset($p['applied']['centered']);
			return;
		}
		// Any other line marker (or cleared) must win over stale auto heading/center
		if ($m === null || $m === '' || preg_match('/^[|#@!N]$|^@@$|^Fline$/', (string) $m) || $m === 'F') {
			unset($p['applied']['heading']);
			if ($m === null || $m === '' || ($m !== '>' && !preg_match('/^>{1,5}$/', (string) $m))) {
				// keep centered only if marker is still the centered “>” — already handled above
				unset($p['applied']['centered']);
			}
		}
	}

	/**
	 * Split legacy single manualMarker into line + block fields.
	 * Supports nested blocks: blocks = [{mk,id}, …] outer → inner.
	 *
	 * @param array $ep
	 * @return array{manualMarker:?string,blockMarker:?string,blockId:?string,blocks:array}
	 */
	private function normalizeEditorMarkers(array $ep): array {
		$marker = $ep['manualMarker'] ?? null;
		if ($marker === '') {
			$marker = null;
		}
		$blockMarker = $ep['blockMarker'] ?? null;
		if ($blockMarker === '') {
			$blockMarker = null;
		}
		$blockId = $ep['blockId'] ?? null;
		if ($blockId === '') {
			$blockId = null;
		}
		if (!empty($ep['fline']) && ($marker === 'F' || $marker === 'Fline')) {
			$marker = 'Fline';
		}
		if ($marker !== null && preg_match('/^[ACDEFIPMTS]$/', $marker)) {
			if ($blockMarker === null) {
				$blockMarker = $marker;
			}
			$marker = null;
		}

		$blocks = [];
		if (!empty($ep['blocks']) && is_array($ep['blocks'])) {
			foreach ($ep['blocks'] as $b) {
				if (!is_array($b)) {
					continue;
				}
				$mk = $b['mk'] ?? $b['marker'] ?? $b['blockMarker'] ?? null;
				$id = $b['id'] ?? $b['blockId'] ?? null;
				if (!is_string($mk) || !preg_match('/^[ACDEFIPMTS]$/', $mk)) {
					continue;
				}
				if (!is_string($id) || $id === '') {
					$id = 'b-' . ($ep['id'] ?? uniqid('p', true)) . '-' . $mk;
				}
				$blocks[] = ['mk' => $mk, 'id' => $id];
			}
		}
		if (!$blocks && $blockMarker !== null && preg_match('/^[ACDEFIPMTS]$/', $blockMarker)) {
			if ($blockId === null || $blockId === '') {
				$blockId = 'b-' . ($ep['id'] ?? uniqid('p', true));
			}
			$blocks[] = ['mk' => $blockMarker, 'id' => $blockId];
		}
		if ($blocks) {
			$blockMarker = $blocks[0]['mk'];
			$blockId = $blocks[0]['id'];
		} else {
			$blockMarker = null;
			$blockId = null;
		}
		return [
			'manualMarker' => $marker,
			'blockMarker' => $blockMarker,
			'blockId' => $blockId,
			'blocks' => $blocks,
		];
	}

	/** @return array<int, array{mk:string,id:string}> */
	private function paraBlocks(array $p): array {
		$norm = $this->normalizeEditorMarkers([
			'id' => $p['id'] ?? '',
			'manualMarker' => $p['manualMarker'] ?? null,
			'blockMarker' => $p['blockMarker'] ?? null,
			'blockId' => $p['blockId'] ?? null,
			'blocks' => $p['blocks'] ?? null,
			'fline' => !empty($p['fline']),
		]);
		return $norm['blocks'];
	}

	public function documentToSfb(array $document): string {
		$lines = [];
		$paras = $document['paragraphs'] ?? [];
		$n = count($paras);

		for ($i = 0; $i < $n; $i++) {
			$p = $paras[$i];
			$norm = $this->normalizeEditorMarkers([
				'id' => $p['id'] ?? ('p' . $i),
				'manualMarker' => $p['manualMarker'] ?? null,
				'blockMarker' => $p['blockMarker'] ?? null,
				'blockId' => $p['blockId'] ?? null,
				'fline' => !empty($p['fline']),
			]);
			$p['manualMarker'] = $norm['manualMarker'];
			$p['blockMarker'] = $norm['blockMarker'];
			$p['blockId'] = $norm['blockId'];

			$type = $p['type'] ?? 'paragraph';
			if ($type === 'table') {
				$rows = $p['rows'] ?? [];
				if (!empty($p['applied']['table']) || !empty($p['manualMarker']) || !empty($p['blockMarker'])) {
					$block = DocxParser::rowsToSfb($rows, false);
					foreach (explode("\n", $block) as $tl) {
						$lines[] = $tl;
					}
				} else {
					// not yet converted — leave a readable placeholder for editing
					foreach ($rows as $row) {
						$lines[] = "\t" . implode(' | ', $row);
					}
				}
				continue;
			}

			$plain = $p['plain'] ?? '';
			$body = $this->renderRuns($p);

			if (!empty($p['image'])) {
				// Chitanka: "\t{img:file.jpg}" (+ optional |alt|#caption|-left|-right)
				if (!empty($p['applied']['image'])) {
					$lines[] = $this->formatImageSfbMarker($p);
					continue;
				}
				// Still pending — keep editable placeholder (ignore editor chrome text)
				if ($this->isImagePlaceholderPlain($body, $p['image'])
					|| $this->isImagePlaceholderPlain($plain, $p['image'])
				) {
					$lines[] = "\t[картинка: " . $p['image'] . ']';
					continue;
				}
			}

			// Blocks first — keeps @/> inside C>…C$ and skips spacer rows that would tear the block.
			$blockMk = $p['blockMarker'] ?? null;
			$blockId = $p['blockId'] ?? null;
			if ($blockMk !== null && $blockMk !== '' && preg_match('/^[ACDEFIPMTS]$/', $blockMk)) {
				$group = [$p];
				if ($blockId) {
					while ($i + 1 < $n) {
						$np = $paras[$i + 1];
						$nn = $this->normalizeEditorMarkers([
							'id' => $np['id'] ?? ('p' . ($i + 1)),
							'manualMarker' => $np['manualMarker'] ?? null,
							'blockMarker' => $np['blockMarker'] ?? null,
							'blockId' => $np['blockId'] ?? null,
							'blocks' => $np['blocks'] ?? null,
						]);
						if (($nn['blockId'] ?? null) === $blockId && ($nn['blockMarker'] ?? null) === $blockMk) {
							$np['manualMarker'] = $nn['manualMarker'];
							$np['blockMarker'] = $nn['blockMarker'];
							$np['blockId'] = $nn['blockId'];
							$paras[$i + 1] = $np;
							$i++;
							$group[] = $np;
							continue;
						}
						// Spacer rows without block attrs between same-block members must not close the block
						if ($this->isBlankParagraph($np)) {
							$k = $i + 2;
							while ($k < $n && $this->isBlankParagraph($paras[$k])) {
								$k++;
							}
							if ($k < $n) {
								$nk = $this->normalizeEditorMarkers([
									'id' => $paras[$k]['id'] ?? ('p' . $k),
									'manualMarker' => $paras[$k]['manualMarker'] ?? null,
									'blockMarker' => $paras[$k]['blockMarker'] ?? null,
									'blockId' => $paras[$k]['blockId'] ?? null,
									'blocks' => $paras[$k]['blocks'] ?? null,
								]);
								if (($nk['blockId'] ?? null) === $blockId && ($nk['blockMarker'] ?? null) === $blockMk) {
									// Skip spacers (no blank lines inside X>…X$)
									$i = $k - 1;
									continue;
								}
							}
						}
						break;
					}
				}
				$lines[] = $blockMk . '>';
				foreach ($group as $gp) {
					if ($this->isBlankParagraph($gp)) {
						continue;
					}
					$innerBody = $this->ensureFootnoteMarksInBody($gp, ltrim($this->renderRuns($gp)));
					$innerLine = $this->formatBlockInnerLineWithBody($gp, $innerBody);
					if (trim($innerLine) === '') {
						continue;
					}
					$lines[] = $innerLine;
					foreach ($this->footnoteBodyLines($gp) as $fnLine) {
						$lines[] = "\t" . $fnLine;
					}
				}
				$lines[] = $blockMk . '$';
				continue;
			}

			// Editor line markers win over stale applied.heading/centered (save must keep >/>>/@).
			$manual = $p['manualMarker'] ?? null;
			if ($manual !== null && $manual !== '') {
				$body = $this->ensureFootnoteMarksInBody($p, $body);
				$noteLines = $this->footnoteBodyLines($p);
				if ($manual === 'Fline') {
					$lines[] = "F\t" . ltrim($body);
					foreach ($noteLines as $fnLine) {
						$lines[] = "\t" . $fnLine;
					}
					continue;
				}
				// N = пиеса · ремарка/дидаскалия (едноредов; не е в официалното docs/sfb)
				if (preg_match('/^[|#!>@N]$|^@@$|^>{1,5}$/', $manual)) {
					$lines[] = $manual . "\t" . ltrim($body);
					foreach ($noteLines as $fnLine) {
						$lines[] = "\t" . $fnLine;
					}
					continue;
				}
				if ($manual[0] === '{') {
					$code = trim($manual, '{}');
					$lines[] = "\t{" . $code . '}' . trim($body) . '{/' . $code . '}';
					foreach ($noteLines as $fnLine) {
						$lines[] = "\t" . $fnLine;
					}
					continue;
				}
			}

			if (!empty($p['applied']['heading'])) {
				$level = (int) ($p['applied']['heading']['level'] ?? $p['headingLevel'] ?? 1);
				$marker = str_repeat('>', max(1, min(5, $level)));
				$body = $this->ensureFootnoteMarksInBody($p, $this->stripInlineStrong($plain));
				$lines[] = $marker . "\t" . $body;
				foreach ($this->footnoteBodyLines($p) as $fnLine) {
					$lines[] = "\t" . $fnLine;
				}
				continue;
			}
			if (!empty($p['applied']['centered'])) {
				$body = $this->ensureFootnoteMarksInBody($p, $this->stripInlineStrong($plain));
				$lines[] = ">\t" . $body;
				foreach ($this->footnoteBodyLines($p) as $fnLine) {
					$lines[] = "\t" . $fnLine;
				}
				continue;
			}

			if (trim($body) === '' && empty($p['footnoteRefs'])) {
				$lines[] = '';
				continue;
			}

			$body = $this->ensureFootnoteMarksInBody($p, $body);
			$noteLines = $this->footnoteBodyLines($p);

			$body = ltrim($body, "\t");
			$lines[] = "\t" . $body;
			// Footnote bodies stick to the paragraph — no blank line above/below
			foreach ($noteLines as $fnLine) {
				$lines[] = "\t" . $fnLine;
			}
		}

		$text = implode("\n", $lines);
		// Keep up to 2 blank lines (before sections / plot breaks)
		$text = preg_replace("/\n{4,}/", "\n\n\n", $text);
		// Never leave trailing spaces (Mandor / sfb-check)
		$text = preg_replace('/[ \t\x{00A0}]+$/um', '', $text);
		return rtrim($text) . "\n";
	}

	/** One content line inside X>…X$ (may carry its own single-line marker). */
	private function formatBlockInnerLine(array $p): string {
		return $this->formatBlockInnerLineWithBody($p, ltrim($this->renderRuns($p)));
	}

	private function formatBlockInnerLineWithBody(array $p, string $body): string {
		$body = ltrim($body);
		$manual = $p['manualMarker'] ?? null;
		if ($manual === 'Fline') {
			return "F\t" . $body;
		}
		if ($manual !== null && $manual !== '' && preg_match('/^[|#!>@N]$|^@@$|^>{1,5}$/', $manual)) {
			return $manual . "\t" . $body;
		}
		if (trim($body) === '') {
			return '';
		}
		return "\t" . $body;
	}

	/** Ensure [1] placeholders → * / *1 when footnotes are applied. */
	private function ensureFootnoteMarksInBody(array $p, string $body): string {
		if (empty($p['applied']['footnotes']) || empty($p['footnoteRefs'])) {
			return $body;
		}
		$refs = $this->parser->assignSfbFootnoteMarks($p['footnoteRefs']);
		foreach ($refs as $i => $fn) {
			$placeholder = (string) ($fn['placeholder'] ?? ('[' . ($i + 1) . ']'));
			$sfbMark = (string) ($fn['mark'] ?? '*');
			if ($placeholder !== '' && mb_strpos($body, $placeholder) !== false) {
				$body = str_replace($placeholder, $sfbMark, $body);
			} elseif (mb_strpos($body, $sfbMark) === false) {
				// Macro InsertAfter — if mark missing, append at end of body
				$body = $this->replaceFootnotePlaceholder($body, (string) ($i + 1), $sfbMark);
			}
		}
		return $body;
	}

	private function applyOne(array &$document, array $finding): void {
		$paraIndex = [];
		foreach ($document['paragraphs'] as $i => $p) {
			if (!empty($p['id'])) {
				$paraIndex[$p['id']] = $i;
			}
		}
		$this->applyOneIndexed($document, $paraIndex, $finding);
	}

	/** @param array<string,int> $paraIndex */
	private function applyOneIndexed(array &$document, array $paraIndex, array $finding): ?string {
		$paraId = (string) ($finding['paraId'] ?? '');
		if ($paraId === '' || !isset($paraIndex[$paraId])) {
			return null;
		}
		$kind = $finding['kind'] ?? '';
		$p = &$document['paragraphs'][$paraIndex[$paraId]];
		if (!isset($p['applied']) || !is_array($p['applied'])) {
			$p['applied'] = [];
		}
		switch ($kind) {
			case 'heading':
				$level = (int) ($finding['meta']['level'] ?? $p['headingLevel'] ?? 1);
				$level = max(1, min(5, $level));
				$p['applied']['heading'] = ['level' => $level];
				// So Word editor badges / refresh show the section marker
				$p['manualMarker'] = str_repeat('>', $level);
				break;
			case 'centered':
				$p['applied']['centered'] = true;
				$p['manualMarker'] = '>';
				break;
			case 'image':
				$p['applied']['image'] = true;
				break;
			case 'table':
				$p['applied']['table'] = true;
				break;
			case 'episode':
				$level = (int) ($finding['meta']['level'] ?? 2);
				$level = max(1, min(5, $level));
				$p['applied']['heading'] = ['level' => $level];
				$p['headingLevel'] = $level;
				$p['manualMarker'] = str_repeat('>', $level);
				break;
			case 'epref':
				$from = (string) ($finding['meta']['from'] ?? $finding['fragment'] ?? '');
				$to = (string) ($finding['meta']['to'] ?? $finding['toSfb'] ?? '');
				$epNum = (string) ($finding['meta']['episode'] ?? '');
				if ($from !== '' && $to !== '' && $from !== $to
					&& !$this->paraAlreadyHasEpisodeHash($p, $epNum, $to)
				) {
					$this->replacePlainInPara($p, $from, $to);
				}
				$p['applied']['epref'] = true;
				break;
			case 'footnote':
				$this->applyFootnotesToParagraph($p);
				break;
			case 'italic':
			case 'bold':
			case 'strike':
			case 'sup':
			case 'sub':
				$this->applyInlineRunFinding($p, $finding, $kind);
				break;
			case 'underline':
				// No dedicated SFB marker — acknowledge so the queue moves on
				break;
		}
		unset($p);
		return $paraId;
	}

	/**
	 * ConvertFootnotesToSFB: replace [1] placeholders with * / *1 in the paragraph
	 * and mark footnotes applied so documentToSfb emits [* …] on the next line.
	 */
	public function applyFootnotesToParagraph(array &$p): void {
		$refs = $p['footnoteRefs'] ?? [];
		if ($refs) {
			$refs = $this->parser->assignSfbFootnoteMarks($refs);
			$p['footnoteRefs'] = $refs;
			foreach ($refs as $i => $fn) {
				$placeholder = (string) ($fn['placeholder'] ?? ('[' . ($i + 1) . ']'));
				$sfbMark = (string) ($fn['mark'] ?? '*');
				$this->replacePlainInPara($p, $placeholder, $sfbMark);
			}
		}
		$p['applied']['footnotes'] = true;
	}

	public function hasAppliedFootnotes(array $document): bool {
		foreach ($document['paragraphs'] ?? [] as $p) {
			if (!empty($p['applied']['footnotes']) && !empty($p['footnoteRefs'])) {
				return true;
			}
		}
		return false;
	}

	/** @return string[] SFB lines for footnote bodies (without leading tab) */
	public function footnoteBodyLines(array $p): array {
		if (empty($p['applied']['footnotes']) || empty($p['footnoteRefs'])) {
			return [];
		}
		$refs = $this->parser->assignSfbFootnoteMarks($p['footnoteRefs']);
		$lines = [];
		foreach ($refs as $fn) {
			$mark = (string) ($fn['mark'] ?? '*');
			$noteText = $this->escapeSfbSpecials(trim((string) ($fn['text'] ?? '')));
			$lines[] = '[' . $mark . ($noteText !== '' ? ' ' . $noteText : '') . ']';
		}
		return $lines;
	}

	private function replacePlainInPara(array &$p, string $needle, string $replacement): void {
		if ($needle === '' || $needle === $replacement) {
			return;
		}
		// Already done (idempotent) — prevents ##320 / doubled phrases on re-apply.
		$probe = (string) ($p['plain'] ?? '');
		if ($probe === '' && !empty($p['runs'])) {
			$probe = $this->plainFromRuns($p['runs']);
		}
		if ($probe !== '' && mb_strpos($probe, $replacement) !== false) {
			return;
		}
		$replaced = false;
		if (!empty($p['runs']) && is_array($p['runs'])) {
			foreach ($p['runs'] as &$run) {
				if (isset($run['text']) && $run['text'] !== '' && mb_strpos((string) $run['text'], $needle) !== false) {
					// One occurrence per run — avoid cascading ## if needle ⊆ replacement
					$run['text'] = preg_replace(
						'/' . preg_quote($needle, '/') . '/u',
						$replacement,
						(string) $run['text'],
						1
					);
					$replaced = true;
				}
				if (!empty($run['sfb']) && mb_strpos((string) $run['sfb'], $needle) !== false) {
					$run['sfb'] = preg_replace(
						'/' . preg_quote($needle, '/') . '/u',
						$replacement,
						(string) $run['sfb'],
						1
					);
					$replaced = true;
				}
				if (!empty($run['isNoteMark'])) {
					$run['flags'] = [
						'bold' => false, 'italic' => false, 'underline' => false,
						'strike' => false, 'sup' => false, 'sub' => false,
					];
				}
			}
			unset($run);
			if ($replaced) {
				$p['plain'] = $this->plainFromRuns($p['runs']);
				return;
			}
			// Needle spans Word runs — join plain text only (never sfb+text, that duplicates).
			$joined = $this->plainFromRuns($p['runs']);
			if ($joined === '') {
				$joined = (string) ($p['plain'] ?? '');
			}
			if ($joined !== '' && mb_strpos($joined, $needle) !== false) {
				$newJoined = preg_replace(
					'/' . preg_quote($needle, '/') . '/u',
					$replacement,
					$joined,
					1
				);
				$p['runs'] = [[
					'text' => $newJoined,
					'flags' => [
						'bold' => false, 'italic' => false, 'underline' => false,
						'strike' => false, 'sup' => false, 'sub' => false,
					],
				]];
				$p['plain'] = $newJoined;
				return;
			}
		}
		$plain = (string) ($p['plain'] ?? '');
		if ($plain !== '' && mb_strpos($plain, $needle) !== false) {
			$p['plain'] = preg_replace(
				'/' . preg_quote($needle, '/') . '/u',
				$replacement,
				$plain,
				1
			);
		}
	}

	private function renderRuns(array $p): string {
		if (empty($p['runs'])) {
			return $p['plain'] ?? '';
		}
		$out = '';
		foreach ($p['runs'] as $run) {
			if (!empty($run['sfb'])) {
				$out .= $run['sfb'];
				continue;
			}
			// Keep \* from import/editor as-is — literal star, not a footnote mark
			$out .= $run['text'] ?? '';
		}
		return $out;
	}

	/**
	 * Escape bare * → \* while keeping already-escaped sequences.
	 * Same idea as Text::escapeForSfb / SfbConverter (`\*` → literal *).
	 */
	private function escapeSfbSpecials(string $s): string {
		if ($s === '' || strpos($s, '*') === false) {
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

	private function replaceFootnotePlaceholder(string $body, string $wordMark, string $sfbMark): string {
		$candidates = [];
		if ($wordMark !== '') {
			$candidates[] = '[' . $wordMark . ']';
		}
		$candidates[] = '[' . ltrim($sfbMark, '*') . ']';
		$candidates[] = $sfbMark;
		foreach ($candidates as $needle) {
			if ($needle === '' || $needle === $sfbMark) {
				if ($needle === $sfbMark && mb_strpos($body, $sfbMark) !== false) {
					return $body;
				}
				continue;
			}
			$pos = mb_strpos($body, $needle);
			if ($pos !== false) {
				return mb_substr($body, 0, $pos) . $sfbMark . mb_substr($body, $pos + mb_strlen($needle));
			}
		}
		return rtrim($body) . $sfbMark;
	}

	private function plainEqual(string $a, string $b): bool {
		$norm = function (string $s): string {
			$s = str_replace(["\xc2\xa0", "\xC2\xA0"], ' ', $s);
			$s = preg_replace('/[ \t]+/u', ' ', $s) ?? $s;
			return trim($s);
		};
		return $norm($a) === $norm($b);
	}

	/**
	 * Apply inline finding using run indexes when possible; otherwise fragment/toSfb fallback.
	 *
	 * @param array $p
	 * @param array $finding
	 */
	private function applyInlineRunFinding(array &$p, array $finding, string $kind): void {
		$code = $finding['meta']['code'] ?? $this->codeForKind($kind);
		$flagKey = $kind === 'italic' ? 'italic' : ($kind === 'bold' ? 'bold' : $kind);
		$ri = $finding['runIndex'] ?? null;
		$riEnd = $finding['runIndexEnd'] ?? $ri;
		$fragment = (string) ($finding['fragment'] ?? '');
		$toSfb = (string) ($finding['toSfb'] ?? '');
		if ($toSfb === '' && $fragment !== '') {
			$toSfb = $this->parser->previewInlineMarker($fragment, $code);
		}

		if ($ri !== null && isset($p['runs'][$ri])) {
			$joined = '';
			$wantItalic = ($kind === 'italic');
			$wantBold = ($kind === 'bold');
			$existingSfb = (string) ($p['runs'][$ri]['sfb'] ?? '');
			if ($existingSfb !== '') {
				if ($this->parser->sfbHasItalic($existingSfb)) {
					$wantItalic = true;
				}
				if ($this->parser->sfbHasBold($existingSfb)) {
					$wantBold = true;
				}
			}
			for ($k = (int) $ri; $k <= (int) $riEnd; $k++) {
				if (!isset($p['runs'][$k])) {
					continue;
				}
				if (!empty($p['runs'][$k]['flags']['italic'])) {
					$wantItalic = true;
				}
				if (!empty($p['runs'][$k]['flags']['bold'])) {
					$wantBold = true;
				}
				$joined .= $p['runs'][$k]['text'] ?? '';
				if ($k > $ri) {
					$p['runs'][$k]['text'] = '';
					$p['runs'][$k]['sfb'] = '';
				}
			}
			if ($joined === '' && $fragment !== '') {
				$joined = $fragment;
			}
			if ($joined === '' && $existingSfb !== '') {
				$joined = $this->parser->unwrapEmphasis($existingSfb);
			}
			$prefix = '';
			$suffix = '';
			// Peel leading/trailing em-dash out of the italic/bold span → "— _Word_ —"
			if (preg_match('/^([-\x{2013}\x{2014}])\s*(.*)$/us', $joined, $dm)) {
				$prefix = $dm[1] . ' ';
				$joined = $dm[2];
			}
			if (preg_match('/^(.*?)([-\x{2013}\x{2014}])\s*$/us', $joined, $dm)) {
				$joined = rtrim($dm[1]);
				$suffix = ' ' . $dm[2];
			}
			$joined = preg_replace('/^\s+/u', '', $joined) ?? $joined;
			$joined = $this->parser->unwrapEmphasis($joined);
			// Emphasis (e/s): keep both when the span is bold+italic — never let the
			// second finding overwrite the first with only _ or only __.
			if ($kind === 'italic' || $kind === 'bold') {
				$marked = $this->parser->emphasisSfb($joined, $wantItalic, $wantBold);
				for ($k = (int) $ri; $k <= (int) $riEnd; $k++) {
					if (!isset($p['runs'][$k])) {
						continue;
					}
					if ($wantItalic) {
						$p['runs'][$k]['flags']['italic'] = false;
					}
					if ($wantBold) {
						$p['runs'][$k]['flags']['bold'] = false;
					}
				}
			} else {
				$p['runs'][$ri]['flags'][$flagKey] = false;
				$marked = $this->parser->previewInlineMarker($joined, $code);
				for ($k = (int) $ri; $k <= (int) $riEnd; $k++) {
					if (isset($p['runs'][$k])) {
						$p['runs'][$k]['flags'][$flagKey] = false;
					}
				}
			}
			$p['runs'][$ri]['sfb'] = $prefix . $marked . $suffix;
			$p['runs'][$ri]['text'] = ($prefix !== '' ? rtrim($prefix) . ($joined !== '' ? ' ' : '') : '')
				. $joined
				. ($suffix !== '' ? ' ' . trim($suffix) : '');
			$p['plain'] = $this->plainFromRuns($p['runs']);
			return;
		}

		// Runs were collapsed / reindexed — wrap first occurrence of the fragment
		if ($fragment === '') {
			return;
		}
		$joined = '';
		foreach ($p['runs'] ?? [] as $run) {
			if (!empty($run['sfb'])) {
				$joined .= (string) $run['sfb'];
			} else {
				$joined .= (string) ($run['text'] ?? '');
			}
		}
		if ($joined === '') {
			$joined = (string) ($p['plain'] ?? '');
		}
		$pos = mb_strpos($joined, $fragment, 0, 'UTF-8');
		if ($pos === false) {
			return;
		}
		$before = mb_substr($joined, 0, $pos, 'UTF-8');
		$after = mb_substr($joined, $pos + mb_strlen($fragment, 'UTF-8'), null, 'UTF-8');
		$inner = $fragment;
		if (preg_match('/^([-\x{2013}\x{2014}])\s*(.*)$/us', $inner, $dm)) {
			$before .= $dm[1] . (preg_match('/\s$/u', $before) ? '' : ' ');
			$inner = $dm[2];
		}
		if (preg_match('/^(.*?)([-\x{2013}\x{2014}])\s*$/us', $inner, $dm)) {
			$inner = rtrim($dm[1]);
			$after = $dm[2] . (preg_match('/^\s/u', $after) ? '' : ' ') . $after;
		}
		// Closing marker glued to a following dash outside the fragment: _text_—
		if ($after !== '' && preg_match('/^([-\x{2013}\x{2014}])/u', $after) && !preg_match('/\s$/u', $inner === '' ? $before : '')) {
			// space will be ensured by normalizeSpeechMarkers / optimizeModifiers
		}
		$inner = preg_replace('/^\s+/u', '', $inner) ?? $inner;
		$inner = $this->parser->unwrapEmphasis($inner);
		$wantItalic = ($kind === 'italic') || $this->parser->sfbHasItalic($joined);
		$wantBold = ($kind === 'bold') || $this->parser->sfbHasBold($joined);
		if ($kind === 'italic' || $kind === 'bold') {
			$marked = $this->parser->emphasisSfb($inner, $wantItalic, $wantBold);
		} else {
			$marked = $this->parser->previewInlineMarker($inner, $code);
		}
		$p['runs'] = [];
		if ($before !== '') {
			$p['runs'][] = ['text' => $before, 'flags' => [
				'bold' => false, 'italic' => false, 'underline' => false,
				'strike' => false, 'sup' => false, 'sub' => false,
			]];
		}
		$p['runs'][] = [
			'text' => $inner,
			'sfb' => $marked,
			'flags' => [
				'bold' => false, 'italic' => false, 'underline' => false,
				'strike' => false, 'sup' => false, 'sub' => false,
			],
		];
		if ($after !== '') {
			$p['runs'][] = ['text' => $after, 'flags' => [
				'bold' => false, 'italic' => false, 'underline' => false,
				'strike' => false, 'sup' => false, 'sub' => false,
			]];
		}
		$p['plain'] = $before . $inner . $after;
	}

	/** @param array $runs */
	private function plainFromRuns(array $runs): string {
		$out = '';
		foreach ($runs as $run) {
			$out .= (string) ($run['text'] ?? '');
		}
		return $out;
	}

	private function codeForKind(string $kind): string {
		$map = [
			'italic' => 'e',
			'bold' => 's',
			'strike' => 'del',
			'sup' => 'sup',
			'sub' => 'sub',
		];
		return $map[$kind] ?? 'e';
	}

	private function stripInlineStrong(string $plain): string {
		$t = trim($plain);
		$t = preg_replace('/^\{s\}(.*?)\{\/s\}$/u', '$1', $t);
		$t = preg_replace('/^__(.*)__$/u', '$1', $t);
		return trim($t);
	}

	/**
	 * Accents → only short _ / __. Convert every {e}/{s} (incl. mid-word);
	 * glue/collision leftovers are the checker's job.
	 */
	public function optimizeModifiers(string $text): string {
		// Combined / collision → __
		$next = preg_replace('/\{s\}\{e\}([^\n]+?)\{\/e\}\{\/s\}/u', '__$1__', $text);
		if ($next !== null) {
			$text = $next;
		}
		$next = preg_replace('/\{e\}\{s\}([^\n]+?)\{\/s\}\{\/e\}/u', '__$1__', $text);
		if ($next !== null) {
			$text = $next;
		}
		$next = preg_replace('/\{s\}_([^\n]+?)_\{\/s\}/u', '__$1__', $text);
		if ($next !== null) {
			$text = $next;
		}
		$next = preg_replace('/\{e\}__([^\n]+?)__\{\/e\}/u', '__$1__', $text);
		if ($next !== null) {
			$text = $next;
		}
		$next = preg_replace('/(?<!_)___([^\n]+?)___(?!_)/u', '__$1__', $text);
		if ($next !== null) {
			$text = $next;
		}

		// ALL remaining {e}…{/e} / {s}…{/s} → _ / __ (no mid-word exception)
		$next = preg_replace_callback('/\{e\}([^\n]*?)\{\/e\}/u', function ($m) {
			$inner = $m[1];
			if (preg_match('/^__(.*)__$/us', $inner, $im) || preg_match('/^_(.*)_$/us', $inner, $im)) {
				$inner = $im[1];
			}
			return '_' . $inner . '_';
		}, $text);
		if ($next !== null) {
			$text = $next;
		}
		$next = preg_replace_callback('/\{s\}([^\n]*?)\{\/s\}/u', function ($m) {
			$inner = $m[1];
			if (preg_match('/^__(.*)__$/us', $inner, $im) || preg_match('/^_(.*)_$/us', $inner, $im)) {
				$inner = $im[1];
			}
			return '__' . $inner . '__';
		}, $text);
		if ($next !== null) {
			$text = $next;
		}

		return $text;
	}

	/**
	 * Direct speech spacing around short _ / __ only (no {e}/{s} inventing).
	 */
	public function normalizeSpeechMarkers(string $text): string {
		$dash = '[-\x{2013}\x{2014}]';

		// No space between tab and speech dash: "\t —" → "\t—"
		$text = preg_replace('/^\t +(' . $dash . ')/um', "\t$1", $text);

		// Marker before speech dash at line start: _— → — _
		$text = preg_replace('/^(\t?)(_{1,2})\s*(' . $dash . ')\s*/um', '$1$3 $2', $text);

		// Dash glued to opening marker: —_Word → — _Word
		$text = preg_replace('/(' . $dash . ')(_{1,2})/u', '$1 $2', $text);

		// Closing marker glued to following dash: _— → _ —
		$text = preg_replace('/(_{1,2})(' . $dash . ')/u', '$1 $2', $text);

		// Space after short opener after speech dash: — _ Word → — _Word
		$text = preg_replace('/(' . $dash . '\s*)(_{1,2})(\s+)(?=[\p{L}\p{N}])/u', '$1$2', $text);

		// Collapse "—   _" → "— _"
		$text = preg_replace('/(' . $dash . ')\s{2,}(_{1,2})/u', '$1 $2', $text);

		// Orphan "_" after speech dash: — _Phrase! — → — _Phrase!_ —
		$text = preg_replace(
			'/(' . $dash . ' )_([^_\n]+?)(?=\s*' . $dash . '|\s*$)/u',
			'$1_$2_',
			$text
		);

		return preg_replace('/[ \t\x{00A0}]+$/um', '', $text) ?? $text;
	}

	/**
	 * Raw text from paragraphs without applying findings (initial preview).
	 */
	public function initialText(array $document): string {
		$lines = [];
		foreach ($document['paragraphs'] as $p) {
			if (($p['type'] ?? '') === 'table') {
				foreach ($p['rows'] ?? [] as $row) {
					$lines[] = "\t" . implode("\t", $row);
				}
				continue;
			}
			if (!empty($p['image']) && $this->isImagePlaceholderPlain((string) ($p['plain'] ?? ''), $p['image'])) {
				$lines[] = "\t[картинка: " . $p['image'] . ']';
				continue;
			}
			$plain = $p['plain'] ?? '';
			if ($plain === '') {
				$lines[] = '';
			} else {
				$lines[] = "\t" . ltrim($plain, "\t");
			}
		}
		return rtrim(implode("\n", $lines)) . "\n";
	}
}
