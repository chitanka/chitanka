<?php namespace App\Controller;

use App\Service\Sfb\DocxParser;
use App\Service\Sfb\NomenclatureLoader;
use App\Service\Sfb\SfbChecker;
use App\Service\Sfb\SfbFormatter;
use App\Service\Sfb\SfbInfoBuilder;
use App\Service\Sfb\SfbReplacer;
use App\Service\Sfb\SfbSessionStore;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

class SfbEditorController extends Controller {

	/** Disable HTTP cache for this tool */
	protected $responseAge = 0;

	private $store;
	private $parser;
	private $formatter;
	private $infoBuilder;
	private $checker;
	private $noms;
	private $replacer;

	public function __construct(
		\App\Persistence\UserRepository $userRepository,
		SfbSessionStore $store,
		DocxParser $parser,
		SfbFormatter $formatter,
		SfbInfoBuilder $infoBuilder,
		SfbChecker $checker,
		NomenclatureLoader $noms,
		SfbReplacer $replacer
	) {
		parent::__construct($userRepository);
		$this->store = $store;
		$this->parser = $parser;
		$this->formatter = $formatter;
		$this->infoBuilder = $infoBuilder;
		$this->checker = $checker;
		$this->noms = $noms;
		$this->replacer = $replacer;
	}

	public function indexAction() {
		return [
			'_cache' => 0,
			'title' => 'Обработка на SFB',
			'subtitle' => 'временен файл · не се записва в база',
			'css_extra' => [],
			'noms' => $this->noms->all(),
			'sfb_routes' => [
				'upload' => $this->generateUrl('sfb_editor_upload'),
				'session' => $this->generateUrl('sfb_editor_session'),
				'apply' => $this->generateUrl('sfb_editor_apply'),
				'marker' => $this->generateUrl('sfb_editor_marker'),
				'text' => $this->generateUrl('sfb_editor_text'),
				'info' => $this->generateUrl('sfb_editor_info'),
				'check' => $this->generateUrl('sfb_editor_check'),
				'checkResolve' => $this->generateUrl('sfb_editor_check_resolve'),
				'download' => $this->generateUrl('sfb_editor_download'),
				'downloadZip' => $this->generateUrl('sfb_editor_download_zip'),
				'reset' => $this->generateUrl('sfb_editor_reset'),
				'noms' => $this->generateUrl('sfb_editor_noms'),
				'replace' => $this->generateUrl('sfb_editor_replace'),
				'preview' => $this->generateUrl('sfb_editor_preview'),
				'sandbox' => $this->generateUrl('sandbox'),
			],
		];
	}

	/**
	 * Same conversion as SandboxController — HTML as in Моята библиотека / пясъчника.
	 */
	public function previewAction(Request $request, SessionInterface $session): JsonResponse {
		$id = $this->requireSession($session);
		if ($id instanceof JsonResponse) {
			return $id;
		}
		$data = $this->jsonBody($request);
		$content = isset($data['content']) ? (string) $data['content'] : '';
		$content = str_replace(["\r\n", "\r"], "\n", $content);
		if (trim($content) === '') {
			return new JsonResponse(['ok' => false, 'error' => 'Няма текст за преглед.'], 400);
		}
		$meta = $this->store->readMeta($id) ?: [];
		$isGamebook = !empty($data['gamebook']) || (($meta['mode'] ?? '') === 'gamebook');
		$imageDir = $this->store->imagesDir($id);
		try {
			// Mirror SandboxController::indexAction exactly
			$converter = new \Sfblib\SfbToHtmlConverter($content, $imageDir);
			if ($isGamebook) {
				$converter->addRegExpPattern('/#(\d+)/', '<a href="#l-$1" class="ep" title="Към епизод $1">$1</a>');
			}
			$html = $converter->convert()->getContent();
		} catch (\Throwable $e) {
			return new JsonResponse(['ok' => false, 'error' => $e->getMessage()], 500);
		}
		return new JsonResponse([
			'ok' => true,
			'html' => $html,
			'gamebook' => $isGamebook,
			'content' => $content,
			'image_dir' => $imageDir,
		]);
	}

	public function replaceAction(Request $request, SessionInterface $session): JsonResponse {
		$id = $this->requireSession($session);
		if ($id instanceof JsonResponse) {
			return $id;
		}
		$this->ensureMetaAlive($id);
		$data = $this->jsonBody($request);
		$action = $data['action'] ?? '';
		$this->ensureTextFresh($id);
		$text = array_key_exists('text', $data) ? (string) $data['text'] : $this->store->readText($id);
		try {
			$text = $this->replacer->apply($text, $action);
		} catch (\InvalidArgumentException $e) {
			return new JsonResponse(['ok' => false, 'error' => $e->getMessage()], 400);
		}
		$this->store->writeText($id, $text);
		// Keep Word-view paragraphs in sync (иначе ѝ→й / празни редове изглеждат „без ефект“)
		$document = $this->store->readDocument($id);
		if ($document) {
			if (in_array($action, ['blank_lines', 'blanks', 'blank_single', 'single_blank'], true)) {
				$document = $this->replacer->rebuildParagraphsForBlankLines($document, $text);
				$this->store->writeDocument($id, $document);
				// Round-trip through formatter so footnote lines don't desync Word↔SFB
				// and section gaps stick after the next →SFB / save.
				$text = $this->formatter->rebuildText($document);
				if (in_array($action, ['blank_lines', 'blanks'], true)) {
					$text = $this->replacer->normalizeBlankLines($text, true);
					$document = $this->replacer->rebuildParagraphsForBlankLines($document, $text);
				}
				$this->store->writeText($id, $text);
				$this->store->writeDocument($id, $document);
			} else {
				$document = $this->replacer->applyToDocument($document, $action);
				$this->store->writeDocument($id, $document);
			}
		}
		return new JsonResponse([
			'ok' => true,
			'action' => $action,
			'session' => $this->payloadAfterReplace($id),
		]);
	}

	public function nomsAction(): JsonResponse {
		return new JsonResponse($this->noms->all());
	}

	public function sessionAction(SessionInterface $session): JsonResponse {
		$id = $this->store->currentId($session);
		if (!$id) {
			return new JsonResponse(['ok' => true, 'session' => null]);
		}
		return new JsonResponse(['ok' => true, 'session' => $this->payload($id)]);
	}

	public function uploadAction(Request $request, SessionInterface $session): JsonResponse {
		$file = $request->files->get('file');
		$mode = $request->request->get('mode', 'single');
		if (!in_array($mode, ['single', 'multi', 'gamebook'], true)) {
			$mode = 'single';
		}
		if (!$file) {
			return new JsonResponse(['ok' => false, 'error' => 'Липсва файл.'], 400);
		}

		$origName = $file->getClientOriginalName() ?: 'upload';
		$ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
		if (!in_array($ext, ['docx', 'txt', 'sfb'], true)) {
			return new JsonResponse(['ok' => false, 'error' => 'Позволени са .docx, .txt или .sfb.'], 400);
		}

		try {
			if ($ext === 'docx') {
				$id = $this->store->create($session, [
					'mode' => $mode,
					'kind' => 'word',
					'fileName' => $origName,
					'formatted' => false,
				]);
				$tmp = $file->getPathname();
				$parsed = $this->parser->parseFile($tmp, $this->store->imagesDir($id));
				$document = ['paragraphs' => $parsed['paragraphs']];
				$findings = $parsed['findings'];
				if ($mode === 'gamebook') {
					$gb = $this->parser->gamebookFindings($parsed['paragraphs']);
					if ($gb) {
						$epParas = [];
						foreach ($gb as $g) {
							if (($g['kind'] ?? '') === 'episode' && !empty($g['paraId'])) {
								$epParas[$g['paraId']] = true;
							}
						}
						// Drop competing heading findings for the same episode number paras
						if ($epParas) {
							$findings = array_values(array_filter($findings, function ($f) use ($epParas) {
								return !(($f['kind'] ?? '') === 'heading' && isset($epParas[$f['paraId'] ?? '']));
							}));
						}
						$findings = array_merge($findings, $gb);
						foreach ($findings as $i => &$f) {
							$f['id'] = 'f' . $i;
						}
						unset($f);
					}
				}
				$text = $this->formatter->initialText($document);
				$this->store->writeDocument($id, $document);
				$this->store->writeText($id, $text);
				$this->store->updateMeta($id, [
					'findings' => $findings,
					'imageFiles' => $parsed['imageFiles'],
				]);
			} else {
				$raw = file_get_contents($file->getPathname());
				if ($raw === false) {
					return new JsonResponse(['ok' => false, 'error' => 'Неуспешно четене на файла.'], 400);
				}
				if (strncmp($raw, "\xEF\xBB\xBF", 3) === 0) {
					$raw = substr($raw, 3);
				}
				// Prefer UTF-8; attempt Windows-1251 fallback for old files
				if (!mb_check_encoding($raw, 'UTF-8')) {
					$conv = @mb_convert_encoding($raw, 'UTF-8', 'Windows-1251');
					$raw = $conv !== false ? $conv : $raw;
				}
				$id = $this->store->create($session, [
					'mode' => $mode,
					'kind' => 'txt',
					'fileName' => $origName,
					'formatted' => true, // txt has no Word doc — format apply needs paragraphs
					'infoApplied' => false,
				]);
				$this->store->writeText($id, $raw);
				// Scanned/plain gamebook leftovers surface as check suggestions (#N?)
			}
		} catch (\Throwable $e) {
			return new JsonResponse(['ok' => false, 'error' => $e->getMessage()], 500);
		}

		return new JsonResponse(['ok' => true, 'session' => $this->payload($id)]);
	}

	public function applyAction(Request $request, SessionInterface $session): JsonResponse {
		$id = $this->requireSession($session);
		if ($id instanceof JsonResponse) {
			return $id;
		}
		$data = $this->jsonBody($request);
		$mode = $data['mode'] ?? 'apply'; // apply | skip | apply_rest | apply_all
		$ids = $data['ids'] ?? [];
		if (!is_array($ids)) {
			$ids = [$ids];
		}

		$meta = $this->store->readMeta($id) ?: [];
		$findings = $meta['findings'] ?? [];

		// Skip: only flip finding status — no document read/write
		if ($mode === 'skip') {
			$idSet = array_fill_keys($ids, true);
			$changed = [];
			foreach ($findings as &$f) {
				if (!isset($idSet[$f['id'] ?? ''])) {
					continue;
				}
				$f['status'] = 'skipped';
				$changed[] = $f;
			}
			unset($f);
			$meta['findings'] = $findings;
			$meta['formatted'] = $this->noPendingAuto($findings) || !empty($data['forceFormatted']);
			$this->store->writeMeta($id, $meta);
			return new JsonResponse([
				'ok' => true,
				'session' => [
					'id' => $id,
					'mode' => $meta['mode'] ?? 'single',
					'kind' => $meta['kind'] ?? 'txt',
					'fileName' => $meta['fileName'] ?? '',
					'formatted' => !empty($meta['formatted']),
					'findings' => $changed,
					'findingsPartial' => true,
					'findCounts' => $this->countFindings($findings),
					'paragraphsPartial' => true,
					'paragraphs' => [],
					'textOmitted' => true,
					'keepClientMeta' => true,
				],
			]);
		}

		$document = $this->store->readDocument($id);
		if (!$document) {
			return new JsonResponse(['ok' => false, 'error' => 'Няма разпарсен документ (само Word).'], 400);
		}

		if ($mode === 'apply_all') {
			$result = $this->formatter->applyAllAuto($document, $findings);
		} else {
			$result = $this->formatter->applyFindings($document, $findings, $ids, $mode);
		}

		if (!empty($result['documentDirty'])) {
			$this->store->writeDocument($id, $result['document']);
		}
		if ($result['text'] !== null) {
			$this->store->writeText($id, $result['text']);
			$meta['textStale'] = false;
		} elseif (!empty($result['textStale'])) {
			$meta['textStale'] = true;
		}
		$meta['findings'] = $result['findings'];
		$meta['formatted'] = $this->noPendingAuto($result['findings']) || !empty($data['forceFormatted']);
		$this->store->writeMeta($id, $meta);

		$touched = $result['touchedParaIds'] ?? [];
		if ($mode === 'apply') {
			return new JsonResponse([
				'ok' => true,
				'session' => $this->payloadLightFrom(
					$id,
					$meta,
					$result['document'],
					$touched,
					$result['changedFindings'] ?? []
				),
			]);
		}
		return new JsonResponse([
			'ok' => true,
			'session' => $this->payload($id),
		]);
	}

	public function markerAction(Request $request, SessionInterface $session): JsonResponse {
		$id = $this->requireSession($session);
		if ($id instanceof JsonResponse) {
			return $id;
		}
		$data = $this->jsonBody($request);
		$paraId = $data['paraId'] ?? '';
		$marker = $data['marker'] ?? null;
		if ($marker === '') {
			$marker = null;
		}
		$document = $this->store->readDocument($id);
		if (!$document) {
			return new JsonResponse(['ok' => false, 'error' => 'Няма документ.'], 400);
		}
		$result = $this->formatter->setManualMarker($document, $paraId, $marker);
		$this->store->writeDocument($id, $result['document']);
		$this->store->writeText($id, $result['text']);
		return new JsonResponse(['ok' => true, 'session' => $this->payload($id)]);
	}

	public function textAction(Request $request, SessionInterface $session): JsonResponse {
		$id = $this->requireSession($session);
		if ($id instanceof JsonResponse) {
			return $id;
		}
		$data = $this->jsonBody($request);

		// Rebuild SFB from document (markers live in document.json; text.sfb can lag)
		if (!empty($data['refresh'])) {
			$document = $this->store->readDocument($id);
			if ($document) {
				$before = count($document['paragraphs'] ?? []);
				$document = $this->formatter->dedupeParagraphsById($document);
				$after = count($document['paragraphs'] ?? []);
				$this->store->writeDocument($id, $document);
				$textFresh = $this->formatter->rebuildText($document);
				$this->store->writeText($id, $textFresh);
				$this->store->updateMeta($id, [
					'textStale' => false,
					'dedupeDropped' => max(0, $before - $after),
				]);
			} else {
				$this->ensureTextFresh($id);
			}
			$meta = $this->store->readMeta($id) ?: [];
			$text = $this->store->readText($id);
			$session = [
				'id' => $id,
				'mode' => $meta['mode'] ?? 'single',
				'kind' => $meta['kind'] ?? 'txt',
				'fileName' => $meta['fileName'] ?? '',
				'formatted' => !empty($meta['formatted']),
				'text' => $text,
				'findCounts' => $this->countFindings($meta['findings'] ?? []),
				'findingsPartial' => true,
				'keepClientMeta' => true,
				'dedupeDropped' => (int) ($meta['dedupeDropped'] ?? 0),
			];
			// Full Word reload for the editor (after replace / stale DOM)
			if (!empty($data['withEditor'])) {
				$document = $this->store->readDocument($id);
				$session['paragraphs'] = $document['paragraphs'] ?? [];
				$session['paragraphsPartial'] = false;
			} else {
				$session['paragraphsPartial'] = true;
				$session['paragraphs'] = [];
				$session['textOmitted'] = false;
			}
			return new JsonResponse(['ok' => true, 'session' => $session]);
		}

		$text = $data['text'] ?? null;
		if ($text === null) {
			return new JsonResponse(['ok' => false, 'error' => 'Липсва text.'], 400);
		}
		// Refuse accidental wipe: empty client text must not erase a real book
		$existing = $this->store->readText($id);
		if (trim((string) $text) === '' && trim($existing) !== '') {
			return new JsonResponse([
				'ok' => false,
				'error' => 'Празен текст — записът е отказан, за да не се изтрие документът.',
			], 400);
		}
		// Sync Word-view paragraphs into the parsed document so later apply/skip
		// does not rebuild from a stale original and wipe edits.
		// Client textFromWordView() is already SFB — skip expensive documentToSfb here.
		if (!empty($data['paragraphs']) && is_array($data['paragraphs'])) {
			$document = $this->store->readDocument($id);
			if ($document) {
				$document = $this->formatter->syncParagraphsFromEditor($document, $data['paragraphs']);
				// Re-assert footnote marks in paras (editor may still show [1])
				foreach ($document['paragraphs'] as &$dp) {
					if (!empty($dp['applied']['footnotes']) && !empty($dp['footnoteRefs'])) {
						$this->formatter->applyFootnotesToParagraph($dp);
					}
				}
				unset($dp);
				$this->store->writeDocument($id, $document);
				// Full save / footnotes: rebuild from document (markers + [*…] bodies).
				// Light autosave: trust client text — rebuild on every keystroke freezes large books.
				if (empty($data['light']) || $this->formatter->hasAppliedFootnotes($document)) {
					$text = $this->formatter->rebuildText($document);
				}
			}
		}
		// Light save skips rebuild — still collapse {s}{e}… (MyLib glued-{e} critical)
		$text = $this->formatter->normalizeSpeechMarkers(
			$this->formatter->optimizeModifiers((string) $text)
		);
		$this->store->writeText($id, $text);
		$metaPatch = ['textStale' => false];
		if (!empty($data['markFormatted'])) {
			$metaPatch['formatted'] = true;
		}
		$this->store->updateMeta($id, $metaPatch);
		// Silent autosave / pre-apply sync: don't dump the whole book back
		if (!empty($data['light'])) {
			return new JsonResponse(['ok' => true, 'session' => $this->payloadAck($id)]);
		}
		return new JsonResponse(['ok' => true, 'session' => $this->payload($id)]);
	}

	public function infoAction(Request $request, SessionInterface $session): JsonResponse {
		$id = $this->requireSession($session);
		if ($id instanceof JsonResponse) {
			return $id;
		}
		$data = $this->jsonBody($request);
		$fields = $data['fields'] ?? [];
		if (!is_array($fields)) {
			$fields = [];
		}
		$credit = $data['credit'] ?? 'Сканиране, корекция и форматиране:';
		$smallBlock = !empty($data['smallBlock']);
		$smallFields = $data['smallFields'] ?? [];
		$metaNow = $this->store->readMeta($id) ?: [];
		// Gamebook mode → $type=gamebook is mandatory in the info block
		if (($metaNow['mode'] ?? '') === 'gamebook') {
			$fields['type'] = 'gamebook';
			if (is_array($smallFields)) {
				$smallFields['type'] = 'gamebook';
			}
		}

		$this->ensureTextFresh($id);
		$text = $this->store->readText($id);
		$text = $this->infoBuilder->applyBigBlockToText($text, $fields, $credit);

		// Optional small block: stored for multi mode; insertion after each work is manual/later
		$metaPatch = [
			'infoApplied' => true,
			'formatted' => true,
			'smallBlock' => $smallBlock,
			'infoFields' => $fields,
			'infoCredit' => $credit,
			'smallFields' => $smallFields,
		];
		if ($smallBlock) {
			$metaPatch['smallBlockPreview'] = $this->infoBuilder->buildSmallBlock($smallFields);
		}

		$this->store->writeText($id, $text);
		$this->store->updateMeta($id, $metaPatch);

		return new JsonResponse([
			'ok' => true,
			'infoPreview' => $this->infoBuilder->buildBigBlock($fields, $credit),
			// No paragraphs dump — check/info screens only need text + flags
			'session' => $this->payloadTextOnly($id),
		]);
	}

	public function checkAction(Request $request, SessionInterface $session): JsonResponse {
		$id = $this->requireSession($session);
		if ($id instanceof JsonResponse) {
			return $id;
		}
		$this->ensureMetaAlive($id);
		$data = $this->jsonBody($request);
		// Always collapse accidental duplicate paragraph ids before check
		// (raced Word renders used to leave plain + marked copies in SFB).
		$document = $this->store->readDocument($id);
		if ($document) {
			$before = count($document['paragraphs'] ?? []);
			$document = $this->formatter->dedupeParagraphsById($document);
			$after = count($document['paragraphs'] ?? []);
			if ($after < $before) {
				$this->store->writeDocument($id, $document);
				$this->store->writeText($id, $this->formatter->rebuildText($document));
				$this->store->updateMeta($id, [
					'textStale' => false,
					'dedupeDropped' => $before - $after,
				]);
			}
		}
		// Client may push the check-view textarea so deliberate messes are actually checked
		if (isset($data['text']) && is_string($data['text']) && $data['text'] !== '') {
			$this->store->writeText($id, $data['text']);
			$this->store->updateMeta($id, ['textStale' => false]);
		} else {
			$this->ensureTextFresh($id);
		}
		$meta = $this->store->readMeta($id);
		$text = $this->store->readText($id);
		// Collapse legacy {s}{e}… / {s}_…_ before MyLib glue checks
		$fixed = $this->formatter->normalizeSpeechMarkers(
			$this->formatter->optimizeModifiers((string) $text)
		);
		if ($fixed !== $text) {
			$this->store->writeText($id, $fixed);
			$text = $fixed;
		}
		$issues = $this->checker->check($text, $meta ?: []);
		$gbMap = $this->checker->getLastGamebookMap();
		$metaPatch = ['issues' => $issues];
		if ($gbMap) {
			$metaPatch['gamebookMap'] = $gbMap;
		}
		$this->store->updateMeta($id, $metaPatch);
		$payload = [
			'ok' => true,
			'issues' => $issues,
			'session' => $this->payloadTextOnly($id),
		];
		if ($gbMap) {
			$payload['gamebookMap'] = $gbMap;
		}
		$res = new JsonResponse($payload);
		// Bad bytes in a hit must not break the whole check response
		$res->setEncodingOptions(JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
		return $res;
	}

	/** meta.json was sometimes wiped to 0 bytes when json_encode failed on bad UTF-8. */
	private function ensureMetaAlive(string $id): void {
		$meta = $this->store->readMeta($id);
		if (is_array($meta) && !empty($meta['id'])) {
			return;
		}
		$this->store->updateMeta($id, [
			'id' => $id,
			'mode' => is_array($meta) && !empty($meta['mode']) ? $meta['mode'] : 'multi',
			'kind' => is_array($meta) && !empty($meta['kind']) ? $meta['kind'] : 'txt',
			'fileName' => is_array($meta) && !empty($meta['fileName']) ? $meta['fileName'] : '',
			'formatted' => true,
			'issues' => [],
			'findings' => [],
		]);
	}

	public function checkResolveAction(Request $request, SessionInterface $session): JsonResponse {
		$id = $this->requireSession($session);
		if ($id instanceof JsonResponse) {
			return $id;
		}
		$data = $this->jsonBody($request);
		$issueId = $data['id'] ?? '';
		$action = $data['action'] ?? 'skip'; // skip | apply
		$newSnippet = $data['text'] ?? null;
		$clientNeedle = isset($data['needle']) && is_string($data['needle']) ? $data['needle'] : '';

		$meta = $this->store->readMeta($id);
		$issues = $meta['issues'] ?? [];
		$applied = false;
		$needleUsed = '';

		foreach ($issues as &$issue) {
			if (($issue['id'] ?? '') !== $issueId) {
				continue;
			}
			if ($action === 'apply' && $newSnippet !== null) {
				$text = $this->store->readText($id);
				$replaceWith = (string) $newSnippet;
				// Client sends the short window it showed in the edit box (not a whole chapter)
				$needle = $clientNeedle;
				if ($needle === '' || strpos($text, $needle) === false) {
					$needle = (string) ($issue['mark'] ?? '');
				}
				if ($needle === '' || strpos($text, $needle) === false) {
					$needle = (string) ($issue['hit'] ?? '');
				}
				if ($needle === '' || strpos($text, $needle) === false) {
					$needle = (string) ($issue['snippet'] ?? '');
				}
				if ($needle !== '' && strpos($text, $needle) !== false) {
					$pos = strpos($text, $needle);
					$text = substr($text, 0, $pos) . $replaceWith . substr($text, $pos + strlen($needle));
					$this->store->writeText($id, $text);
					$applied = true;
					$needleUsed = $needle;
				}
			}
			$issue['status'] = $action === 'apply' ? 'fixed' : 'skipped';
			break;
		}
		unset($issue);

		$this->store->updateMeta($id, ['issues' => $issues]);
		// Light ack — do NOT ship the whole book + all issues back on every Запиши
		return new JsonResponse([
			'ok' => true,
			'issueId' => $issueId,
			'status' => $action === 'apply' ? 'fixed' : 'skipped',
			'applied' => $applied,
			'needle' => $needleUsed,
			'session' => [
				'id' => $id,
				'textOmitted' => true,
				'issuesPartial' => true,
				'keepClientMeta' => true,
			],
		]);
	}

	public function downloadAction(SessionInterface $session): Response {
		$id = $this->store->currentId($session);
		if (!$id) {
			return new Response('Няма активна сесия.', 404);
		}
		$this->ensureTextFresh($id);
		$meta = $this->store->readMeta($id);
		$bytes = $this->store->textBytesNoBom($id);
		$name = $this->downloadBaseName($meta) . '.txt';

		// Wipe is NOT done on download — user may continue; cleanup on reset / expiry / new upload
		$response = new Response($bytes);
		$response->headers->set('Content-Type', 'text/plain; charset=UTF-8');
		$response->headers->set('Content-Disposition', $this->disposition($name));
		$response->headers->set('X-Content-Type-Options', 'nosniff');
		return $response;
	}

	public function downloadZipAction(SessionInterface $session): Response {
		$id = $this->store->currentId($session);
		if (!$id) {
			return new Response('Няма активна сесия.', 404);
		}
		$this->ensureTextFresh($id);
		$meta = $this->store->readMeta($id);
		$base = $this->downloadBaseName($meta);
		$zipPath = $this->store->path($id, $base . '.zip');

		$zip = new \ZipArchive();
		if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
			return new Response('Неуспешен zip.', 500);
		}
		$zip->addFromString($base . '.txt', $this->store->textBytesNoBom($id));
		$imgDir = $this->store->imagesDir($id);
		foreach (glob($imgDir . '/*') ?: [] as $img) {
			$zip->addFile($img, basename($img));
		}
		$zip->close();

		$response = new BinaryFileResponse($zipPath);
		$response->setContentDisposition(
			ResponseHeaderBag::DISPOSITION_ATTACHMENT,
			$base . '.zip'
		);
		return $response;
	}

	public function resetAction(SessionInterface $session): JsonResponse {
		$this->store->destroyCurrent($session);
		$this->store->purgeExpired();
		return new JsonResponse(['ok' => true, 'session' => null]);
	}

	private function requireSession(SessionInterface $session) {
		$id = $this->store->currentId($session);
		if (!$id) {
			return new JsonResponse(['ok' => false, 'error' => 'Няма активна сесия. Качи файл.'], 400);
		}
		return $id;
	}

	/** Rebuild SFB text from document if one-by-one applies left it stale. */
	private function ensureTextFresh(string $id): void {
		$meta = $this->store->readMeta($id) ?: [];
		if (empty($meta['textStale'])) {
			return;
		}
		$document = $this->store->readDocument($id);
		if (!$document) {
			$this->store->updateMeta($id, ['textStale' => false]);
			return;
		}
		$document = $this->formatter->dedupeParagraphsById($document);
		$this->store->writeDocument($id, $document);
		$text = $this->formatter->rebuildText($document);
		$this->store->writeText($id, $text);
		$this->store->updateMeta($id, ['textStale' => false]);
	}

	private function payload(string $id): array {
		$meta = $this->store->readMeta($id) ?: [];
		$document = $this->store->readDocument($id);
		return [
			'id' => $id,
			'mode' => $meta['mode'] ?? 'single',
			'kind' => $meta['kind'] ?? 'txt',
			'fileName' => $meta['fileName'] ?? '',
			'formatted' => !empty($meta['formatted']),
			'infoApplied' => !empty($meta['infoApplied']),
			'smallBlock' => $meta['smallBlock'] ?? true,
			'findings' => $meta['findings'] ?? [],
			'issues' => $meta['issues'] ?? [],
			'imageFiles' => $meta['imageFiles'] ?? [],
			'infoFields' => $meta['infoFields'] ?? [],
			'infoCredit' => $meta['infoCredit'] ?? 'Сканиране, корекция и форматиране:',
			'smallFields' => $meta['smallFields'] ?? [],
			'smallBlockPreview' => $meta['smallBlockPreview'] ?? '',
			'text' => $this->store->readText($id),
			'paragraphs' => $document['paragraphs'] ?? [],
			'findCounts' => $this->countFindings($meta['findings'] ?? []),
		];
	}

	/**
	 * Replace/case bulk: paragraphs + text only.
	 * Keep findings/issues/info on the client — dumping them again freezes large books.
	 */
	private function payloadAfterReplace(string $id): array {
		$meta = $this->store->readMeta($id) ?: [];
		$document = $this->store->readDocument($id);
		return [
			'id' => $id,
			'mode' => $meta['mode'] ?? 'single',
			'kind' => $meta['kind'] ?? 'txt',
			'fileName' => $meta['fileName'] ?? '',
			'formatted' => !empty($meta['formatted']),
			'text' => $this->store->readText($id),
			'paragraphs' => $document['paragraphs'] ?? [],
			'findCounts' => $this->countFindings($meta['findings'] ?? []),
			'keepClientMeta' => true,
		];
	}

	/** Minimal session ack after silent sync (client keeps its Word DOM + findings). */
	private function payloadAck(string $id): array {
		$meta = $this->store->readMeta($id) ?: [];
		return [
			'id' => $id,
			'mode' => $meta['mode'] ?? 'single',
			'kind' => $meta['kind'] ?? 'txt',
			'fileName' => $meta['fileName'] ?? '',
			'formatted' => !empty($meta['formatted']),
			'findCounts' => $this->countFindings($meta['findings'] ?? []),
			'textOmitted' => true,
			'paragraphsPartial' => true,
			'paragraphs' => [],
			'findingsPartial' => true,
			// omit findings — empty list must never wipe the client queue
			'keepClientMeta' => true,
		];
	}

	/**
	 * Info/check screens: full text + issues/flags, no paragraphs dump
	 * (shipping 8k paragraphs freezes the check popup).
	 */
	private function payloadTextOnly(string $id): array {
		$meta = $this->store->readMeta($id) ?: [];
		return [
			'id' => $id,
			'mode' => $meta['mode'] ?? 'single',
			'kind' => $meta['kind'] ?? 'txt',
			'fileName' => $meta['fileName'] ?? '',
			'formatted' => !empty($meta['formatted']),
			'infoApplied' => !empty($meta['infoApplied']),
			'smallBlock' => $meta['smallBlock'] ?? true,
			'infoFields' => $meta['infoFields'] ?? [],
			'infoCredit' => $meta['infoCredit'] ?? 'Сканиране, корекция и форматиране:',
			'smallFields' => $meta['smallFields'] ?? [],
			'smallBlockPreview' => $meta['smallBlockPreview'] ?? '',
			'text' => $this->store->readText($id),
			'issues' => $meta['issues'] ?? [],
			'findCounts' => $this->countFindings($meta['findings'] ?? []),
			'paragraphsPartial' => true,
			'paragraphs' => [],
			'findingsPartial' => true,
			'keepClientMeta' => true,
		];
	}

	/**
	 * Fast apply/skip response: only changed findings + touched paragraphs.
	 * Uses in-memory document/meta — no second disk read.
	 *
	 * @param string[] $touchedParaIds
	 * @param array[]  $changedFindings
	 */
	private function payloadLightFrom(
		string $id,
		array $meta,
		array $document,
		array $touchedParaIds,
		array $changedFindings
	): array {
		$want = array_fill_keys($touchedParaIds, true);
		$partial = [];
		foreach ($document['paragraphs'] ?? [] as $p) {
			$pid = $p['id'] ?? '';
			if ($pid !== '' && isset($want[$pid])) {
				$partial[] = $p;
			}
		}
		return [
			'id' => $id,
			'mode' => $meta['mode'] ?? 'single',
			'kind' => $meta['kind'] ?? 'txt',
			'fileName' => $meta['fileName'] ?? '',
			'formatted' => !empty($meta['formatted']),
			'findings' => $changedFindings,
			'findingsPartial' => true,
			'findCounts' => $this->countFindings($meta['findings'] ?? []),
			'paragraphs' => $partial,
			'paragraphsPartial' => true,
			'textOmitted' => true,
		];
	}

	private function noPendingAuto(array $findings): bool {
		foreach ($findings as $f) {
			if (($f['status'] ?? '') === 'pending' && empty($f['manual'])) {
				return false;
			}
		}
		return true;
	}

	private function countFindings(array $findings): array {
		$total = count($findings);
		$pending = 0;
		$applied = 0;
		$manual = 0;
		foreach ($findings as $f) {
			if (!empty($f['manual'])) {
				$manual++;
			}
			$status = $f['status'] ?? 'pending';
			if ($status === 'pending') {
				$pending++;
			} elseif ($status === 'applied') {
				$applied++;
			}
		}
		return compact('total', 'pending', 'applied', 'manual');
	}

	private function jsonBody(Request $request): array {
		$content = $request->getContent();
		if ($content) {
			$data = json_decode($content, true);
			if (is_array($data)) {
				return $data;
			}
		}
		return $request->request->all();
	}

	private function downloadBaseName(?array $meta): string {
		$name = $meta['fileName'] ?? 'sfb';
		$base = pathinfo($name, PATHINFO_FILENAME) ?: 'sfb';
		$base = preg_replace('/[^\p{L}\p{N}\-_]+/u', '_', $base);
		return $base ?: 'sfb';
	}

	private function disposition(string $filename): string {
		$fallback = preg_replace('/[^\x20-\x7E]/', '_', $filename);
		return 'attachment; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode($filename);
	}
}
