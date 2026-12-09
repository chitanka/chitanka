/* global user_functions */
(function () {
	'use strict';

	function boot() {
		var root = document.getElementById('sfb-editor');
		if (!root || root.getAttribute('data-booted')) return;
		root.setAttribute('data-booted', '1');

		var routes = {};
		var noms = { languages: [], workTypes: [], categories: [], labels: [] };
		try { routes = JSON.parse(root.getAttribute('data-routes') || '{}'); } catch (e) {}
		try { noms = JSON.parse(root.getAttribute('data-noms') || '{}'); } catch (e) {}

		var NOM_LANG = noms.languages || [];
		var NOM_WORK = noms.workTypes || [];
		var NOM_CAT = noms.categories || [];
		var NOM_LABELS = noms.labels || [];
		var selectedLabels = {};

		var MODE_LABELS = {
			single: 'Една книга — едно произведение',
			multi: 'Една книга — много произведения',
			gamebook: 'Книга-игра'
		};
		// Mode-specific extras only — I>/I$ is already in the stage-banner (with <code>).
		var INFO_HINTS = {
			single: '',
			multi: 'Сборник: по желание — малък блок ($type / $year / $id) след всяко произведение.',
			gamebook: 'Книга-игра: препратки #номер. Типът в инфото е задължително gamebook ($type=gamebook).'
		};

		var state = {
			screen: 'mode',
			mode: null,
			session: null,
			selectedPid: null,
			checkedPids: {},
			anchorPid: null,
			oneByOneIdx: -1,
			issueIdx: -1,
			smallBlock: true,
			pendingFindings: [],
			wordDirty: false,
			savedRange: null,
			findFilter: 'pending',
			checkFilter: 'pending',
			checkListLimit: 80,
			activeFid: null,
			activeIssueId: null,
			viewFilter: 'all',
			viewFilterQ: '',
			sfbClickSync: false,
			sfbParaIndex: null,
			lastPreview: null,
			tableActiveCell: null,
			skipNextPickChangePid: null,
			_uiSelectedPid: null,
			_wordRenderGen: 0
		};

		var $ = function (sel, ctx) { return (ctx || document).querySelector(sel); };
		var $$ = function (sel, ctx) { return Array.prototype.slice.call((ctx || document).querySelectorAll(sel)); };

		function toast(msg) {
			var el = $('#sfb-toast');
			if (!el) return;
			el.textContent = msg;
			el.classList.add('is-visible');
			clearTimeout(toast._t);
			toast._t = setTimeout(function () { el.classList.remove('is-visible'); }, 2600);
		}

		/** Nested busy overlay — shows spinner while bulk work runs. */
		var busyDepth = 0;
		function busyStart(title, msg) {
			busyDepth++;
			var box = $('#sfb-busy');
			var t = $('#sfb-busy-title');
			var m = $('#sfb-busy-msg');
			if (t) t.textContent = title || 'Работи…';
			if (m) m.textContent = msg || 'Работи се…';
			if (box) box.hidden = false;
			document.body.classList.add('sfb-is-busy');
			root.classList.add('is-busy');
		}
		function busyEnd() {
			busyDepth = Math.max(0, busyDepth - 1);
			if (busyDepth > 0) return;
			var box = $('#sfb-busy');
			if (box) box.hidden = true;
			document.body.classList.remove('sfb-is-busy');
			root.classList.remove('is-busy');
		}
		/** Show spinner, let the browser paint, then run fn (sync or Promise). */
		function withBusy(title, msg, fn) {
			busyStart(title, msg);
			return new Promise(function (resolve) {
				setTimeout(resolve, 30);
			}).then(function () {
				return fn();
			}).then(function (result) {
				busyEnd();
				return result;
			}, function (err) {
				busyEnd();
				throw err;
			});
		}

		function esc(s) {
			return String(s == null ? '' : s)
				.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
				.replace(/"/g, '&quot;');
		}

		function api(url, opts) {
			opts = opts || {};
			var headers = opts.headers || {};
			if (!(opts.body instanceof FormData)) {
				headers['Content-Type'] = headers['Content-Type'] || 'application/json';
				if (opts.body && typeof opts.body === 'object') {
					opts.body = JSON.stringify(opts.body);
				}
			}
			opts.credentials = 'same-origin';
			opts.headers = headers;
			return fetch(url, opts).then(function (r) {
				return r.json().catch(function () {
					return { ok: false, error: 'Невалиден отговор (' + r.status + ')' };
				}).then(function (data) {
					if (!r.ok && !data.error) data.error = 'HTTP ' + r.status;
					data._status = r.status;
					return data;
				});
			});
		}

		function mergeSession(sess) {
			if (!sess) return;
			if (state.session && (sess.paragraphsPartial || sess.findingsPartial || sess.textOmitted)) {
				var cur = state.session;
				// Partial findings = patches only. Empty array must NOT wipe the queue.
				if (sess.findingsPartial) {
					if (Array.isArray(sess.findings) && sess.findings.length) {
						if (!cur.findings) cur.findings = [];
						var fIdx = {};
						cur.findings.forEach(function (f, i) {
							if (f && f.id != null) fIdx[f.id] = i;
						});
						sess.findings.forEach(function (f) {
							if (!f || f.id == null) return;
							if (fIdx[f.id] != null) cur.findings[fIdx[f.id]] = f;
							else cur.findings.push(f);
						});
					}
				} else if (Array.isArray(sess.findings) && sess.findings.length) {
					cur.findings = sess.findings;
				}
				// Check payload is also partial — always take issues when the server sent them
				if (Array.isArray(sess.issues)) {
					cur.issues = sess.issues;
				}
				cur.findCounts = sess.findCounts != null ? sess.findCounts : cur.findCounts;
				if (sess.formatted != null) cur.formatted = sess.formatted;
				if (sess.fileName) cur.fileName = sess.fileName;
				if (sess.text != null && !sess.textOmitted) cur.text = sess.text;
				if (sess.paragraphsPartial) {
					var byId = {};
					(cur.paragraphs || []).forEach(function (p, i) {
						if (p && p.id) byId[p.id] = i;
					});
					(sess.paragraphs || []).forEach(function (p) {
						if (!p || !p.id) return;
						if (byId[p.id] != null) cur.paragraphs[byId[p.id]] = p;
						else cur.paragraphs.push(p);
					});
				} else if (Array.isArray(sess.paragraphs) && sess.paragraphs.length) {
					cur.paragraphs = sess.paragraphs;
				}
				state.session = cur;
				return;
			}
			// Full payload — never drop findings/issues/info if the response omitted them
			if (state.session) {
				var prev = state.session;
				if (sess.findings == null) sess.findings = prev.findings;
				if (sess.findCounts == null) sess.findCounts = prev.findCounts;
				if (sess.issues == null) sess.issues = prev.issues;
				if (sess.infoFields == null) sess.infoFields = prev.infoFields;
				if (sess.infoCredit == null) sess.infoCredit = prev.infoCredit;
				if (sess.smallFields == null) sess.smallFields = prev.smallFields;
				if (sess.smallBlockPreview == null) sess.smallBlockPreview = prev.smallBlockPreview;
				if (sess.imageFiles == null) sess.imageFiles = prev.imageFiles;
				if (sess.infoApplied == null) sess.infoApplied = prev.infoApplied;
				if (sess.smallBlock == null) sess.smallBlock = prev.smallBlock;
				if ((sess.paragraphs == null || sess.paragraphs.length === 0) && prev.paragraphs) {
					sess.paragraphs = prev.paragraphs;
				}
				if ((sess.text == null || sess.text === '') && prev.text && sess.textOmitted !== false) {
					sess.text = prev.text;
				}
			}
			state.session = sess;
		}

		function setSession(sess, opts) {
			opts = opts || {};
			mergeSession(sess);
			updateChrome();
			var wordFocused = document.activeElement && document.activeElement.closest &&
				document.activeElement.closest('#word-view');
			// forcePatchWord: find Apply must update DOM even if a para still has focus
			var allowWord = opts.forcePatchWord || (!state.wordDirty && !wordFocused);
			if (!opts.keepWord && !opts.skipWordRender && allowWord) {
				if (sess && sess.paragraphsPartial && opts.patchWord) {
					patchWordParagraphs(sess.paragraphs || []);
				} else if (!(sess && sess.paragraphsPartial)) {
					renderWordView();
				}
			}
			if (!opts.skipFindList) renderFindList();
			if (!opts.skipSfbPreview && !(sess && sess.textOmitted)) renderSfbPreview();
			updateNavLocks();
		}

		/** Keep orange find-target on the active finding after a DOM patch. */
		function restoreFindTargetHighlight() {
			var fid = state.activeFid;
			var pid = state.selectedPid;
			if (fid) {
				var f = findingById(fid);
				if (f && f.paraId) pid = f.paraId;
			}
			$$('#word-view .para.is-find-target').forEach(function (p) {
				if (!pid || p.getAttribute('data-pid') !== pid) {
					p.classList.remove('is-find-target');
				}
			});
			if (!pid) return;
			var para = $('#word-view .para[data-pid="' + pid + '"]');
			if (para) {
				para.classList.add('is-selected', 'is-find-target');
			}
		}

		/** Update has-finding + badge count for one paragraph (after skip/apply). */
		function refreshParaFindingMarks(pid) {
			if (!pid) return;
			state._pendingByPara = pendingByPara();
			var el = $('#word-view .para[data-pid="' + pid + '"]');
			if (!el) return;
			var hits = state._pendingByPara[pid] || [];
			el.classList.toggle('has-finding', hits.length > 0);
			var badge = el.querySelector('.para-find-badge');
			if (hits.length) {
				if (!badge) {
					badge = document.createElement('button');
					badge.type = 'button';
					badge.className = 'para-find-badge';
					var body = el.querySelector('.para-body');
					if (body) el.insertBefore(badge, body);
					else el.appendChild(badge);
				}
				badge.textContent = String(hits.length);
				badge.setAttribute('data-jump-fid', hits[0].id);
				badge.title = 'Отвори първото намиране';
			} else if (badge && badge.parentNode) {
				badge.parentNode.removeChild(badge);
			}
		}

		/** Rebuild only the given paragraphs in the Word view (fast path after one apply). */
		function patchWordParagraphs(paras) {
			if (!paras || !paras.length || !state.session) return;
			state._pendingByPara = pendingByPara();
			var all = state.session.paragraphs || [];
			var indexById = {};
			all.forEach(function (p, i) { if (p && p.id) indexById[p.id] = i; });
			var activeFid = state.activeFid;
			var activePid = null;
			if (activeFid) {
				var af = findingById(activeFid);
				if (af) activePid = af.paraId || null;
			}
			paras.forEach(function (p) {
				if (!p || !p.id) return;
				normalizeParaMarkerFields(p);
				var idx = indexById[p.id];
				if (idx == null) return;
				var el = $('#word-view .para[data-pid="' + p.id + '"]');
				if (!el || !el.parentNode) return;
				var cls = ['para'];
				if (state.selectedPid === p.id) cls.push('is-selected');
				if (activePid && activePid === p.id) cls.push('is-find-target');
				if (state.checkedPids[p.id]) cls.push('is-checked');
				if (p.headingLevel === 1 || p.centered) cls.push('w-h1');
				if (p.headingLevel === 2) cls.push('w-h2');
				var meta = blockMetaForIndex(all, idx);
				var bodyHtml;
				if (p.type === 'table') {
					cls.push('w-table');
					bodyHtml = markerBadgesHtml(meta) + tableHtmlFromRows(p.rows || [], p.tableTitle || '');
				} else if (p.image) {
					cls.push('w-img');
					bodyHtml = markerBadgesHtml(meta) + imageParaBodyHtml(p);
				} else {
					bodyHtml = markerBadgesHtml(meta) + renderRunsHtml(p);
				}
				var wrap = document.createElement('div');
				var shell = paraShell(p.id, cls, bodyHtml, meta);
				if (p.type === 'table') {
					shell = shell.replace(' data-pid=', ' data-ptype="table" data-pid=');
					if (p.tableTitle) {
						shell = shell.replace(' data-ptype="table"', ' data-ptype="table" data-table-title="' + esc(p.tableTitle) + '"');
					}
				} else if (p.image) {
					shell = decorateImageParaShell(shell, p);
				}
				wrap.innerHTML = shell;
				el.parentNode.replaceChild(wrap.firstChild, el);
			});
			restoreFindTargetHighlight();
			updateParaSelUi();
			applyViewFilter();
		}

		function updateChrome() {
			var s = state.session;
			var shared = $('#shared-work');
			if (!s) {
				if (shared) shared.classList.remove('is-visible');
				return;
			}
			$('#file-name').textContent = s.fileName || '—';
			$('#file-kind').textContent = s.kind === 'word' ? 'Word' : 'txt';
			var st = $('#file-state');
			if (s.kind === 'txt') {
				st.textContent = 'SFB / продължение';
				st.className = 'sfb-pill sfb-pill-ok';
			} else if (s.formatted) {
				st.textContent = 'форматиран';
				st.className = 'sfb-pill sfb-pill-ok';
			} else {
				st.textContent = 'суров Word';
				st.className = 'sfb-pill sfb-pill-raw';
			}
			var fc = s.findCounts || {};
			$('#find-count').textContent = (fc.pending != null ? fc.pending : 0) + ' чакащи / ' + (fc.total || 0);
			$('#btn-download').href = routes.download || '#';
			$('#btn-download-zip').href = routes.downloadZip || '#';
		}

		function updateNavLocks() {
			var s = state.session;
			var has = !!s;
			var isWord = has && s.kind === 'word';
			var formatted = has && (s.formatted || s.kind === 'txt');
			$('#nav-format-item').classList.toggle('is-locked', !isWord);
			$('#nav-info-item').classList.toggle('is-locked', !(has && s.kind === 'word' && s.formatted));
			$('#nav-check-item').classList.toggle('is-locked', !formatted);
		}

		function setScreen(name) {
			if (name === 'file' && !state.mode) { toast('Първо избери режим.'); name = 'mode'; }
			if ((name === 'format' || name === 'info' || name === 'check') && !state.session) {
				toast(state.mode ? 'Първо избери файл.' : 'Първо режим, после файл.');
				name = state.mode ? 'file' : 'mode';
			}
			if (name === 'format' && state.session && state.session.kind === 'txt') {
				toast('txt няма форматиране — направо проверка.');
				name = 'check';
			}
			if (name === 'info' && state.session && !state.session.formatted && state.session.kind === 'word') {
				toast('Инфото е след форматирането — маркирай „Към етап 2“ когато си готов.');
			}
			state.screen = name;
			$$('.screen', root).forEach(function (el) {
				el.classList.toggle('is-active', el.id === 'screen-' + name);
			});
			// Leaving format: drop fullscreen so it cannot cover info/check
			if (name !== 'format') {
				var wsLeave = $('#doc-workspace');
				if (wsLeave && wsLeave.classList.contains('is-expanded')) setExpanded(false);
			}
			var shared = $('#shared-work');
			if (shared) {
				shared.classList.toggle('is-visible', name === 'format' || name === 'info' || name === 'check');
			}
			$$('[data-goto]', root).forEach(function (li) {
				li.classList.toggle('active', li.getAttribute('data-goto') === name);
			});
			updateNavLocks();
			if (name === 'info') setupInfoScreen();
			if (name === 'check') {
				renderCheckView();
				renderCheckList();
			}
			if (name === 'format') {
				if (!state.wordDirty) renderWordView();
				renderFindList();
				renderSfbPreview();
			}
			syncGamebookEpBar();
		}

		function displayMarker(mk) {
			if (mk === 'Fline') return 'F';
			return mk;
		}

		function isBlockMarker(mk) {
			return !!(mk && /^[ACDEFIPMTS]$/.test(mk));
		}

		function isLineMarker(mk) {
			// N = play stage direction / remarque (N	(Влиза.)) — undocumented but live on chitanka
			return mk === 'Fline' || mk === 'F' || mk === 'N'
				|| !!(mk && (/^[|#!>@]$/.test(mk) || mk === '@@' || /^>{1,5}$/.test(mk)));
		}

		function newBlockId() {
			return 'blk-' + Date.now() + '-' + Math.floor(Math.random() * 10000);
		}

		/** @returns {{mk:string,id:string,arg?:string}[]} outer → inner */
		function normalizeBlocksList(raw, fallbackMk, fallbackId, paraId) {
			var out = [];
			if (Array.isArray(raw)) {
				raw.forEach(function (b) {
					if (!b) return;
					var mk = b.mk || b.marker || b.blockMarker || null;
					var id = b.id || b.blockId || null;
					var arg = b.arg || b.style || '';
					if (!isBlockMarker(mk)) return;
					if (!id) id = 'legacy-' + (paraId || newBlockId()) + '-' + mk;
					var item = { mk: mk, id: String(id) };
					if (arg) item.arg = String(arg);
					out.push(item);
				});
			}
			if (!out.length && fallbackMk && isBlockMarker(fallbackMk)) {
				out.push({
					mk: fallbackMk,
					id: String(fallbackId || ('legacy-' + (paraId || newBlockId()) + '-' + fallbackMk))
				});
			}
			return out;
		}

		function encodeBlocksAttr(blocks) {
			if (!blocks || !blocks.length) return '';
			return blocks.map(function (b) {
				var s = b.mk + ':' + b.id;
				if (b.arg) s += ':' + String(b.arg).replace(/\|/g, '');
				return s;
			}).join('|');
		}

		function decodeBlocksAttr(raw) {
			if (!raw) return [];
			return String(raw).split('|').map(function (part) {
				var bits = String(part).split(':');
				if (bits.length < 2) return null;
				var mk = bits[0];
				var id = bits[1];
				var arg = bits.slice(2).join(':');
				if (!isBlockMarker(mk) || !id) return null;
				var item = { mk: mk, id: id };
				if (arg) item.arg = arg;
				return item;
			}).filter(Boolean);
		}

		function normalizeParaMarkerFields(p) {
			if (!p) return p;
			var m = p.manualMarker || null;
			var b = p.blockMarker || null;
			var id = p.blockId || null;
			if (m === '') m = null;
			if (b === '') b = null;
			if (id === '') id = null;
			// Applied auto-format (heading/centered) must show as line markers after refresh
			if (!m && p.applied) {
				if (p.applied.heading) {
					var lvl = parseInt(p.applied.heading.level != null ? p.applied.heading.level : (p.headingLevel || 1), 10) || 1;
					lvl = Math.max(1, Math.min(5, lvl));
					m = new Array(lvl + 1).join('>');
				} else if (p.applied.centered) {
					m = '>';
				}
			}
			if (m && isBlockMarker(m)) {
				if (!b) b = m;
				m = null;
			}
			var blocks = normalizeBlocksList(p.blocks, b, id, p.id);
			if (blocks.length) {
				b = blocks[0].mk;
				id = blocks[0].id;
			} else {
				b = null;
				id = null;
			}
			p.manualMarker = m;
			p.blockMarker = b;
			p.blockId = id;
			p.blocks = blocks;
			return p;
		}

		function checkedCount() {
			return Object.keys(state.checkedPids).length;
		}

		function patchParaSelClass(pid, selected, checked) {
			if (!pid) return;
			var para = $('#word-view .para[data-pid="' + pid + '"]');
			if (!para) return;
			if (selected != null) para.classList.toggle('is-selected', !!selected);
			if (checked != null) {
				para.classList.toggle('is-checked', !!checked);
				var pick = para.querySelector('.para-pick');
				if (pick) pick.checked = !!checked;
			}
		}

		function paraSelStatusText() {
			var n = checkedCount();
			if (n) return n + ' маркирани ✓';
			if (state.selectedPid) return 'кликни абзац = отметка · Shift = обхват';
			return '';
		}

		function updateParaSelUi() {
			var n = checkedCount();
			var btn = $('#btn-del-paras');
			var st = $('#para-sel-status');
			if (btn) {
				btn.disabled = n === 0;
				btn.textContent = n ? ('Изтрий избраните (' + n + ')') : 'Изтрий избраните';
			}
			if (st) st.textContent = paraSelStatusText();
			var sel = state.selectedPid;
			if (state._uiSelectedPid && state._uiSelectedPid !== sel) {
				patchParaSelClass(state._uiSelectedPid, false, null);
			}
			if (sel) patchParaSelClass(sel, true, !!state.checkedPids[sel]);
			state._uiSelectedPid = sel;
			updateGamebookEpStatus();
		}

		/** Full class sync after bulk select / filter / re-render (not on every click). */
		function refreshAllParaSelUi() {
			var n = checkedCount();
			var btn = $('#btn-del-paras');
			var st = $('#para-sel-status');
			if (btn) {
				btn.disabled = n === 0;
				btn.textContent = n ? ('Изтрий избраните (' + n + ')') : 'Изтрий избраните';
			}
			if (st) st.textContent = paraSelStatusText();
			$$('#word-view .para').forEach(function (para) {
				var pid = para.getAttribute('data-pid');
				var on = !!state.checkedPids[pid];
				para.classList.toggle('is-checked', on);
				para.classList.toggle('is-selected', pid === state.selectedPid);
				var pick = para.querySelector('.para-pick');
				if (pick) pick.checked = on;
			});
			state._uiSelectedPid = state.selectedPid;
		}

		function setChecked(pid, on) {
			if (!pid) return;
			if (on) state.checkedPids[pid] = true;
			else delete state.checkedPids[pid];
			patchParaSelClass(pid, pid === state.selectedPid, !!on);
		}

		function clearChecked() {
			var prev = Object.keys(state.checkedPids);
			state.checkedPids = {};
			prev.forEach(function (pid) { patchParaSelClass(pid, pid === state.selectedPid, false); });
			updateParaSelUi();
		}

		function pendingByPara() {
			var map = {};
			((state.session && state.session.findings) || []).forEach(function (f) {
				if ((f.status || 'pending') !== 'pending') return;
				var pid = f.paraId;
				if (!pid) return;
				if (!map[pid]) map[pid] = [];
				map[pid].push(f);
			});
			return map;
		}

		/** Cell: string or {text, th, align, valign, colspan, rowMerge} — docs/sfb/table */
		function normalizeTableCell(c) {
			if (c && typeof c === 'object' && !Array.isArray(c)) {
				return {
					text: String(c.text != null ? c.text : ''),
					th: !!c.th,
					align: c.align || '',
					valign: c.valign || '',
					colspan: Math.max(1, parseInt(c.colspan, 10) || 1),
					rowMerge: !!c.rowMerge
				};
			}
			return {
				text: String(c == null ? '' : c),
				th: false,
				align: '',
				valign: '',
				colspan: 1,
				rowMerge: false
			};
		}

		function cellPlain(c) {
			return normalizeTableCell(c).text;
		}

		function tableCellHasMarks(c) {
			var n = normalizeTableCell(c);
			return n.th || n.align || n.valign || n.colspan > 1 || n.rowMerge;
		}

		function formatSfbCell(c) {
			var n = normalizeTableCell(c);
			var pipes = new Array(n.colspan + 1).join('|');
			var mark = '';
			if (n.rowMerge) mark += '^';
			if (n.th) mark += '!';
			if (n.valign) mark += n.valign;
			if (n.align) mark += n.align;
			var text = String(n.text).replace(/\s+/g, ' ').trim();
			if (n.rowMerge && text === '') {
				return pipes + mark;
			}
			return pipes + mark + (text !== '' ? (' ' + text) : '');
		}

		function tdAttrsFromCell(c) {
			var n = normalizeTableCell(c);
			var attrs = ' contenteditable="true" spellcheck="false"';
			if (n.th) attrs += ' data-th="1"';
			if (n.align) attrs += ' data-align="' + esc(n.align) + '"';
			if (n.valign) attrs += ' data-valign="' + esc(n.valign) + '"';
			if (n.colspan > 1) attrs += ' data-colspan="' + n.colspan + '"';
			if (n.rowMerge) attrs += ' data-rowmerge="1"';
			var cls = [];
			if (n.th) cls.push('is-th');
			if (n.rowMerge) cls.push('is-rowmerge');
			if (n.colspan > 1) cls.push('is-colspan');
			if (cls.length) attrs += ' class="' + cls.join(' ') + '"';
			var style = [];
			if (n.align === '<') style.push('text-align:left');
			else if (n.align === '.') style.push('text-align:center');
			else if (n.align === '>') style.push('text-align:right');
			if (n.valign === '-') style.push('vertical-align:top');
			else if (n.valign === '=') style.push('vertical-align:middle');
			else if (n.valign === '_') style.push('vertical-align:bottom');
			if (style.length) attrs += ' style="' + style.join(';') + '"';
			var titleBits = [];
			if (n.th) titleBits.push('!');
			if (n.colspan > 1) titleBits.push('||×' + n.colspan);
			if (n.rowMerge) titleBits.push('^');
			if (n.align) titleBits.push(n.align);
			if (n.valign) titleBits.push(n.valign);
			if (titleBits.length) attrs += ' title="' + esc(titleBits.join(' ')) + '"';
			return attrs;
		}

		function tableCellMarkBadgeHtml(c) {
			var n = normalizeTableCell(c);
			var marks = '';
			if (n.th) marks += '!';
			if (n.rowMerge) marks += '^';
			if (n.colspan > 1) marks += new Array(n.colspan + 1).join('|');
			if (n.valign) marks += n.valign;
			if (n.align) marks += n.align;
			if (!marks) return '';
			return '<span class="td-sfb-mark" contenteditable="false" title="SFB: |' + esc(marks) + ' …">' + esc(marks) + '</span>';
		}

		function tableHtmlFromRows(rows, title) {
			var html = (rows || []).map(function (row) {
				return '<tr>' + (row || []).map(function (c) {
					var n = normalizeTableCell(c);
					return '<td' + tdAttrsFromCell(n) + '>' + tableCellMarkBadgeHtml(n) + esc(n.text) + '</td>';
				}).join('') + '</tr>';
			}).join('');
			var cap = title
				? '<div class="w-table-caption" contenteditable="false"># ' + esc(title) + '</div>'
				: '';
			return '<div class="w-table-wrap">' + cap + '<table>' + html + '</table></div>';
		}

		function ensureTableCaptionDom(para, title) {
			if (!para) return;
			var wrap = para.querySelector('.w-table-wrap');
			if (!wrap) return;
			var cap = wrap.querySelector('.w-table-caption');
			title = String(title || '').trim();
			if (title) {
				if (!cap) {
					cap = document.createElement('div');
					cap.className = 'w-table-caption';
					cap.contentEditable = 'false';
					wrap.insertBefore(cap, wrap.firstChild);
				}
				cap.textContent = '# ' + title;
			} else if (cap && cap.parentNode) {
				cap.parentNode.removeChild(cap);
			}
		}

		function readCellFromTd(td) {
			var clone = td.cloneNode(true);
			$$('.td-sfb-mark', clone).forEach(function (el) {
				if (el.parentNode) el.parentNode.removeChild(el);
			});
			return {
				text: (clone.textContent || '').replace(/\u00a0/g, ' ').trim(),
				th: td.getAttribute('data-th') === '1',
				align: td.getAttribute('data-align') || '',
				valign: td.getAttribute('data-valign') || '',
				colspan: Math.max(1, parseInt(td.getAttribute('data-colspan'), 10) || 1),
				rowMerge: td.getAttribute('data-rowmerge') === '1'
			};
		}

		function tableRowsFromDom(para) {
			var rows = [];
			$$('tr', para).forEach(function (tr) {
				rows.push($$('td,th', tr).map(readCellFromTd));
			});
			return rows;
		}

		function tableRowsPlain(rows) {
			return (rows || []).map(function (row) {
				return (row || []).map(cellPlain);
			});
		}

		/** Emit docs/sfb/table: T> / # / ! row / | cells with ! ^ || align.
		 *  ! on a row only when cells are explicitly th — never auto-header row 1. */
		function tableToSfbLines(rows, opts) {
			opts = opts || {};
			var lines = ['T>'];
			var title = opts.title || '';
			if (title) {
				lines.push('#\t' + title);
			}
			(rows || []).forEach(function (row) {
				var cells = (row || []).map(normalizeTableCell);
				if (!cells.length) {
					lines.push('\t');
					return;
				}
				var anyMark = cells.some(tableCellHasMarks);
				var allTh = cells.length > 0 && cells.every(function (c) { return !!c.th; });
				var plainThRow = allTh && !cells.some(function (c) {
					return c.colspan > 1 || c.rowMerge || c.align || c.valign;
				});
				if (plainThRow) {
					lines.push('!\t| ' + cells.map(function (c) { return c.text; }).join(' | ') + ' |');
					return;
				}
				if (anyMark || opts.forcePipes) {
					lines.push('\t' + cells.map(formatSfbCell).join(' ') + ' |');
				} else {
					lines.push('\t| ' + cells.map(function (c) { return c.text; }).join(' | ') + ' |');
				}
			});
			lines.push('T$');
			return lines;
		}

		function focusPara(pid) {
			if (!pid) return;
			state.selectedPid = pid;
			state.anchorPid = pid;
			updateParaSelUi();
			var para = $('#word-view .para[data-pid="' + pid + '"]');
			if (para) para.scrollIntoView({ block: 'nearest' });
		}

		function selectedTablePara() {
			var pid = state.selectedPid;
			if (!pid && checkedCount() === 1) {
				pid = Object.keys(state.checkedPids)[0];
			}
			if (!pid) return null;
			var para = $('#word-view .para[data-pid="' + pid + '"]');
			if (!para) return null;
			if (para.getAttribute('data-ptype') === 'table' || para.classList.contains('w-table')) {
				return para;
			}
			return null;
		}

		function activeTableCell() {
			var n = document.activeElement;
			if (n && (n.tagName === 'TD' || n.tagName === 'TH') && n.closest && n.closest('#word-view .w-table')) {
				state.tableActiveCell = n;
				return n;
			}
			if (state.tableActiveCell && state.tableActiveCell.isConnected && state.tableActiveCell.closest
				&& state.tableActiveCell.closest('#word-view .w-table')) {
				return state.tableActiveCell;
			}
			// Fallback: selected table → last/first cell (so SFB buttons work after checkbox select)
			var para = selectedTablePara();
			if (para) {
				var cells = $$('td,th', para);
				if (cells.length) return cells[0];
			}
			return null;
		}

		function paintTableCellMarks(td, cell) {
			if (!td) return;
			cell = cell || readCellFromTd(td);
			td.classList.toggle('is-th', !!cell.th);
			td.classList.toggle('is-rowmerge', !!cell.rowMerge);
			td.classList.toggle('is-colspan', cell.colspan > 1);
			td.style.textAlign = cell.align === '<' ? 'left'
				: (cell.align === '.' ? 'center'
					: (cell.align === '>' ? 'right' : ''));
			td.style.verticalAlign = cell.valign === '-' ? 'top'
				: (cell.valign === '=' ? 'middle'
					: (cell.valign === '_' ? 'bottom' : ''));
			var marks = '';
			if (cell.th) marks += '!';
			if (cell.rowMerge) marks += '^';
			if (cell.colspan > 1) marks += new Array(cell.colspan + 1).join('|');
			if (cell.valign) marks += cell.valign;
			if (cell.align) marks += cell.align;
			var badge = td.querySelector('.td-sfb-mark');
			if (marks) {
				if (!badge) {
					badge = document.createElement('span');
					badge.className = 'td-sfb-mark';
					badge.contentEditable = 'false';
					td.insertBefore(badge, td.firstChild);
				}
				badge.textContent = marks;
				badge.title = 'SFB клетка: |' + marks + ' …';
			} else if (badge && badge.parentNode) {
				badge.parentNode.removeChild(badge);
			}
			var titleBits = [];
			if (cell.th) titleBits.push('!');
			if (cell.colspan > 1) titleBits.push('||×' + cell.colspan);
			if (cell.rowMerge) titleBits.push('^');
			if (cell.align) titleBits.push(cell.align);
			if (cell.valign) titleBits.push(cell.valign);
			if (titleBits.length) td.title = titleBits.join(' ');
			else td.removeAttribute('title');
		}

		function syncTableParaFromDom(para, opts) {
			opts = opts || {};
			if (!para || !state.session || !state.session.paragraphs) return;
			var pid = para.getAttribute('data-pid');
			var rows = tableRowsFromDom(para);
			var tt = para.getAttribute('data-table-title') || '';
			state.session.paragraphs.forEach(function (p) {
				if (p.id !== pid) return;
				p.type = 'table';
				p.rows = rows;
				p.plain = tableRowsPlain(rows).map(function (r) { return r.join(' | '); }).join(' · ');
				if (tt) p.tableTitle = tt;
				else delete p.tableTitle;
				p.applied = p.applied || {};
				p.applied.table = true;
			});
			state.wordDirty = true;
			if (!opts.noSchedule) scheduleWordSave();
		}

		function patchActiveCell(mutator) {
			var td = activeTableCell();
			if (!td) {
				toast('Кликни клетка в таблицата, после SFB бутона');
				return null;
			}
			state.tableActiveCell = td;
			var cell = readCellFromTd(td);
			mutator(cell);
			if (!cell.th) td.removeAttribute('data-th');
			else td.setAttribute('data-th', '1');
			if (cell.align) td.setAttribute('data-align', cell.align);
			else td.removeAttribute('data-align');
			if (cell.valign) td.setAttribute('data-valign', cell.valign);
			else td.removeAttribute('data-valign');
			if (cell.colspan > 1) td.setAttribute('data-colspan', String(cell.colspan));
			else td.removeAttribute('data-colspan');
			if (cell.rowMerge) td.setAttribute('data-rowmerge', '1');
			else td.removeAttribute('data-rowmerge');
			paintTableCellMarks(td, cell);
			var para = td.closest('.para');
			if (para) {
				state.selectedPid = para.getAttribute('data-pid');
				syncTableParaFromDom(para);
			}
			try { td.focus(); } catch (err) {}
			showSfbResult(textFromWordView(), formatSfbCell(cell));
			return td;
		}

		function rebuildSelectedTable(rows, opts) {
			opts = opts || {};
			var para = selectedTablePara();
			if (!para) {
				toast('Кликни таблицата първо');
				return null;
			}
			var wrap = para.querySelector('.w-table-wrap');
			var body = paraBodyEl(para);
			if (!body) return null;
			var title = para.getAttribute('data-table-title') || '';
			var badges = '';
			$$('.mk', body).forEach(function (el) { badges += el.outerHTML; });
			if (wrap) {
				wrap.outerHTML = tableHtmlFromRows(rows, title);
			} else {
				body.innerHTML = badges + tableHtmlFromRows(rows, title);
			}
			// restore badges at start if wiped
			if (!para.querySelector('.mk') && badges) {
				var b = paraBodyEl(para);
				var tmp = document.createElement('div');
				tmp.innerHTML = badges;
				while (tmp.lastChild) b.insertBefore(tmp.lastChild, b.firstChild);
			}
			syncTableParaFromDom(para, opts);
			return para;
		}

		function paraShell(pid, cls, bodyHtml, meta) {
			meta = meta || {};
			var blocks = meta.blocks || normalizeBlocksList(null, meta.blockMk, meta.blockId, pid);
			var checked = state.checkedPids[pid] ? ' checked' : '';
			var hits = (state._pendingByPara || {})[pid] || [];
			if (hits.length) cls.push('has-finding');
			if (meta.lineMk || blocks.length) cls.push('has-marker');
			if (blocks.length) cls.push('in-block');
			if (meta.blockStart) cls.push('block-start');
			if (meta.blockEnd) cls.push('block-end');
			var badge = hits.length
				? '<button type="button" class="para-find-badge" data-jump-fid="' + esc(hits[0].id) + '" title="Отвори първото намиране">' + hits.length + '</button>'
				: '';
			var attrs = ' data-pid="' + esc(pid) + '"';
			if (meta.lineMk) {
				attrs += ' data-marker="' + esc(meta.lineMk) + '"';
				if (meta.lineMk === 'Fline') attrs += ' data-fline="1"';
			}
			if (blocks.length) {
				attrs += ' data-blocks="' + esc(encodeBlocksAttr(blocks)) + '"';
				attrs += ' data-block="' + esc(blocks[0].mk) + '"';
				attrs += ' data-block-id="' + esc(blocks[0].id) + '"';
			}
			return '<div class="' + cls.join(' ') + '"' + attrs + '>' +
				'<input type="checkbox" class="para-pick" title="Маркирай за изтриване" tabindex="-1"' + checked + '>' +
				badge +
				'<div class="para-body" contenteditable="true" spellcheck="false">' + bodyHtml + '</div>' +
				'<button type="button" class="para-add" title="Нов ред след този" tabindex="-1">+</button>' +
				'<button type="button" class="para-del" title="Изтрий блока" tabindex="-1">×</button>' +
				'</div>';
		}

		var paraIdSeq = 0;
		function newParaId() {
			paraIdSeq += 1;
			return 'manual-' + Date.now() + '-' + paraIdSeq;
		}

		function makeParaData(pid, plain, meta) {
			meta = meta || {};
			var blocks = meta.blocks || normalizeBlocksList(null, meta.blockMk, meta.blockId, pid);
			return {
				id: pid,
				plain: plain || '',
				runs: [{ text: plain || '', flags: {} }],
				manualMarker: meta.lineMk || null,
				blockMarker: blocks.length ? blocks[0].mk : null,
				blockId: blocks.length ? blocks[0].id : null,
				blocks: blocks,
				headingLevel: 0,
				centered: false
			};
		}

		function insertParaAfter(refPara, opts) {
			opts = opts || {};
			var box = $('#word-view');
			if (!box) return null;
			var pid = newParaId();
			var inherit = {};
			if (refPara) {
				var ib = decodeBlocksAttr(refPara.getAttribute('data-blocks'));
				if (!ib.length) {
					ib = normalizeBlocksList(
						null,
						refPara.getAttribute('data-block'),
						refPara.getAttribute('data-block-id'),
						refPara.getAttribute('data-pid')
					);
				}
				inherit.blocks = ib;
				inherit.blockMk = ib.length ? ib[0].mk : null;
				inherit.blockId = ib.length ? ib[0].id : null;
			}
			var html = paraShell(pid, ['para'], '', inherit);
			var wrap = document.createElement('div');
			wrap.innerHTML = html;
			var el = wrap.firstChild;
			if (refPara && refPara.parentNode) {
				if (opts.before) refPara.parentNode.insertBefore(el, refPara);
				else refPara.parentNode.insertBefore(el, refPara.nextSibling);
			} else {
				box.appendChild(el);
			}
			if (state.session) {
				if (!state.session.paragraphs) state.session.paragraphs = [];
				var data = makeParaData(pid, '', inherit);
				if (refPara) {
					var refId = refPara.getAttribute('data-pid');
					var idx = -1;
					state.session.paragraphs.forEach(function (p, i) {
						if (p.id === refId) idx = i;
					});
					if (idx >= 0) {
						state.session.paragraphs.splice(opts.before ? idx : idx + 1, 0, data);
					} else {
						state.session.paragraphs.push(data);
					}
				} else {
					state.session.paragraphs.push(data);
				}
			}
			state.selectedPid = pid;
			state.anchorPid = pid;
			state.wordDirty = true;
			refreshBlockChrome();
			updateParaSelUi();
			scheduleWordSave();
			var body = el.querySelector('.para-body');
			if (body) {
				body.focus();
				el.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
			}
			return el;
		}

		function visibleWs(text) {
			/* Only mark tabs/nbsp — per-char spans freeze big books */
			var parts = String(text || '').split(/(\t|\u00a0)/);
			var out = '';
			for (var i = 0; i < parts.length; i++) {
				var p = parts[i];
				if (p === '\t') {
					out += '<span class="w-tab" title="табулация" contenteditable="false" data-ws="tab"></span>';
				} else if (p === '\u00a0') {
					out += '<span class="w-nbsp" title="неразделящ интервал" contenteditable="false" data-ws="nbsp">\u00a0</span>';
				} else if (p) {
					out += esc(p);
				}
			}
			return out;
		}

		function markerBadgesHtml(meta) {
			meta = meta || {};
			var html = '';
			var blocks = meta.blocks || [];
			if (!blocks.length && meta.blockMk) {
				blocks = [{ mk: meta.blockMk, id: meta.blockId || '', start: meta.blockStart, end: meta.blockEnd }];
			}
			blocks.forEach(function (b) {
				var blockLabel = b.mk;
				if (b.start && b.end) blockLabel = b.mk + '>';
				else if (b.start) blockLabel = b.mk + '>';
				else if (b.end) blockLabel = b.mk + '$';
				if (b.arg && b.start) {
					blockLabel += '\t' + b.arg;
				}
				html += '<span class="mk mk-block" contenteditable="false" data-raw-block="' + esc(b.mk) + '">' +
					esc(blockLabel) + '</span>';
				if (b.start && b.end) {
					html += '<span class="mk mk-block-end" contenteditable="false" data-raw-block="' + esc(b.mk) + '">' +
						esc(b.mk) + '$</span>';
				}
			});
			if (meta.lineMk) {
				html += '<span class="mk mk-line" contenteditable="false" data-raw-mk="' + esc(meta.lineMk) + '">' +
					esc(displayMarker(meta.lineMk)) + '</span>';
			}
			return html;
		}

		function annotateBlockEdges(blocks, prevBlocks, nextBlocks) {
			prevBlocks = prevBlocks || [];
			nextBlocks = nextBlocks || [];
			return (blocks || []).map(function (b, i) {
				var prevSame = prevBlocks[i] && prevBlocks[i].id === b.id;
				var nextSame = nextBlocks[i] && nextBlocks[i].id === b.id;
				var item = { mk: b.mk, id: b.id, start: !prevSame, end: !nextSame };
				if (b.arg) item.arg = b.arg;
				return item;
			});
		}

		function blockMetaForIndex(paras, idx) {
			var p = normalizeParaMarkerFields(paras[idx] || {});
			var prev = idx > 0 ? normalizeParaMarkerFields(paras[idx - 1] || {}) : null;
			var next = idx < paras.length - 1 ? normalizeParaMarkerFields(paras[idx + 1] || {}) : null;
			var blocks = annotateBlockEdges(
				p.blocks || [],
				prev ? prev.blocks : [],
				next ? next.blocks : []
			);
			var meta = {
				lineMk: p.manualMarker || null,
				blockMk: blocks.length ? blocks[0].mk : null,
				blockId: blocks.length ? blocks[0].id : null,
				blocks: blocks,
				blockStart: blocks.some(function (b) { return b.start; }),
				blockEnd: blocks.some(function (b) { return b.end; })
			};
			return meta;
		}

		function paraHtmlAt(paras, idx) {
			var p = paras[idx];
			var cls = ['para'];
			if (state.selectedPid === p.id) cls.push('is-selected');
			if (state.checkedPids[p.id]) cls.push('is-checked');
			if (p.headingLevel === 1 || p.centered) cls.push('w-h1');
			if (p.headingLevel === 2) cls.push('w-h2');
			var meta = blockMetaForIndex(paras, idx);
			if (p.type === 'table') {
				cls.push('w-table');
				var shell = paraShell(p.id, cls, markerBadgesHtml(meta) + tableHtmlFromRows(p.rows || [], p.tableTitle || ''), meta)
					.replace(' data-pid=', ' data-ptype="table" data-pid=');
				if (p.tableTitle) {
					shell = shell.replace(' data-ptype="table"', ' data-ptype="table" data-table-title="' + esc(p.tableTitle) + '"');
				}
				return shell;
			}
			if (p.image) {
				return decorateImageParaShell(
					paraShell(p.id, cls.concat(['w-img']),
						markerBadgesHtml(meta) + imageParaBodyHtml(p), meta),
					p
				);
			}
			return paraShell(p.id, cls, markerBadgesHtml(meta) + renderRunsHtml(p), meta);
		}

		/** docs/sfb/images — {img:file|alt|#caption|-left|-right} */
		function formatImageSfbMarker(opts) {
			opts = opts || {};
			var name = String(opts.image || opts.name || '').trim();
			if (!name) return '';
			var parts = [name];
			var caption = String(opts.imageCaption || opts.caption || '').trim();
			var alt = String(opts.imageAlt || opts.alt || '').trim();
			var fl = String(opts.imageFloat || opts.float || '').trim().toLowerCase();
			if (fl !== 'left' && fl !== 'right') fl = '';
			if (caption) parts.push('#' + caption.replace(/^#+/, ''));
			else if (alt) parts.push(alt);
			if (fl) parts.push('-' + fl);
			return '{img:' + parts.join('|') + '}';
		}

		function readImageOptsFromPara(para) {
			if (!para) return null;
			var name = para.getAttribute('data-image')
				|| (para.classList.contains('w-img') || para.getAttribute('data-ptype') === 'image'
					? extractImageNameFromPara(para) : '');
			if (!name && !(para.classList.contains('w-img') || para.getAttribute('data-ptype') === 'image')) {
				return null;
			}
			if (!name) name = extractImageNameFromPara(para) || '';
			return {
				image: name,
				imageAlt: para.getAttribute('data-image-alt') || '',
				imageCaption: para.getAttribute('data-image-caption') || '',
				imageFloat: para.getAttribute('data-image-float') || ''
			};
		}

		function imageParaBodyHtml(p) {
			var name = p && p.image ? String(p.image) : '';
			if (p && p.applied && p.applied.image) {
				return '<span class="done-mark">' + esc(formatImageSfbMarker(p)) + '</span>';
			}
			var bits = ['картинка · <span class="w-img-name">' + esc(name) + '</span>'];
			if (p && p.imageCaption) bits.push('<span class="w-img-opt">#' + esc(p.imageCaption) + '</span>');
			else if (p && p.imageAlt) bits.push('<span class="w-img-opt">' + esc(p.imageAlt) + '</span>');
			if (p && (p.imageFloat === 'left' || p.imageFloat === 'right')) {
				bits.push('<span class="w-img-opt">-' + esc(p.imageFloat) + '</span>');
			}
			return bits.join(' ');
		}

		function decorateImageParaShell(shell, p) {
			var name = p && p.image ? String(p.image) : '';
			var extra = ' data-ptype="image" data-image="' + esc(name) + '"';
			if (p && p.applied && p.applied.image) extra += ' data-img-applied="1"';
			if (p && p.imageAlt) extra += ' data-image-alt="' + esc(p.imageAlt) + '"';
			if (p && p.imageCaption) extra += ' data-image-caption="' + esc(p.imageCaption) + '"';
			if (p && (p.imageFloat === 'left' || p.imageFloat === 'right')) {
				extra += ' data-image-float="' + esc(p.imageFloat) + '"';
			}
			return String(shell || '').replace(' data-pid=', extra + ' data-pid=');
		}

		function selectedImageParas() {
			var ids = Object.keys(state.checkedPids);
			if (!ids.length && state.selectedPid) ids = [state.selectedPid];
			var out = [];
			ids.forEach(function (pid) {
				var el = $('#word-view .para[data-pid="' + pid + '"]');
				if (!el) return;
				if (el.classList.contains('w-img') || el.getAttribute('data-ptype') === 'image' || el.getAttribute('data-image')) {
					out.push(el);
				}
			});
			return out;
		}

		function applyImageStyle(kind) {
			var paras = selectedImageParas();
			if (!paras.length) {
				toast('Маркирай картинка (абзац „картинка · …“)');
				return false;
			}
			var altPrompt = null;
			var capPrompt = null;
			if (kind === 'alt') {
				altPrompt = window.prompt('Алтернативен текст (ако картинката не се зареди)', paras[0].getAttribute('data-image-alt') || '');
				if (altPrompt === null) return false;
			}
			if (kind === 'caption') {
				capPrompt = window.prompt('Надпис под картинката (#Текст)', paras[0].getAttribute('data-image-caption') || '');
				if (capPrompt === null) return false;
			}
			paras.forEach(function (para) {
				var pid = para.getAttribute('data-pid');
				var name = para.getAttribute('data-image') || extractImageNameFromPara(para);
				if (!name) return;
				var alt = para.getAttribute('data-image-alt') || '';
				var caption = para.getAttribute('data-image-caption') || '';
				var fl = para.getAttribute('data-image-float') || '';
				if (kind === 'center') fl = '';
				else if (kind === 'left' || kind === 'right') fl = kind;
				else if (kind === 'clear-text') {
					alt = '';
					caption = '';
				} else if (kind === 'alt') {
					alt = String(altPrompt || '').trim();
					if (alt) caption = ''; // alt XOR caption in second slot
				} else if (kind === 'caption') {
					caption = String(capPrompt || '').trim().replace(/^#+/, '');
					if (caption) alt = '';
				}
				para.setAttribute('data-image', name);
				para.setAttribute('data-ptype', 'image');
				para.setAttribute('data-img-applied', '1');
				if (alt) para.setAttribute('data-image-alt', alt);
				else para.removeAttribute('data-image-alt');
				if (caption) para.setAttribute('data-image-caption', caption);
				else para.removeAttribute('data-image-caption');
				if (fl === 'left' || fl === 'right') para.setAttribute('data-image-float', fl);
				else para.removeAttribute('data-image-float');
				para.classList.add('w-img');
				var body = para.querySelector('.para-body');
				if (body) {
					var opts = { image: name, imageAlt: alt, imageCaption: caption, imageFloat: fl, applied: { image: true } };
					// keep marker badges if any
					var badges = '';
					$$('.mk', body).forEach(function (el) { badges += el.outerHTML; });
					body.innerHTML = badges + imageParaBodyHtml(opts);
				}
				if (state.session && state.session.paragraphs) {
					state.session.paragraphs.forEach(function (p) {
						if (!p || p.id !== pid) return;
						p.image = name;
						p.imageAlt = alt;
						p.imageCaption = caption;
						p.imageFloat = fl;
						p.plain = '';
						p.runs = [];
						if (!p.applied) p.applied = {};
						p.applied.image = true;
					});
				}
			});
			state.wordDirty = true;
			scheduleWordSave();
			var sample = readImageOptsFromPara(paras[0]);
			showSfbResult(textFromWordView(), formatImageSfbMarker(sample || {}));
			toast(formatImageSfbMarker(sample || {}));
			return true;
		}

		/** Full Word rebuild. Chunked for large books so the tab does not freeze. */
		function renderWordView() {
			var box = $('#word-view');
			if (!box) return Promise.resolve();
			var s = state.session;
			state._pendingByPara = pendingByPara();
			// Cancel any in-flight chunked render — overlapping rAF inserts duplicate data-pids
			// and then Save writes formatted+unformatted copies into SFB.
			var gen = ++state._wordRenderGen;
			if (!s || !s.paragraphs || !s.paragraphs.length) {
				box.innerHTML = s && s.kind === 'txt'
					? '<p class="muted">Txt файлът отива направо на проверка — няма Word изглед.</p>'
					: '<p class="muted">Няма зареден документ.</p>';
				state.wordDirty = false;
				updateParaSelUi();
				return Promise.resolve();
			}
			s.paragraphs.forEach(normalizeParaMarkerFields);
			var paras = s.paragraphs;
			var CHUNK = 180;
			if (paras.length <= CHUNK) {
				if (gen !== state._wordRenderGen) return Promise.resolve();
				box.innerHTML = paras.map(function (_p, idx) { return paraHtmlAt(paras, idx); }).join('')
					|| '<p class="muted">Празен документ.</p>';
				state.wordDirty = false;
				updateParaSelUi();
				applyViewFilter();
				return Promise.resolve();
			}
			box.innerHTML = '';
			var i = 0;
			return new Promise(function (resolve) {
				function step() {
					if (gen !== state._wordRenderGen) {
						resolve();
						return;
					}
					var end = Math.min(i + CHUNK, paras.length);
					var html = '';
					for (; i < end; i++) {
						html += paraHtmlAt(paras, i);
					}
					if (html) box.insertAdjacentHTML('beforeend', html);
					if (i < paras.length) {
						requestAnimationFrame(step);
					} else {
						if (gen !== state._wordRenderGen) {
							resolve();
							return;
						}
						state.wordDirty = false;
						updateParaSelUi();
						applyViewFilter();
						resolve();
					}
				}
				step();
			});
		}

		function renderRunsHtml(p) {
			if (!p.runs || !p.runs.length) return visibleWs(p.plain || '');
			return p.runs.map(function (run) {
				if (run.sfb) return '<span class="done-mark">' + esc(run.sfb) + '</span>';
				var f = run.flags || {};
				var classes = [];
				if (f.italic) classes.push('w-italic');
				if (f.bold) classes.push('w-bold');
				if (f.underline) classes.push('w-underline');
				if (f.strike) classes.push('w-strike');
				if (f.sup) classes.push('w-sup');
				if (f.sub) classes.push('w-sub');
				var body = visibleWs(run.text || '');
				if (!classes.length) return body;
				var tag = f.sup ? 'sup' : (f.sub ? 'sub' : 'span');
				return '<' + tag + ' class="' + classes.join(' ') + '">' + body + '</' + tag + '>';
			}).join('');
		}

		function filteredFindings() {
			var findings = (state.session && state.session.findings) || [];
			var filter = state.findFilter || 'pending';
			return findings.filter(function (f) {
				var st = f.status || 'pending';
				if (filter === 'all') return true;
				if (filter === 'pending') return st === 'pending';
				if (filter === 'manual') return st === 'pending' && !!f.manual;
				if (filter.indexOf('kind:') === 0) {
					return st === 'pending' && f.kind === filter.slice(5);
				}
				return st === 'pending';
			});
		}

		function renderFindFilters() {
			var box = $('#find-filters');
			if (!box) return;
			var findings = (state.session && state.session.findings) || [];
			var pending = findings.filter(function (f) { return (f.status || 'pending') === 'pending'; });
			var byKind = {};
			pending.forEach(function (f) {
				var k = f.kind || 'other';
				if (!byKind[k]) byKind[k] = { n: 0, label: f.label || k };
				byKind[k].n++;
			});
			var chips = [
				{ id: 'pending', label: 'Чакащи', n: pending.length },
				{ id: 'all', label: 'Всички', n: findings.length }
			];
			/* Rare / structural kinds first so footnotes, strike, indices aren’t buried under 900× italic */
			var kindOrder = ['table', 'episode', 'epref', 'footnote', 'strike', 'sup', 'sub', 'underline', 'heading', 'centered', 'image', 'bold', 'italic'];
			var kindLabelsFind = {
				table: 'таблици', episode: 'епизоди >>', epref: 'препратки #N',
				footnote: 'бележки', heading: 'секции', centered: 'центрирани',
				image: 'картинки', bold: 'болд', italic: 'курсив',
				strike: 'зач.', underline: 'подч.', sup: 'sup', sub: 'sub'
			};
			var keys = Object.keys(byKind).sort(function (a, b) {
				var ia = kindOrder.indexOf(a);
				var ib = kindOrder.indexOf(b);
				if (ia < 0) ia = 100;
				if (ib < 0) ib = 100;
				if (ia !== ib) return ia - ib;
				return a.localeCompare(b);
			});
			keys.forEach(function (k) {
				chips.push({
					id: 'kind:' + k,
					label: kindLabelsFind[k] || byKind[k].label,
					n: byKind[k].n
				});
			});
			box.innerHTML = chips.map(function (c) {
				var on = state.findFilter === c.id ? ' is-active' : '';
				var cls = (c.id === 'kind:table' || c.id === 'kind:episode' || c.id === 'kind:epref') ? ' find-chip-struct' : '';
				return '<button type="button" class="find-chip' + cls + on + '" data-find-filter="' + esc(c.id) + '">' +
					esc(c.label) + ' <em>' + c.n + '</em></button>';
			}).join('');
		}

		function updateFindCountsUi(opts) {
			opts = opts || {};
			var findings = (state.session && state.session.findings) || [];
			var fc = (state.session && state.session.findCounts) || {};
			var pending = fc.pending != null ? fc.pending : findings.filter(function (f) {
				return (f.status || 'pending') === 'pending';
			}).length;
			var total = fc.total != null ? fc.total : findings.length;
			var countEl = $('#find-toggle-count');
			if (countEl) {
				countEl.textContent = pending + '/' + total;
				countEl.title = pending + ' чакащи / ' + total;
			}
			var findCount = $('#find-count');
			if (findCount) findCount.textContent = pending + ' чакащи / ' + total;
			// Full chip rebuild is O(n) over thousands of findings — skip on one-by-one clicks.
			if (!opts.light) {
				var tablePending = findings.filter(function (f) {
					return (f.status || 'pending') === 'pending' && f.kind === 'table' && !f.manual;
				}).length;
				var tabCount = $('#tables-tab-count');
				if (tabCount) {
					tabCount.textContent = String(tablePending);
					tabCount.title = tablePending + ' чакащи Word таблици';
				}
				var hint = $('#tables-pending-hint');
				if (hint) {
					hint.textContent = tablePending
						? (tablePending + ' чакащи от Word')
						: 'няма чакащи Word таблици';
				}
				var btnFt = $('#btn-format-tables');
				if (btnFt) btnFt.disabled = tablePending === 0;
				var imagePending = findings.filter(function (f) {
					return (f.status || 'pending') === 'pending' && f.kind === 'image' && !f.manual;
				}).length;
				var imgTabCount = $('#images-tab-count');
				if (imgTabCount) {
					imgTabCount.textContent = String(imagePending);
					imgTabCount.title = imagePending + ' чакащи Word картинки';
				}
				var imgHint = $('#images-pending-hint');
				if (imgHint) {
					imgHint.textContent = imagePending
						? (imagePending + ' чакащи от Word')
						: 'няма чакащи Word картинки';
				}
				var btnFi = $('#btn-format-images');
				if (btnFi) btnFi.disabled = imagePending === 0;
				renderFindFilters();
			} else {
				// Cheap: nudge active chip em if present
				var activeChip = $('#find-filters .find-chip.is-active em');
				if (activeChip && state.findFilter === 'pending') {
					activeChip.textContent = String(pending);
				}
				var pendingChip = $('#find-filters .find-chip[data-find-filter="pending"] em');
				if (pendingChip) pendingChip.textContent = String(pending);
			}
		}

		/** After one apply/skip: drop the row, refresh counters — no full list rebuild. */
		function patchFindListAfterOne(fid) {
			updateFindCountsUi({ light: true });
			var list = $('#find-list');
			if (!list || !fid) return;
			var row = list.querySelector('.find-row[data-fid="' + fid + '"]');
			if (row) {
				var prev = row.previousElementSibling;
				row.parentNode.removeChild(row);
				if (prev && prev.classList.contains('group-label')) {
					var next = prev.nextElementSibling;
					if (!next || next.classList.contains('group-label') || next.classList.contains('muted')) {
						prev.parentNode.removeChild(prev);
					}
				}
			}
		}

		function nextPendingFinding(afterId) {
			var findings = (state.session && state.session.findings) || [];
			var start = 0;
			if (afterId) {
				for (var i = 0; i < findings.length; i++) {
					if (findings[i] && findings[i].id === afterId) {
						start = i + 1;
						break;
					}
				}
			}
			for (var j = start; j < findings.length; j++) {
				if (findings[j] && (findings[j].status || 'pending') === 'pending') return findings[j];
			}
			for (var k = 0; k < start; k++) {
				if (findings[k] && (findings[k].status || 'pending') === 'pending') return findings[k];
			}
			return null;
		}

		function renderFindList() {
			var list = $('#find-list');
			if (!list) return;
			var findings = (state.session && state.session.findings) || [];
			updateFindCountsUi();
			var view = filteredFindings();
			if (!findings.length) {
				list.innerHTML = '<li class="muted">Няма автоматични намирания (или още няма файл).</li>';
				return;
			}
			if (!view.length) {
				list.innerHTML = '<li class="muted">Няма редове за този филтър.</li>';
				return;
			}
			var limit = 60;
			var html = '';
			var lastGroup = null;
			view.slice(0, limit).forEach(function (f) {
				if (f.group && f.group !== lastGroup) {
					lastGroup = f.group;
					html += '<li class="group-label">' + esc(f.group) + '</li>';
				}
				var kindCls = 'kind';
				if (f.status === 'applied') kindCls += ' done';
				if (f.status === 'skipped') kindCls += ' skipped';
				if (f.manual) kindCls += ' manual';
				var active = state.activeFid === f.id ? ' is-active' : '';
				html += '<li class="find-row' + active + '" data-fid="' + esc(f.id) + '" data-pid="' + esc(f.paraId || '') + '" tabindex="0">' +
					'<span class="' + kindCls + '">' + esc(f.label) + '</span>' +
					'<span class="frag">' + esc(f.fragment || '') + '</span>' +
					'<span class="muted small">' + esc(f.status || 'pending') + '</span></li>';
			});
			if (view.length > limit) {
				html += '<li class="muted">… още ' + (view.length - limit) + ' (смени филтъра или приложи филтъра)</li>';
			}
			list.innerHTML = html;
		}

		function focusFinding(finding, openModal) {
			if (!finding) return;
			var prevFid = state.activeFid;
			var prevPid = state.selectedPid;
			state.activeFid = finding.id;
			state.selectedPid = finding.paraId || state.selectedPid;
			if (state.ribbonTab !== 'find' && typeof setRibbonTab === 'function') setRibbonTab('find');
			var wordFold = $('#word-fold');
			if (wordFold && wordFold.classList.contains('is-collapsed')) {
				setFoldOpen(wordFold, true);
			}
			// Update list rows in place when possible (avoid full list rebuild)
			var list = $('#find-list');
			if (list && prevFid) {
				var prevRow = list.querySelector('.find-row[data-fid="' + prevFid + '"]');
				if (prevRow) prevRow.classList.remove('is-active');
			}
			if (list) {
				var row = list.querySelector('.find-row[data-fid="' + finding.id + '"]');
				if (row) row.classList.add('is-active');
				else renderFindList();
			} else {
				renderFindList();
			}
			if (prevPid && prevPid !== finding.paraId) {
				var prevPara = $('#word-view .para[data-pid="' + prevPid + '"]');
				if (prevPara) {
					prevPara.classList.remove('is-selected');
					prevPara.classList.remove('is-find-target');
				}
			}
			var para = finding.paraId
				? $('#word-view .para[data-pid="' + finding.paraId + '"]')
				: null;
			if (para) {
				para.classList.add('is-selected', 'is-find-target');
				// 'auto' — smooth scroll feels laggy across 1–2k one-by-one applies
				para.scrollIntoView({ behavior: 'auto', block: 'nearest' });
			}
			if (openModal !== false && (finding.status || 'pending') === 'pending') {
				openFormatModal(finding);
			}
		}

		function findingById(id) {
			var findings = (state.session && state.session.findings) || [];
			for (var i = 0; i < findings.length; i++) {
				if (findings[i].id === id) return findings[i];
			}
			return null;
		}

		function setFoldOpen(fold, open) {
			if (!fold) return;
			var body = fold.querySelector('.sfb-fold-body');
			var btn = fold.querySelector('.sfb-fold-toggle');
			var stateEl = fold.querySelector('.sfb-fold-state');
			fold.classList.toggle('is-collapsed', !open);
			if (body) body.hidden = !open;
			if (btn) btn.setAttribute('aria-expanded', open ? 'true' : 'false');
			if (stateEl) stateEl.textContent = open ? 'отворено' : 'сгънато';
			if (fold.id === 'sfb-text-box') syncSfbSplitter();
		}

		function syncSfbSplitter() {
			var split = $('#sfb-splitter');
			var box = $('#sfb-text-box');
			if (!split || !box) return;
			var open = !box.classList.contains('is-collapsed');
			split.hidden = !open;
		}

		function invalidateSfbParaIndex() {
			state.sfbParaIndex = null;
		}

		/** Map paraId → char offset in current SFB preview (built once, reused while sync is on). */
		function buildSfbParaIndex() {
			var prev = $('#sfb-preview');
			var text = prev && prev.value;
			var map = {};
			if (!text || !state.session || !state.session.paragraphs) {
				state.sfbParaIndex = map;
				return map;
			}
			var paras = state.session.paragraphs;
			var from = 0;
			for (var i = 0; i < paras.length; i++) {
				var p = paras[i];
				if (!p || !p.id) continue;
				var plain = String(p.plain || '').replace(/\u00a0/g, ' ').replace(/\s+/g, ' ').trim();
				if (plain.length < 6) continue;
				var needle = plain.slice(0, 56);
				var idx = text.indexOf(needle, from);
				if (idx < 0) idx = text.indexOf(needle);
				if (idx < 0) {
					var soft = needle.slice(0, 28);
					if (soft.length >= 10) {
						idx = text.indexOf(soft, from);
						if (idx < 0) idx = text.indexOf(soft);
					}
				}
				if (idx >= 0) {
					map[p.id] = idx;
					from = idx + Math.max(1, Math.min(needle.length, 20));
				}
			}
			state.sfbParaIndex = map;
			return map;
		}

		/**
		 * Jump in open SFB preview to the clicked Word paragraph.
		 * Only when „→ SFB“ is on — no focus steal, no server refresh.
		 */
		function revealParaInSfb(para) {
			if (!para || !state.sfbClickSync) return;
			var box = $('#sfb-text-box');
			var prev = $('#sfb-preview');
			if (!box || !prev || box.classList.contains('is-collapsed')) return;
			if (!prev.value) return;
			var pid = para.getAttribute('data-pid');
			var map = state.sfbParaIndex || buildSfbParaIndex();
			var idx = pid && map[pid] != null ? map[pid] : -1;
			if (idx < 0) {
				var body = paraBodyText(para).replace(/\u00a0/g, ' ').replace(/\s+/g, ' ').trim();
				if (!body) return;
				var needle = body.slice(0, 56);
				var m = readParaMarkers(para);
				var text = prev.value;
				var candidates = [];
				if (m.lineMk) candidates.push(m.lineMk + '\t' + needle);
				candidates.push('\t' + needle);
				candidates.push(needle);
				candidates.push(needle.slice(0, 28));
				for (var c = 0; c < candidates.length; c++) {
					if (candidates[c].length < 8) continue;
					idx = text.indexOf(candidates[c]);
					if (idx >= 0) break;
				}
				if (idx >= 0 && pid) map[pid] = idx;
			}
			if (idx < 0) return;
			var text = prev.value;
			var end = Math.min(text.length, idx + 48);
			try { prev.setSelectionRange(idx, end); } catch (err) { /* ignore */ }
			var style = window.getComputedStyle(prev);
			var lh = parseFloat(style.lineHeight);
			if (!lh || isNaN(lh)) lh = (parseFloat(style.fontSize) || 14) * 1.55;
			var lineNo = text.slice(0, idx).split('\n').length;
			prev.scrollTop = Math.max(0, (lineNo - 3) * lh);
			prev.classList.add('sfb-jump-flash');
			clearTimeout(revealParaInSfb._t);
			revealParaInSfb._t = setTimeout(function () {
				prev.classList.remove('sfb-jump-flash');
			}, 900);
		}

		function setSfbClickSync(on) {
			state.sfbClickSync = !!on;
			var btn = $('#btn-sfb-click-sync');
			if (btn) {
				btn.classList.toggle('is-active', state.sfbClickSync);
				btn.classList.toggle('btn-primary', state.sfbClickSync);
				btn.setAttribute('aria-pressed', state.sfbClickSync ? 'true' : 'false');
			}
			if (state.sfbClickSync) {
				invalidateSfbParaIndex();
				var box = $('#sfb-text-box');
				if (box && !box.classList.contains('is-collapsed') && $('#sfb-preview') && $('#sfb-preview').value) {
					buildSfbParaIndex();
				}
			} else {
				invalidateSfbParaIndex();
			}
		}

		function setFindPanelOpen(open) {
			setFoldOpen($('#word-fold'), open);
		}

		function fillEditor(el, text) {
			if (!el) return;
			// Don't clobber while the user is typing in this field
			if (document.activeElement === el) return;
			// Never wipe a filled preview with empty/missing session text (light payloads omit it)
			if ((text == null || text === '') && el.value) return;
			var next = text || '';
			if (el.value !== next) {
				el.value = next;
				if (el.id === 'sfb-preview') invalidateSfbParaIndex();
			}
		}

		function renderSfbPreview() {
			fillEditor($('#sfb-preview'), state.session && state.session.text);
		}

		/** Rebuild SFB on server from document (textStale after one-by-one) and show it. */
		function refreshSfbFromServer() {
			if (!state.session || !routes.text) return Promise.resolve(null);
			var st = $('#text-save-status');
			if (st) st.textContent = 'Опресняване…';
			return api(routes.text, {
				method: 'POST',
				body: { refresh: true }
			}).then(function (data) {
				if (!data || !data.ok) {
					if (st) st.textContent = (data && data.error) || 'Грешка';
					return data;
				}
				setSession(data.session, {
					keepWord: true,
					skipWordRender: true,
					skipFindList: true
				});
				var prev = $('#sfb-preview');
				if (prev && document.activeElement !== prev && data.session && data.session.text != null) {
					prev.value = data.session.text;
				}
				if (st) st.textContent = 'Опреснено';
				return data;
			}).catch(function (err) {
				if (st) st.textContent = String(err);
				return null;
			});
		}

		/** Reload Word editor + SFB from server document (fixes stale DOM after replace/apply). */
		function refreshEditorFromServer() {
			if (!state.session || !routes.text) return Promise.resolve(null);
			var st = $('#word-save-status');
			return withBusy('Опресняване', 'Редакторът се презарежда от сървъра…', function () {
				if (st) st.textContent = 'Опресняване…';
				return api(routes.text, {
					method: 'POST',
					body: { refresh: true, withEditor: true }
				}).then(function (data) {
					if (!data || !data.ok) {
						if (st) st.textContent = (data && data.error) || 'Грешка';
						toast((data && data.error) || 'Неуспешно опресняване');
						return data;
					}
					state.wordDirty = false;
					state.checkedPids = {};
					setSession(data.session, {
						skipWordRender: true,
						skipFindList: true,
						skipSfbPreview: true
					});
					return renderWordView().then(function () {
						var prev = $('#sfb-preview');
						if (prev && data.session && data.session.text != null) {
							prev.value = data.session.text;
						}
						if (st) st.textContent = 'Опреснено';
						var dropped = data.session && data.session.dedupeDropped;
						toast(dropped
							? ('Опреснено · махнати дублирани редове: ' + dropped)
							: 'Редакторът е опреснен');
						return data;
					});
				}).catch(function (err) {
					if (st) st.textContent = String(err);
					toast(String(err));
					return null;
				});
			});
		}

		function renderCheckView() {
			var el = $('#check-view');
			var text = state.session && state.session.text;
			// Force fill even if textarea already has a short leftover (e.g. only I>…I$)
			if (el && text != null && text !== '' && el.value !== text) {
				el.value = text;
			} else {
				fillEditor(el, text);
			}
		}

		function currentEditorText() {
			if (state.screen === 'check' && $('#check-view')) return $('#check-view').value;
			if ($('#sfb-preview')) return $('#sfb-preview').value;
			return (state.session && state.session.text) || '';
		}

		function saveText(statusEl) {
			if (!state.session) { toast('Няма файл'); return Promise.resolve(); }
			// Format screen: Word markers are authoritative. Saving the SFB textarea
			// alone used to overwrite text.sfb with a stale preview (>> → >).
			if (state.screen === 'format' && state.session.kind !== 'txt' && $('#word-view')) {
				if (statusEl) statusEl.textContent = 'Запис…';
				state.wordDirty = true; // force push of current DOM markers
				return saveWordEditor(false).then(function (data) {
					if (!data || !data.ok) {
						if (statusEl) statusEl.textContent = (data && data.error) || 'Грешка';
						return data;
					}
					if (statusEl) statusEl.textContent = 'Записано';
					return data;
				});
			}
			var text = currentEditorText();
			if (!String(text || '').trim()) {
				toast('Превюто е празно — опреснявам SFB от документа…');
				return refreshSfbFromServer();
			}
			if (statusEl) statusEl.textContent = 'Запис…';
			return api(routes.text, {
				method: 'POST',
				body: { text: text }
			}).then(function (data) {
				if (!data.ok) {
					if (statusEl) statusEl.textContent = data.error || 'Грешка';
					toast(data.error || 'Грешка при запис');
					return;
				}
				setSession(data.session);
				if (statusEl) statusEl.textContent = 'Записано';
				toast('Текстът е записан');
			});
		}

		/* ——— Live search / info ——— */
		function fillSelect(sel, pairs, selected) {
			if (!sel) return;
			var opts = [['', '—']].concat(pairs || []);
			sel.innerHTML = opts.map(function (p) {
				var code = p[0], label = p[1];
				return '<option value="' + esc(code) + '"' + (code === selected ? ' selected' : '') + '>' + esc(label) + '</option>';
			}).join('');
		}

		function normQ(s) { return String(s || '').toLowerCase(); }
		function filterNoms(list, q, limit) {
			q = normQ(q).trim();
			var out = [];
			for (var i = 0; i < list.length; i++) {
				var item = list[i];
				var code = item.code || item[0];
				var label = item.label || item[1];
				if (!q || normQ(label).indexOf(q) !== -1 || normQ(code).indexOf(q) !== -1) {
					out.push({ code: code, label: label });
					if (out.length >= (limit || 40)) break;
				}
			}
			return out;
		}
		function renderDrop(ul, items, emptyMsg) {
			if (!items.length) {
				ul.innerHTML = '<li class="muted">' + esc(emptyMsg || 'Няма съвпадения') + '</li>';
			} else {
				ul.innerHTML = items.map(function (it, i) {
					return '<li data-code="' + esc(it.code) + '" data-label="' + esc(it.label) + '"' +
						(i === 0 ? ' class="is-active"' : '') + '>' + esc(it.label) +
						'<span class="code">' + esc(it.code) + '</span></li>';
				}).join('');
			}
			ul.classList.add('is-open');
		}
		function closeDrop(ul) { ul.classList.remove('is-open'); ul.innerHTML = ''; }

		function setCategory(code, label) {
			$('#cat-value').value = code || '';
			var picked = $('#cat-picked');
			var clear = $('#cat-clear');
			if (code) {
				picked.innerHTML = 'Избрано: <strong>' + esc(label) + '</strong> <span class="code">(' + esc(code) + ')</span> ';
				picked.appendChild(clear);
				clear.hidden = false;
			} else {
				picked.textContent = 'Няма избрана категория ';
				picked.appendChild(clear);
				clear.hidden = true;
			}
			$('#cat-search').value = '';
			closeDrop($('#cat-drop'));
			refreshInfoPreview();
		}

		function renderLabelChips() {
			var box = $('#lab-chips');
			var keys = Object.keys(selectedLabels);
			if (!keys.length) {
				box.innerHTML = '<span class="muted small">Няма избрани етикети</span>';
				return;
			}
			box.innerHTML = '';
			keys.forEach(function (code) {
				var chip = document.createElement('span');
				chip.className = 'ls-chip';
				chip.innerHTML = esc(selectedLabels[code]) + ' <span class="code">' + esc(code) + '</span> ';
				var btn = document.createElement('button');
				btn.type = 'button';
				btn.textContent = '×';
				btn.onclick = function () {
					delete selectedLabels[code];
					renderLabelChips();
					refreshInfoPreview();
				};
				chip.appendChild(btn);
				box.appendChild(chip);
			});
		}

		function infoVal(key) {
			if (key === 'labels') return Object.keys(selectedLabels).join(',');
			var n = $('#info-form [data-info="' + key + '"]');
			return n ? String(n.value || '').trim() : '';
		}

		function buildInfoBlock() {
			var credit = (infoVal('credit') || 'Сканиране, корекция и форматиране:').trim();
			var keys = ['orig_author','orig_lang','orig_series','series','sernr','orig_title','year','pub_series','pub_sernr','pub_year','translator','trans_year','id','book_id','type','category','labels','isbn','biblioman_id'];
			var lines = ['I>'];
			keys.forEach(function (k) {
				var v = infoVal(k);
				if (v) lines.push('\t$' + k + '=' + v);
			});
			if (credit) { lines.push(''); lines.push('\t' + credit); }
			lines.push('I$');
			return lines.join('\n');
		}

		function buildSmallBlock() {
			if (!state.smallBlock) return '';
			var lines = [];
			var t = $('#info-work-type');
			var y = $('#info-work-year');
			var i = $('#info-work-id');
			if (t && t.value) lines.push('\t$type=' + t.value);
			if (y && y.value.trim()) lines.push('\t$year=' + y.value.trim());
			if (i && i.value.trim()) lines.push('\t$id=' + i.value.trim());
			return lines.join('\n') || '(няма попълнени полета)';
		}

		function refreshInfoPreview() {
			var prev = $('#info-file-preview');
			if (prev) prev.textContent = buildInfoBlock();
			var wprev = $('#info-work-preview');
			if (wprev) wprev.textContent = state.smallBlock ? buildSmallBlock() : '(без малък блок)';
		}

		function setSmallBlock(on) {
			state.smallBlock = !!on;
			$('#btn-small-yes').classList.toggle('btn-primary', on);
			$('#btn-small-no').classList.toggle('btn-primary', !on);
			$('#info-per-work').style.display = on ? 'block' : 'none';
			refreshInfoPreview();
		}

		function setupInfoScreen() {
			var pill = $('#info-mode-pill');
			if (pill) {
				var modeLabel = MODE_LABELS[state.mode] || state.mode || '';
				if (modeLabel) {
					pill.textContent = modeLabel;
					pill.hidden = false;
				} else {
					pill.textContent = '';
					pill.hidden = true;
				}
				var extra = INFO_HINTS[state.mode] || '';
				if (extra) pill.setAttribute('title', extra);
				else pill.removeAttribute('title');
			}
			$('#info-multi-opt').style.display = state.mode === 'multi' ? 'block' : 'none';
			var typeSel = $('#info-form [data-info="type"]');
			if (typeSel) {
				if (state.mode === 'gamebook') {
					typeSel.value = 'gamebook';
					typeSel.disabled = true;
					typeSel.title = 'В режим книга-игра типът е задължително gamebook';
				} else {
					typeSel.disabled = false;
					typeSel.title = '';
				}
			}
			var workType = $('#info-work-type');
			if (workType && state.mode === 'gamebook') {
				workType.value = 'gamebook';
			}
			setSmallBlock(state.smallBlock);
			refreshInfoPreview();
		}

		function initInfoForm() {
			fillSelect($('#info-form [data-info="orig_lang"]'), NOM_LANG, '');
			fillSelect($('#info-form [data-info="type"]'), NOM_WORK, '');
			fillSelect($('#info-work-type'), NOM_WORK, '');
			renderLabelChips();

			var catInput = $('#cat-search'), catDrop = $('#cat-drop');
			var labInput = $('#lab-search'), labDrop = $('#lab-drop');
			var catTip = $('#cat-tip');
			if (catTip) {
				var catTipBase = 'Live search от базата; във файла — EN код';
				var catTipExtra = NOM_CAT.length ? (NOM_CAT.length + ' категории') : 'няма категории';
				catTip.setAttribute('data-tip', catTipBase + ' · ' + catTipExtra);
				catTip.setAttribute('aria-label', catTipBase + ' · ' + catTipExtra);
			}
			catInput.addEventListener('input', function () { renderDrop(catDrop, filterNoms(NOM_CAT, catInput.value, 300)); });
			catInput.addEventListener('focus', function () { renderDrop(catDrop, filterNoms(NOM_CAT, catInput.value, 300)); });
			catDrop.addEventListener('mousedown', function (e) {
				var li = e.target.closest('li[data-code]');
				if (!li) return;
				e.preventDefault();
				setCategory(li.getAttribute('data-code'), li.getAttribute('data-label'));
			});
			$('#cat-clear').onclick = function () { setCategory('', ''); };

			labInput.addEventListener('input', function () {
				renderDrop(labDrop, filterNoms(NOM_LABELS, labInput.value, 50).filter(function (it) { return !selectedLabels[it.code]; }));
			});
			labInput.addEventListener('focus', function () {
				renderDrop(labDrop, filterNoms(NOM_LABELS, labInput.value, 50).filter(function (it) { return !selectedLabels[it.code]; }));
			});
			labDrop.addEventListener('mousedown', function (e) {
				var li = e.target.closest('li[data-code]');
				if (!li) return;
				e.preventDefault();
				var code = li.getAttribute('data-code');
				selectedLabels[code] = li.getAttribute('data-label');
				labInput.value = '';
				closeDrop(labDrop);
				renderLabelChips();
				refreshInfoPreview();
			});
			document.addEventListener('click', function (e) {
				if (!e.target.closest('#cat-ls')) closeDrop(catDrop);
				if (!e.target.closest('#lab-ls')) closeDrop(labDrop);
			});

			$$('#info-form [data-info]').forEach(function (inp) {
				inp.addEventListener('input', refreshInfoPreview);
				inp.addEventListener('change', refreshInfoPreview);
			});
			['info-work-type', 'info-work-year', 'info-work-id'].forEach(function (id) {
				var n = document.getElementById(id);
				if (n) { n.addEventListener('input', refreshInfoPreview); n.addEventListener('change', refreshInfoPreview); }
			});
			refreshInfoPreview();
		}

		/* ——— Format one-by-one ——— */
		function pendingAutoFindings() {
			var findings = (state.session && state.session.findings) || [];
			return findings.filter(function (f) {
				return f.status === 'pending' && !f.manual;
			});
		}

		function openFormatModal(finding) {
			if (!finding) return;
			state.currentFinding = finding;
			$('#format-meta').textContent = (finding.label || '') + (finding.group ? ' · ' + finding.group : '');
			$('#format-fragment').textContent = finding.fragment || '';
			$('#format-to-sfb').textContent = finding.toSfb || '';
			var modal = $('#modal-format');
			modal.classList.add('is-open');
			// Keep progress strip visible if a previous apply/skip is still saving
			if (findApplyPending > 0) setFindApplyProgress();
		}

		function closeModals() {
			$$('.modal-backdrop', root).forEach(function (m) { m.classList.remove('is-open'); });
		}

		function advanceAfterOneFinding(appliedId, mode, label) {
			closeModals();
			if (mode === 'apply_rest') {
				renderFindList();
				toast('Приложени всички от вида „' + label + '“');
				return;
			}
			patchFindListAfterOne(appliedId);
			var next = nextPendingFinding(appliedId);
			if (next) {
				state.oneByOneIdx = 0;
				focusFinding(next, true);
			} else {
				renderFindList();
				toast('Готово — няма повече чакащи');
			}
		}

		/**
		 * Background apply/skip — buffer rapid clicks into one HTTP batch.
		 * (One request per click was freezing the modal on big books.)
		 */
		var findApplyPendingOps = []; // { mode, id }
		var findApplyFlushTimer = null;
		var findApplyFlushing = false;
		var findApplyPending = 0;

		function findApplyBusyCount() {
			return findApplyPendingOps.length + (findApplyFlushing ? 1 : 0);
		}

		function setFindApplyProgress(msg) {
			var modal = $('#modal-format');
			var bar = $('#format-progress');
			var barMsg = $('#format-progress-msg');
			var chip = $('#sfb-find-progress');
			var chipMsg = $('#sfb-find-progress-msg');
			var n = findApplyBusyCount();
			var busy = n > 0;
			var modalOpen = !!(modal && modal.classList.contains('is-open'));
			var text = msg || (n > 1
				? ('Записват се ' + n + ' промени…')
				: (busy ? 'Записва се в документа…' : ''));
			if (barMsg) barMsg.textContent = text;
			if (chipMsg) chipMsg.textContent = text;
			if (bar) bar.hidden = !(busy && modalOpen);
			if (chip) chip.hidden = !(busy && !modalOpen);
			if (modal) modal.classList.toggle('is-working', busy);
			root.classList.toggle('is-find-working', busy);
			findApplyPending = n;
		}

		function queueFindApplyOp(mode, id) {
			findApplyPendingOps.push({ mode: mode, id: id });
			setFindApplyProgress();
			clearTimeout(findApplyFlushTimer);
			// Short debounce — gather rapid Приложи/Пропусни into one request
			findApplyFlushTimer = setTimeout(flushFindApplyOps, 90);
			if (findApplyPendingOps.length >= 25) {
				clearTimeout(findApplyFlushTimer);
				flushFindApplyOps();
			}
		}

		function flushFindApplyOps() {
			if (findApplyFlushing) return;
			if (!findApplyPendingOps.length) {
				setFindApplyProgress();
				return;
			}
			findApplyFlushing = true;
			var batch = findApplyPendingOps.splice(0, 40);
			var skipIds = [];
			var applyIds = [];
			batch.forEach(function (op) {
				if (!op || !op.id) return;
				if (op.mode === 'skip') skipIds.push(op.id);
				else applyIds.push(op.id);
			});
			setFindApplyProgress(applyIds.length && skipIds.length
				? ('Записват се ' + batch.length + ' промени…')
				: (applyIds.length
					? (applyIds.length > 1 ? ('Прилагат се ' + applyIds.length + '…') : 'Прилага се…')
					: (skipIds.length > 1 ? ('Пропускат се ' + skipIds.length + '…') : 'Пропускът се записва…')));

			var chain = Promise.resolve({ ok: true });
			if (skipIds.length) {
				chain = chain.then(function () {
					return api(routes.apply, { method: 'POST', body: { mode: 'skip', ids: skipIds } });
				}).then(function (data) {
					if (!data || !data.ok) {
						toast((data && data.error) || 'Пропускът не се записа');
						return;
					}
					setSession(data.session, {
						keepWord: true,
						skipWordRender: true,
						skipFindList: true,
						skipSfbPreview: true
					});
				});
			}
			if (applyIds.length) {
				chain = chain.then(function () {
					var prep = state.wordDirty ? ensureWordSynced() : Promise.resolve({ ok: true });
					return prep.then(function (saved) {
						if (saved && saved.ok === false) {
							toast((saved && saved.error) || 'Неуспешен запис преди прилагане');
							return null;
						}
						return api(routes.apply, {
							method: 'POST',
							body: { mode: 'apply', ids: applyIds }
						});
					}).then(function (data) {
						if (!data) return;
						if (!data.ok) {
							toast((data && data.error) || 'Не се записа на сървъра');
							return;
						}
						state.wordDirty = false;
						setSession(data.session, {
							keepWord: false,
							patchWord: true,
							skipFindList: true,
							skipSfbPreview: true
						});
					});
				});
			}
			chain.catch(function (err) {
				toast(String(err));
			}).then(function () {
				findApplyFlushing = false;
				setFindApplyProgress();
				if (findApplyPendingOps.length) flushFindApplyOps();
			});
		}

		function applyFinding(mode) {
			var f = state.currentFinding;
			if (!f) {
				toast('Няма избрано намиране');
				return;
			}
			var applyBtn = $('#format-apply');
			var skipBtn = $('#format-skip');
			var restBtn = $('#format-rest');
			[applyBtn, skipBtn, restBtn].forEach(function (b) { if (b) b.disabled = true; });
			var label = f.label || f.kind || 'находки';
			var appliedId = f.id;
			var appliedPid = f.paraId || '';
			var kind = f.kind || '';

			function markLocalStatus(status) {
				f.status = status;
				if (state.session && state.session.findings) {
					state.session.findings.forEach(function (x) {
						if (x && x.id === appliedId) x.status = status;
					});
				}
				if (state.session && state.session.findCounts && state.session.findCounts.pending > 0) {
					state.session.findCounts.pending -= 1;
				}
			}

			function unlockBtns() {
				[applyBtn, skipBtn, restBtn].forEach(function (b) { if (b) b.disabled = false; });
			}

			// Skip + single Apply: optimistic UI first; server write is batched
			if (mode === 'skip' || mode === 'apply') {
				markLocalStatus(mode === 'skip' ? 'skipped' : 'applied');
				if (appliedPid) refreshParaFindingMarks(appliedPid);
				state.currentFinding = null;
				unlockBtns();
				advanceAfterOneFinding(appliedId, mode, label);
				queueFindApplyOp(mode, appliedId);
				return;
			}

			// Bulk „оттук нататък“ / apply_all — sync only if there are local edits
			var run = function () {
				var prep = state.wordDirty ? ensureWordSynced() : Promise.resolve({ ok: true });
				return prep.then(function (saved) {
					if (saved && saved.ok === false) {
						toast((saved && saved.error) || 'Неуспешен запис преди прилагане');
						return null;
					}
					return api(routes.apply, {
						method: 'POST',
						body: { mode: mode, ids: [f.id] }
					});
				}).then(function (data) {
					unlockBtns();
					if (!data) return;
					if (!data.ok) { toast(data.error || 'Грешка при прилагане'); return; }
					state.wordDirty = false;
					state.currentFinding = null;
					setSession(data.session, { keepWord: false, skipWordRender: true, skipFindList: true });
					return renderWordView().then(function () {
						updateFindCountsUi();
						advanceAfterOneFinding(appliedId, mode, label);
					});
				}).catch(function (err) {
					unlockBtns();
					toast(String(err));
				});
			};
			closeModals();
			withBusy(
				'Прилагане накуп',
				(kind ? ('„' + label + '“') : 'Находки') + ' — работи се…',
				run
			);
		}

		/* ——— Check: list + filters + modal (same pattern as format findings) ——— */
		function allIssues() {
			return (state.session && state.session.issues) || [];
		}

		function filteredIssues() {
			var issues = allIssues();
			var filter = state.checkFilter || 'pending';
			return issues.filter(function (i) {
				var st = i.status || 'pending';
				if (filter === 'all') return true;
				if (filter === 'pending') return st === 'pending';
				if (filter === 'critical') {
					return st === 'pending' && (i.severity || '') === 'critical';
				}
				if (filter.indexOf('kind:') === 0) {
					return st === 'pending' && (i.kind || '') === filter.slice(5);
				}
				if (filter.indexOf('label:') === 0) {
					return st === 'pending' && (i.label || '') === filter.slice(6);
				}
				if (filter.indexOf('src:') === 0) {
					return st === 'pending' && (i.source || '') === filter.slice(4);
				}
				return st === 'pending';
			});
		}

		function renderCheckFilters() {
			var box = $('#check-filters');
			if (!box) return;
			var issues = allIssues();
			var pending = issues.filter(function (i) { return (i.status || 'pending') === 'pending'; });
			var criticalN = pending.filter(function (i) { return (i.severity || '') === 'critical'; }).length;
			var byKind = {};
			var byLabel = {};
			pending.forEach(function (i) {
				var k = i.kind || 'other';
				if (!byKind[k]) byKind[k] = { n: 0, label: i.label || k };
				byKind[k].n++;
				// Drill-down for typography / paragraph noise (изречение, маркер, тире, абзац…)
				if (k === 'typography' || k === 'paragraph') {
					var lab = i.label || '';
					if (lab) byLabel[lab] = (byLabel[lab] || 0) + 1;
				}
			});
			var chips = [
				{ id: 'pending', label: 'Чакащи', n: pending.length },
				{ id: 'all', label: 'Всички', n: issues.length }
			];
			if (criticalN) {
				chips.splice(1, 0, { id: 'critical', label: 'Критични', n: criticalN, critical: true });
			}
			var kindOrder = ['modifier', 'structure', 'block', 'toc', 'quote', 'latin', 'typography', 'paragraph', 'blank', 'word', 'digit', 'footnote', 'info', 'image', 'gamebook', 'summary'];
			var kindLabels = {
				modifier: 'модификатори', structure: 'структура', block: 'блокове',
				toc: 'TOC', quote: 'кавички', latin: 'латиница',
				typography: 'типография', paragraph: 'абзац', blank: 'единичен празен',
				word: 'думи', digit: 'цифри', footnote: 'бележки',
				info: 'инфо', image: 'картинки', gamebook: 'книга-игра', summary: 'още…'
			};
			Object.keys(byKind).sort(function (a, b) {
				var ia = kindOrder.indexOf(a); var ib = kindOrder.indexOf(b);
				if (ia < 0) ia = 100; if (ib < 0) ib = 100;
				if (ia !== ib) return ia - ib;
				return a.localeCompare(b);
			}).forEach(function (k) {
				chips.push({ id: 'kind:' + k, label: kindLabels[k] || byKind[k].label, n: byKind[k].n });
			});
			// Label chips under typography (so „изречение“ / „маркер“ / „абзац“ are one click)
			var labelOrder = ['абзац', 'изречение', 'реч', 'маркер', 'тире', 'тирета', 'многоточие', 'точки', 'интервал', 'интервали', 'кавички', 'дефис', 'апостроф', 'ер', 'регистър', 'смес', 'малка буква', 'само число', '_ в дума'];
			Object.keys(byLabel).sort(function (a, b) {
				var ia = labelOrder.indexOf(a); var ib = labelOrder.indexOf(b);
				if (ia < 0) ia = 100; if (ib < 0) ib = 100;
				if (ia !== ib) return ia - ib;
				if (byLabel[b] !== byLabel[a]) return byLabel[b] - byLabel[a];
				return a.localeCompare(b);
			}).forEach(function (lab) {
				chips.push({ id: 'label:' + lab, label: lab, n: byLabel[lab] });
			});
			box.innerHTML = chips.map(function (c) {
				var on = state.checkFilter === c.id ? ' is-active' : '';
				var cls = c.id.indexOf('label:') === 0 ? ' find-chip-label' : '';
				if (c.critical || c.id === 'critical') cls += ' find-chip-critical';
				return '<button type="button" class="find-chip' + cls + on + '" data-check-filter="' + esc(c.id) + '">' +
					esc(c.label) + ' <em>' + c.n + '</em></button>';
			}).join('');
			var countEl = $('#check-count');
			if (countEl) {
				countEl.textContent = pending.length + ' чакащи / ' + issues.length +
					(criticalN ? (' · ' + criticalN + ' критични') : '');
			}
			var nextBtn = $('#btn-check-next');
			if (nextBtn) nextBtn.disabled = pending.length === 0;
		}

		function renderCheckList() {
			var list = $('#check-list');
			if (!list) return;
			renderCheckFilters();
			var issues = allIssues();
			var view = filteredIssues();
			if (!issues.length) {
				list.innerHTML = '<li class="muted">Няма забележки — пусни „Стартирай проверката“.</li>';
				return;
			}
			if (!view.length) {
				list.innerHTML = '<li class="muted">Няма редове за този филтър.</li>';
				return;
			}
			var limit = Math.max(80, state.checkListLimit || 80);
			var html = '';
			var lastGroup = null;
			view.slice(0, limit).forEach(function (issue) {
				var g = issue.group || issue.source || issue.kind || '';
				if (g && g !== lastGroup) {
					lastGroup = g;
					html += '<li class="group-label">' + esc(g) + '</li>';
				}
				var kindCls = 'kind';
				if (issue.status === 'fixed' || issue.status === 'applied') kindCls += ' done';
				if (issue.status === 'skipped') kindCls += ' skipped';
				if ((issue.severity || '') === 'critical') kindCls += ' critical';
				var active = state.activeIssueId === issue.id ? ' is-active' : '';
				var rowCls = 'find-row' + active;
				if ((issue.severity || '') === 'critical') rowCls += ' is-critical';
				var frag = issueListFrag(issue);
				html += '<li class="' + rowCls + '" data-iid="' + esc(issue.id) + '" tabindex="0">' +
					'<span class="' + kindCls + '">' + esc(issue.label || issue.kind || '') + '</span>' +
					'<span class="frag">' + frag + '</span>' +
					'<span class="muted small">' + esc(issue.status || 'pending') + '</span></li>';
			});
			if (view.length > limit) {
				var left = view.length - limit;
				html += '<li class="find-row check-list-more" data-check-more="1" tabindex="0" title="Покажи още">' +
					'<span class="kind">…</span>' +
					'<span class="frag">още ' + left + ' — кликни за още 80</span>' +
					'<span class="muted small">' +
					'<button type="button" class="btn-sfb" data-check-more-step="80">+80</button> ' +
					'<button type="button" class="btn-sfb" data-check-more-all="1">всички</button>' +
					'</span></li>';
			}
			list.innerHTML = html;
		}

		/**
		 * List row text: show the exact hit first («soda»), then a short mark.
		 * Using only ±1-line snippet made 40 latin rows on one footnote look identical.
		 */
		function issueListFrag(issue) {
			var hit = String(issue.hit || '').replace(/\s+/g, ' ').trim();
			var mark = String(issue.mark || '').replace(/\s+/g, ' ').trim();
			var snip = String(issue.snippet || issue.fragment || '').replace(/\n/g, ' ↵ ').replace(/\s+/g, ' ').trim();
			var kind = issue.kind || '';
			var shortKinds = { latin: 1, digit: 1, typography: 1, quote: 1, word: 1, modifier: 1 };
			if (shortKinds[kind] && hit) {
				var hitCls = 'hit-word' + (kind === 'latin' ? ' hit-latin' : '');
				var bit = '<b class="' + hitCls + '">' + esc(hit) + '</b>';
				var ctx = '';
				if (mark && mark !== hit) ctx = mark;
				else if (snip && snip !== hit) ctx = snip;
				if (ctx) {
					if (ctx.length > 100) ctx = ctx.slice(0, 97) + '…';
					bit += ' <span class="frag-ctx">' + esc(ctx) + '</span>';
				}
				return bit;
			}
			var frag = snip || hit || '';
			if (frag.length > 160) frag = frag.slice(0, 157) + '…';
			return esc(frag);
		}

		function issueById(id) {
			var issues = allIssues();
			for (var i = 0; i < issues.length; i++) {
				if (issues[i].id === id) return issues[i];
			}
			return null;
		}

		/** Short window around hit/mark — never put a chapter in the modal. */
		function checkEditWindow(issue) {
			if (!issue) return '';
			if (issue.replace) return String(issue.replace);
			var mark = String(issue.mark || '').trim();
			var hit = String(issue.hit || '').trim();
			var snip = String(issue.snippet || '').trim();
			if (mark) return mark;
			if (snip && snip.length <= 280) return snip;
			if (hit && snip && snip.indexOf(hit) >= 0) {
				var at = snip.indexOf(hit);
				var pad = 90;
				var a = Math.max(0, at - pad);
				var b = Math.min(snip.length, at + hit.length + pad);
				return (a > 0 ? '…' : '') + snip.slice(a, b) + (b < snip.length ? '…' : '');
			}
			if (hit) return hit;
			if (snip.length > 280) return snip.slice(0, 277) + '…';
			return snip;
		}

		/** Blue = default hit; yellow = latin (OCR letter hunt). */
		function paintCheckFragment(issue) {
			var el = $('#check-fragment');
			if (!el) return;
			var snippet = checkEditWindow(issue);
			var mark = String(issue.mark || issue.hit || '');
			var kind = issue.kind || '';
			var cls = kind === 'latin' ? 'hit-mark hit-latin' : 'hit-mark';
			if (!snippet) {
				el.textContent = '';
				return;
			}
			if (!mark) {
				el.textContent = snippet;
				return;
			}
			var at = snippet.indexOf(mark);
			if (at < 0 && issue.hit) {
				mark = String(issue.hit);
				at = snippet.indexOf(mark);
			}
			if (at < 0) {
				el.textContent = snippet;
				return;
			}
			el.innerHTML = esc(snippet.slice(0, at))
				+ '<mark class="' + cls + '">' + esc(mark) + '</mark>'
				+ esc(snippet.slice(at + mark.length));
		}

		function openCheckModal(issue) {
			if (!issue) return;
			state.currentIssue = issue;
			state.activeIssueId = issue.id;
			var meta = $('#check-meta');
			var sev = (issue.severity || '') === 'critical' ? 'Критично · ' : '';
			var sug = issue.suggestion ? 'Предложение · ' : '';
			meta.textContent = sev + sug + (issue.source || '') + ' · ' + (issue.message || '');
			meta.classList.toggle('is-critical', (issue.severity || '') === 'critical');
			paintCheckFragment(issue);
			var edit = $('#check-edit');
			var win = checkEditWindow(issue);
			issue._editNeedle = win; // what we show = what Запиши replaces
			edit.value = win;
			var modal = $('#modal-check');
			modal.classList.add('is-open');
			modal.classList.toggle('is-critical', (issue.severity || '') === 'critical');
			var body = modal.querySelector('.modal-body');
			if (body) body.scrollTop = 0;
			var applyBtn = $('#check-apply');
			if (applyBtn) {
				applyBtn.hidden = issue.actionable === false;
				applyBtn.disabled = issue.actionable === false;
			}
			var list = $('#check-list');
			if (list) {
				$$('#check-list .find-row').forEach(function (r) { r.classList.remove('is-active'); });
				var row = list.querySelector('.find-row[data-iid="' + issue.id + '"]');
				if (row) {
					row.classList.add('is-active');
					row.scrollIntoView({ block: 'nearest' });
				} else {
					renderCheckList();
				}
			}
			var selNeedle = issue.mark || issue.hit || '';
			if (edit && selNeedle) {
				var epos = edit.value.indexOf(selNeedle);
				if (epos >= 0) {
					edit.focus();
					edit.setSelectionRange(epos, epos + selNeedle.length);
				} else {
					edit.focus();
				}
			}
		}

		function nextIssue(afterId) {
			var issues = allIssues();
			var start = 0;
			var after = afterId || state.activeIssueId;
			if (after) {
				for (var i = 0; i < issues.length; i++) {
					if (issues[i].id === after) { start = i + 1; break; }
				}
			}
			var pick = null;
			for (var j = start; j < issues.length; j++) {
				if ((issues[j].status || 'pending') === 'pending') { pick = issues[j]; break; }
			}
			if (!pick) {
				for (var k = 0; k < start; k++) {
					if ((issues[k].status || 'pending') === 'pending') { pick = issues[k]; break; }
				}
			}
			if (!pick) {
				toast('Няма повече чакащи забележки');
				$('#btn-check-next').disabled = true;
				renderCheckList();
				return;
			}
			openCheckModal(pick);
		}

		function patchCheckListAfterOne(iid) {
			renderCheckFilters();
			var list = $('#check-list');
			if (!list || !iid) return;
			var row = list.querySelector('.find-row[data-iid="' + iid + '"]');
			if (row) {
				var prev = row.previousElementSibling;
				row.parentNode.removeChild(row);
				if (prev && prev.classList.contains('group-label')) {
					var next = prev.nextElementSibling;
					if (!next || next.classList.contains('group-label') || next.classList.contains('muted')) {
						prev.parentNode.removeChild(prev);
					}
				}
			}
		}

		/* ——— Style find in word view ——— */
		var findNav = { mode: null, nodes: [], idx: -1 };
		var STYLE_FIND = {
			italic: '.w-italic',
			underline: '.w-underline',
			bold: '.w-bold',
			strike: '.w-strike',
			sup: '.w-sup, sup',
			sub: '.w-sub, sub'
		};

		function jumpFind(delta) {
			if (!findNav.nodes.length) return;
			findNav.idx = (findNav.idx + delta + findNav.nodes.length) % findNav.nodes.length;
			$$('#word-view .style-hit').forEach(function (n) { n.classList.remove('style-hit'); });
			var node = findNav.nodes[findNav.idx];
			node.classList.add('style-hit');
			var para = node.closest('[data-pid]');
			if (para) {
				state.selectedPid = para.getAttribute('data-pid');
				updateParaSelUi();
			}
			node.scrollIntoView({ block: 'center', behavior: 'smooth' });
			$('#find-status').textContent = (findNav.idx + 1) + '/' + findNav.nodes.length;
		}

		function startStyleFind(kind) {
			var sel = STYLE_FIND[kind];
			if (!sel) return;
			$$('#find-bar [data-find-style]').forEach(function (b) { b.classList.remove('is-active'); });
			var btn = $('#find-bar [data-find-style="' + kind + '"]');
			if (btn) btn.classList.add('is-active');
			findNav.nodes = $$('#word-view ' + sel);
			findNav.idx = -1;
			if (!findNav.nodes.length) {
				$('#find-status').textContent = '0';
				toast('Няма намерени');
				return;
			}
			jumpFind(1);
		}

		function setExpanded(on) {
			$('#doc-workspace').classList.toggle('is-expanded', on);
			document.body.classList.toggle('sfb-doc-expanded', on);
			var wordFold = $('#word-fold');
			if (on && wordFold) setFoldOpen(wordFold, true);
		}

		function paraHasStructureMarker(para) {
			if (!para) return false;
			var lineMk = para.getAttribute('data-marker') || '';
			if (lineMk && (isLineMarker(lineMk) || isBlockMarker(lineMk))) return true;
			if (para.getAttribute('data-fline') === '1') return true;
			if (para.getAttribute('data-block')) return true;
			var blocks = para.getAttribute('data-blocks') || '';
			if (blocks && blocks !== '[]' && blocks !== '') return true;
			return !!(para.querySelector && para.querySelector('.mk'));
		}

		function visibleWordParas() {
			return $$('#word-view .para').filter(function (p) {
				return !p.classList.contains('is-view-hidden');
			});
		}

		function applyViewFilter() {
			var mode = state.viewFilter || 'all';
			var q = String(state.viewFilterQ || '').trim().toLowerCase();
			var total = 0;
			var shown = 0;
			$$('#word-view .para').forEach(function (para) {
				total++;
				var keep = true;
				if (mode === 'markers') {
					keep = paraHasStructureMarker(para);
				} else if (mode === 'tables') {
					keep = para.getAttribute('data-ptype') === 'table' || para.classList.contains('w-table');
				} else if (mode === 'images') {
					keep = para.getAttribute('data-ptype') === 'image'
						|| para.classList.contains('w-img')
						|| !!para.getAttribute('data-image');
				}
				if (keep && q) {
					var body = paraBodyText(para).toLowerCase();
					var mk = (para.getAttribute('data-marker') || '') + ' ' + (para.getAttribute('data-block') || '');
					keep = body.indexOf(q) !== -1 || mk.toLowerCase().indexOf(q) !== -1;
				}
				para.classList.toggle('is-view-hidden', !keep);
				if (keep) shown++;
			});
			$$('[data-view-filter]').forEach(function (btn) {
				btn.classList.toggle('is-active', btn.getAttribute('data-view-filter') === mode);
			});
			var st = $('#view-filter-status');
			if (st) {
				if (mode === 'markers') {
					st.textContent = shown + (q ? ' съвпадения' : ' маркера') + ' / ' + total;
				} else if (mode === 'tables') {
					st.textContent = shown + ' таблици / ' + total;
				} else if (mode === 'images') {
					st.textContent = shown + ' картинки / ' + total;
				} else if (q) {
					st.textContent = shown + ' / ' + total;
				} else {
					st.textContent = '';
				}
			}
			var tv = $('#tables-view-status');
			if (tv) {
				tv.textContent = mode === 'tables' ? (shown + ' видими') : '';
			}
			var iv = $('#images-view-status');
			if (iv) {
				iv.textContent = mode === 'images' ? (shown + ' видими') : '';
			}
			var box = $('#word-view');
			if (box) {
				box.classList.toggle('is-markers-only', mode === 'markers');
				box.classList.toggle('is-tables-only', mode === 'tables');
				box.classList.toggle('is-images-only', mode === 'images');
			}
			updateViewFilterHint(mode, shown, total, q);
			if (st) {
				st.classList.toggle('is-filter-on', mode !== 'all' || !!q);
				st.classList.toggle('is-empty-filter', total > 0 && shown === 0 && (mode !== 'all' || !!q));
			}
		}

		function viewFilterLabel(mode, q) {
			var parts = [];
			if (mode === 'tables') parts.push('Само таблици');
			else if (mode === 'images') parts.push('Само картинки');
			else if (mode === 'markers') parts.push('Само маркери');
			if (q) parts.push('търсене „' + q + '“');
			return parts.length ? parts.join(' + ') : 'Всички';
		}

		function updateViewFilterHint(mode, shown, total, q) {
			var bar = $('#word-view-filter-hint');
			if (!bar) return;
			var active = mode !== 'all' || !!q;
			bar.hidden = !active;
			bar.classList.toggle('is-empty', active && total > 0 && shown === 0);
			var msg = bar.querySelector('.word-view-filter-hint-msg');
			if (!msg || !active) return;
			var label = viewFilterLabel(mode, q);
			if (total > 0 && shown === 0) {
				msg.textContent = 'Филтър „' + label + '“: няма видими редове (0 / ' + total + '). Текстът не е изчезнал — махни филтъра.';
			} else {
				msg.textContent = 'Филтър „' + label + '“: видими ' + shown + ' / ' + total + '.';
			}
		}

		function moveBlockSelection(delta, extend) {
			var paras = visibleWordParas();
			if (!paras.length) return;
			var idx = -1;
			if (state.selectedPid) {
				paras.forEach(function (p, i) {
					if (p.getAttribute('data-pid') === state.selectedPid) idx = i;
				});
			}
			if (idx < 0) idx = delta > 0 ? -1 : 0;
			var next = Math.max(0, Math.min(paras.length - 1, idx + delta));
			var pid = paras[next].getAttribute('data-pid');
			state.selectedPid = pid;
			if (extend) {
				if (!state.anchorPid) state.anchorPid = pid;
				state.checkedPids = {};
				selectRange(state.anchorPid, pid);
				refreshAllParaSelUi();
			} else {
				state.anchorPid = pid;
				updateParaSelUi();
			}
			paras[next].scrollIntoView({ block: 'nearest' });
			var wv = $('#word-view');
			if (wv) {
				try { wv.focus(); } catch (err) {}
			}
		}

		function toggleSelectedBlockCheck() {
			if (!state.selectedPid) return;
			setChecked(state.selectedPid, !state.checkedPids[state.selectedPid]);
			state.anchorPid = state.selectedPid;
			updateParaSelUi();
		}

		/* ——— Events ——— */
		$$('[data-mode]', root).forEach(function (btn) {
			btn.addEventListener('click', function () {
				state.mode = btn.getAttribute('data-mode');
				$('#mode-label').textContent = MODE_LABELS[state.mode] || state.mode;
				syncTablesGamebookTools();
				syncGamebookEpBar();
				setScreen('file');
			});
		});

		$('#btn-back-mode').addEventListener('click', function () { setScreen('mode'); });

		$$('[data-goto]', root).forEach(function (li) {
			li.addEventListener('click', function (e) {
				e.preventDefault();
				setScreen(li.getAttribute('data-goto'));
			});
		});

		$('#sfb-file-input').addEventListener('change', function () {
			var file = this.files && this.files[0];
			if (!file) return;
			if (!state.mode) { toast('Първо избери режим'); return; }
			var fd = new FormData();
			fd.append('file', file);
			fd.append('mode', state.mode);
			$('#upload-status').textContent = 'Качване…';
			api(routes.upload, { method: 'POST', body: fd, headers: {} }).then(function (data) {
				if (!data.ok) {
					$('#upload-status').textContent = data.error || 'Грешка';
					toast(data.error || 'Грешка при качване');
					return;
				}
				$('#upload-status').textContent = 'Готово: ' + file.name;
				state.checkedPids = {};
				state.selectedPid = null;
				resetViewFilter('all');
				if (typeof setRibbonTab === 'function') setRibbonTab('home');
				setSession(data.session);
				state.mode = data.session.mode || state.mode;
				if (data.session.kind === 'txt') {
					setScreen('check');
					toast('Txt → направо проверка');
				} else {
					setScreen('format');
					toast('Word зареден · ' + ((data.session.findCounts && data.session.findCounts.total) || 0) + ' намирания');
				}
			}).catch(function (err) {
				$('#upload-status').textContent = 'Грешка';
				toast(String(err));
			});
		});

		$('#btn-new').addEventListener('click', function () {
			if (!confirm('Изтрива временния файл и започва начисто. Продължаваме?')) return;
			api(routes.reset, { method: 'POST', body: {} }).then(function () {
				state.session = null;
				state.selectedPid = null;
				state.checkedPids = {};
				resetViewFilter('all');
				if (typeof setRibbonTab === 'function') setRibbonTab('home');
				$('#sfb-file-input').value = '';
				setScreen('mode');
				toast('Сесията е изчистена');
			});
		});

		$('#btn-format-all').addEventListener('click', function () {
			var btn = this;
			var pending = pendingAutoFindings();
			if (!pending.length) {
				toast('Няма чакащи авто намирания (остават само ръчни или вече са приложени)');
				return;
			}
			btn.disabled = true;
			withBusy('Форматиране накуп', 'Прилагат се ' + pending.length + ' находки — работи се…', function () {
				return ensureWordSynced().then(function (saved) {
					if (saved && saved.ok === false) {
						return null;
					}
					return api(routes.apply, { method: 'POST', body: { mode: 'apply_all' } });
				}).then(function (data) {
					btn.disabled = false;
					if (!data) return;
					if (!data.ok) { toast(data.error || 'Грешка'); return; }
					state.wordDirty = false;
					state.checkedPids = {};
					setSession(data.session, { skipWordRender: true, skipFindList: true, skipSfbPreview: true });
					return renderWordView().then(function () {
						renderFindList();
						renderSfbPreview();
						var left = pendingAutoFindings().length;
						toast('Целият документ: приложени ' + pending.length + (left ? ('; ръчни остават ' + left) : ''));
					});
				}).catch(function (err) {
					btn.disabled = false;
					toast(String(err));
				});
			});
		});

		$('#btn-format-one').addEventListener('click', function () {
			var list = pendingAutoFindings();
			if (!list.length) { toast('Няма чакащи авто намирания'); return; }
			state.oneByOneIdx = 0;
			focusFinding(list[0], true);
		});

		var findList = $('#find-list');
		if (findList) {
			findList.addEventListener('click', function (e) {
				var row = e.target.closest('[data-fid]');
				if (!row) return;
				focusFinding(findingById(row.getAttribute('data-fid')), true);
			});
			findList.addEventListener('keydown', function (e) {
				if (e.key !== 'Enter' && e.key !== ' ') return;
				var row = e.target.closest('[data-fid]');
				if (!row) return;
				e.preventDefault();
				focusFinding(findingById(row.getAttribute('data-fid')), true);
			});
		}
		var findFilters = $('#find-filters');
		if (findFilters) {
			findFilters.addEventListener('click', function (e) {
				var chip = e.target.closest('[data-find-filter]');
				if (!chip) return;
				state.findFilter = chip.getAttribute('data-find-filter');
				renderFindList();
			});
		}
		var btnFindListToggle = $('#btn-find-list-toggle');
		if (btnFindListToggle) {
			btnFindListToggle.addEventListener('click', function () {
				var wb = $('#find-panel');
				var list = $('#find-list');
				if (!wb || !list) return;
				var open = !wb.classList.contains('is-list-open');
				wb.classList.toggle('is-list-open', open);
				list.hidden = !open;
				btnFindListToggle.classList.toggle('is-active', open);
				btnFindListToggle.textContent = open ? 'Скрий списък' : 'Списък';
			});
		}
		var btnFormatTables = $('#btn-format-tables');
		if (btnFormatTables) {
			btnFormatTables.addEventListener('click', function () {
				var list = ((state.session && state.session.findings) || []).filter(function (f) {
					return (f.status || 'pending') === 'pending' && f.kind === 'table' && !f.manual;
				});
				if (!list.length) {
					toast('Няма чакащи таблици');
					return;
				}
				state.findFilter = 'kind:table';
				renderFindList();
				btnFormatTables.disabled = true;
				withBusy('Таблици', 'Прилагане на ' + list.length + ' таблици…', function () {
					return ensureWordSynced().then(function (saved) {
						if (saved && saved.ok === false) return null;
						return api(routes.apply, { method: 'POST', body: { mode: 'apply_rest', ids: [list[0].id] } });
					}).then(function (data) {
						btnFormatTables.disabled = false;
						if (!data) return;
						if (!data.ok) { toast(data.error || 'Грешка'); return; }
						state.wordDirty = false;
						setSession(data.session, { skipWordRender: true, skipFindList: true });
						return renderWordView().then(function () {
							renderFindList();
							toast('Таблиците са оформени');
						});
					}).catch(function (err) {
						btnFormatTables.disabled = false;
						toast(String(err));
					});
				});
			});
		}
		var btnFormatImages = $('#btn-format-images');
		if (btnFormatImages) {
			btnFormatImages.addEventListener('click', function () {
				var list = ((state.session && state.session.findings) || []).filter(function (f) {
					return (f.status || 'pending') === 'pending' && f.kind === 'image' && !f.manual;
				});
				if (!list.length) {
					toast('Няма чакащи картинки');
					return;
				}
				state.findFilter = 'kind:image';
				renderFindList();
				btnFormatImages.disabled = true;
				withBusy('Картинки', 'Прилагане на ' + list.length + ' картинки…', function () {
					return ensureWordSynced().then(function (saved) {
						if (saved && saved.ok === false) return null;
						return api(routes.apply, { method: 'POST', body: { mode: 'apply_rest', ids: [list[0].id] } });
					}).then(function (data) {
						btnFormatImages.disabled = false;
						if (!data) return;
						if (!data.ok) { toast(data.error || 'Грешка'); return; }
						state.wordDirty = false;
						setSession(data.session, { skipWordRender: true, skipFindList: true });
						return renderWordView().then(function () {
							renderFindList();
							toast('Картинките са оформени като {img:…}');
						});
					}).catch(function (err) {
						btnFormatImages.disabled = false;
						toast(String(err));
					});
				});
			});
		}
		$$('[data-sfb-preview]').forEach(function (btn) {
			btn.addEventListener('mousedown', function (e) { e.preventDefault(); });
			btn.addEventListener('click', function () { openSfbPreview(); });
		});
		var btnPreviewSandbox = $('#btn-sfb-preview-sandbox');
		if (btnPreviewSandbox) {
			btnPreviewSandbox.addEventListener('click', function () {
				openFragmentInSandbox(state.lastPreview);
			});
		}
		var btnFormatKind = $('#btn-format-pending-kind');
		if (btnFormatKind) {
			btnFormatKind.addEventListener('click', function () {
				var list = filteredFindings().filter(function (f) {
					return (f.status || 'pending') === 'pending' && !f.manual;
				});
				if (!list.length) {
					toast('Няма авто намирания за този филтър');
					return;
				}
				var body = state.findFilter.indexOf('kind:') === 0
					? { mode: 'apply_rest', ids: [list[0].id] }
					: { mode: 'apply_all' };
				var kindLabel = (list[0] && (list[0].label || list[0].kind)) || 'филтъра';
				btnFormatKind.disabled = true;
				withBusy('Прилагане накуп', kindLabel + ' · ' + list.length + ' бр. — работи се…', function () {
					return ensureWordSynced().then(function (saved) {
						if (saved && saved.ok === false) {
							return null;
						}
						return api(routes.apply, { method: 'POST', body: body });
					}).then(function (data) {
						btnFormatKind.disabled = false;
						if (!data) return;
						if (!data.ok) {
							toast(data.error || 'Грешка');
							return;
						}
						state.wordDirty = false;
						setSession(data.session, { skipWordRender: true, skipFindList: true });
						return renderWordView().then(function () {
							renderFindList();
							toast('Филтърът е приложен');
						});
					}).catch(function (err) {
						btnFormatKind.disabled = false;
						toast(String(err));
					});
				});
			});
		}

		$('#format-apply').addEventListener('click', function () { applyFinding('apply'); });
		$('#format-skip').addEventListener('click', function () { applyFinding('skip'); });
		$('#format-rest').addEventListener('click', function () { applyFinding('apply_rest'); });

		$$('[data-close]', root).forEach(function (btn) {
			btn.addEventListener('click', closeModals);
		});

		$('#btn-to-info').addEventListener('click', function () {
			// Push Word markers + mark formatting done (never save stale SFB preview alone)
			state.wordDirty = true;
			clearTimeout(wordSaveTimer);
			api(routes.text, {
				method: 'POST',
				body: {
					text: textFromWordView(),
					paragraphs: paragraphsFromWordView(),
					markFormatted: true
				}
			}).then(function (data) {
				if (!data.ok) { toast(data.error || 'Грешка'); return; }
				state.wordDirty = false;
				setSession(data.session);
				setScreen('info');
			});
		});

		var btnSaveText = $('#btn-save-text');
		if (btnSaveText) {
			btnSaveText.addEventListener('click', function () {
				saveText($('#text-save-status'));
			});
		}
		var btnRefreshSfb = $('#btn-refresh-sfb');
		if (btnRefreshSfb) {
			btnRefreshSfb.addEventListener('click', function () {
				refreshSfbFromServer().then(function (data) {
					if (data && data.ok) toast('SFB текстът е опреснен');
				});
			});
		}
		var btnSaveTextCheck = $('#btn-save-text-check');
		if (btnSaveTextCheck) {
			btnSaveTextCheck.addEventListener('click', function () {
				saveText($('#text-save-status-check'));
			});
		}

		document.addEventListener('keydown', function (e) {
			if ((e.ctrlKey || e.metaKey) && (e.key === 's' || e.key === 'S')) {
				var inEdit = document.activeElement && document.activeElement.classList &&
					document.activeElement.classList.contains('sfb-edit');
				if (inEdit || state.screen === 'format' || state.screen === 'check') {
					e.preventDefault();
					saveText(state.screen === 'check' ? $('#text-save-status-check') : $('#text-save-status'));
				}
			}
		});

		$('#btn-back-format').addEventListener('click', function () { setScreen('format'); });
		$('#btn-back-info').addEventListener('click', function () {
			if (state.session && state.session.kind === 'txt') setScreen('file');
			else setScreen('info');
		});

		$('#btn-small-yes').addEventListener('click', function () { setSmallBlock(true); });
		$('#btn-small-no').addEventListener('click', function () { setSmallBlock(false); });

		$('#btn-save-info').addEventListener('click', function () {
			var fields = {};
			['orig_author','orig_lang','orig_series','series','sernr','orig_title','year','pub_series','pub_sernr','pub_year','translator','trans_year','id','book_id','type','category','labels','isbn','biblioman_id'].forEach(function (k) {
				fields[k] = infoVal(k);
			});
			api(routes.info, {
				method: 'POST',
				body: {
					fields: fields,
					credit: infoVal('credit'),
					smallBlock: state.smallBlock,
					smallFields: {
						type: ($('#info-work-type') || {}).value || '',
						year: ($('#info-work-year') || {}).value || '',
						id: ($('#info-work-id') || {}).value || ''
					}
				}
			}).then(function (data) {
				if (!data.ok) { toast(data.error || 'Грешка'); return; }
				setSession(data.session);
				toast('Инфо блокът е записан в края');
				refreshInfoPreview();
			});
		});

		$('#btn-to-check').addEventListener('click', function () {
			var fields = {};
			['orig_author','orig_lang','orig_series','series','sernr','orig_title','year','pub_series','pub_sernr','pub_year','translator','trans_year','id','book_id','type','category','labels','isbn','biblioman_id'].forEach(function (k) {
				fields[k] = infoVal(k);
			});
			api(routes.info, {
				method: 'POST',
				body: {
					fields: fields,
					credit: infoVal('credit'),
					smallBlock: state.smallBlock,
					smallFields: {
						type: ($('#info-work-type') || {}).value || '',
						year: ($('#info-work-year') || {}).value || '',
						id: ($('#info-work-id') || {}).value || ''
					}
				}
			}).then(function (data) {
				if (!data.ok) { toast(data.error || 'Грешка'); return; }
				setSession(data.session);
				setScreen('check');
			});
		});

		function renderGamebookMap(map) {
			var box = $('#gamebook-map');
			if (!box) return;
			if (!map || !map.episodes) {
				box.hidden = true;
				return;
			}
			box.hidden = false;
			var st = $('#gamebook-map-stats');
			if (st) {
				st.textContent = 'Епизоди: ' + (map.episodes || 0) +
					' · препратки #: ' + (map.refs || 0) +
					' · сираци: ' + (map.orphanCount != null ? map.orphanCount : (map.orphans || []).length) +
					' · мъртви #: ' + ((map.broken || []).length);
			}
			var ol = $('#gamebook-map-orphans');
			var bl = $('#gamebook-map-broken');
			if (ol) {
				var orphans = map.orphans || [];
				ol.innerHTML = orphans.length
					? orphans.slice(0, 80).map(function (n) {
						return '<li>епизод ' + esc(String(n)) + ' <span class="muted">0 входящи</span></li>';
					}).join('') + (orphans.length > 80 ? '<li class="muted">… още ' + (orphans.length - 80) + '</li>' : '')
					: '<li class="muted">няма</li>';
			}
			if (bl) {
				var broken = map.broken || [];
				bl.innerHTML = broken.length
					? broken.slice(0, 80).map(function (n) {
						return '<li>#' + esc(String(n)) + '</li>';
					}).join('') + (broken.length > 80 ? '<li class="muted">… още ' + (broken.length - 80) + '</li>' : '')
					: '<li class="muted">няма</li>';
			}
		}

		$('#btn-check').addEventListener('click', function () {
			withBusy('Проверка', 'Mandor + TOC + структура…', function () {
				var text = ($('#check-view') && $('#check-view').value) || currentEditorText();
				return api(routes.check, { method: 'POST', body: { text: text } }).then(function (data) {
					if (!data.ok) { toast(data.error || 'Грешка'); return; }
					setSession(data.session, { keepWord: true, skipWordRender: true, skipFindList: true });
					// Top-level issues are authoritative after check — never leave the list at 0
					// because a partial session merge dropped them.
					if (Array.isArray(data.issues) && state.session) {
						state.session.issues = data.issues;
					}
					renderCheckView();
					state.checkFilter = 'pending';
					state.checkListLimit = 80;
					var panel = $('#check-panel');
					if (panel) panel.classList.add('is-list-open');
					var list = $('#check-list');
					if (list) list.hidden = false;
					renderCheckList();
					renderGamebookMap(data.gamebookMap || (state.session && state.session.gamebookMap));
					var pending = (data.issues || (state.session && state.session.issues) || []).filter(function (i) {
						return (i.status || 'pending') === 'pending';
					});
					var n = pending.length;
					var by = {};
					pending.forEach(function (i) {
						var k = i.kind || 'other';
						by[k] = (by[k] || 0) + 1;
					});
					var bits = [];
					['latin', 'quote', 'typography', 'paragraph', 'blank', 'modifier', 'word', 'digit', 'toc', 'structure', 'footnote', 'gamebook'].forEach(function (k) {
						if (by[k]) bits.push(k + ':' + by[k]);
					});
					toast(n ? ('Забележки: ' + n + (bits.length ? ' (' + bits.join(', ') + ')' : '')) : 'Няма забележки');
					if (n) {
						// Prefer Mandor/latin/quote; actionable gamebook #N? before orphans/карта
						var prefer = ['latin', 'quote', 'blank', 'paragraph', 'typography', 'modifier', 'word', 'structure', 'toc', 'gamebook'];
						var start = null;
						for (var pi = 0; pi < prefer.length && !start; pi++) {
							for (var j = 0; j < pending.length; j++) {
								if (pending[j].kind !== prefer[pi]) continue;
								if (prefer[pi] === 'gamebook' && pending[j].actionable === false) continue;
								start = pending[j];
								break;
							}
						}
						requestAnimationFrame(function () {
							if (start) openCheckModal(start);
							else nextIssue();
						});
					}
				});
			});
		});
		$('#btn-check-next').addEventListener('click', function () { nextIssue(); });

		var checkFilters = $('#check-filters');
		if (checkFilters) {
			checkFilters.addEventListener('click', function (e) {
				var btn = e.target.closest('[data-check-filter]');
				if (!btn) return;
				state.checkFilter = btn.getAttribute('data-check-filter') || 'pending';
				state.checkListLimit = 80;
				renderCheckList();
			});
		}
		var checkListToggle = $('#btn-check-list-toggle');
		if (checkListToggle) {
			checkListToggle.addEventListener('click', function () {
				var panel = $('#check-panel');
				var list = $('#check-list');
				if (!panel || !list) return;
				var open = !panel.classList.contains('is-list-open');
				panel.classList.toggle('is-list-open', open);
				list.hidden = !open;
				if (open) renderCheckList();
			});
		}
		var checkList = $('#check-list');
		if (checkList) {
			checkList.addEventListener('click', function (e) {
				if (e.target.closest('[data-check-more-all]')) {
					e.preventDefault();
					state.checkListLimit = filteredIssues().length;
					renderCheckList();
					return;
				}
				if (e.target.closest('[data-check-more-step]') || e.target.closest('.check-list-more')) {
					e.preventDefault();
					state.checkListLimit = (state.checkListLimit || 80) + 80;
					renderCheckList();
					return;
				}
				var row = e.target.closest('.find-row[data-iid]');
				if (!row) return;
				var issue = issueById(row.getAttribute('data-iid'));
				if (issue) openCheckModal(issue);
			});
		}

		function markIssueLocal(iid, status) {
			var issues = allIssues();
			for (var i = 0; i < issues.length; i++) {
				if (issues[i].id === iid) {
					issues[i].status = status;
					break;
				}
			}
			if (state.currentIssue && state.currentIssue.id === iid) {
				state.currentIssue.status = status;
			}
		}

		/** Patch check-view locally — avoid re-downloading the whole book after Запиши. */
		function patchCheckViewLocal(issue, edited, needleFromServer) {
			var view = $('#check-view');
			if (!view || !issue) return;
			var val = view.value || '';
			var next = edited == null ? '' : String(edited);
			var needle = needleFromServer || issue._editNeedle || issue.mark || issue.hit || '';
			if (!needle || val.indexOf(needle) < 0) {
				if (issue.mark && val.indexOf(issue.mark) >= 0) needle = issue.mark;
				else if (issue.hit && val.indexOf(issue.hit) >= 0) needle = issue.hit;
				else return;
			}
			var at = val.indexOf(needle);
			view.value = val.slice(0, at) + next + val.slice(at + needle.length);
			if (state.session) state.session.text = view.value;
		}

		$('#check-skip').addEventListener('click', function () {
			var issue = state.currentIssue;
			if (!issue) return;
			var iid = issue.id;
			markIssueLocal(iid, 'skipped');
			patchCheckListAfterOne(iid);
			closeModals();
			requestAnimationFrame(function () { nextIssue(iid); });
			api(routes.checkResolve, { method: 'POST', body: { id: iid, action: 'skip' } }).then(function (data) {
				if (!data.ok) toast(data.error || 'Грешка при пропуск');
			});
		});
		$('#check-apply').addEventListener('click', function () {
			var issue = state.currentIssue;
			if (!issue) return;
			var iid = issue.id;
			var edited = $('#check-edit').value;
			// Optimistic: patch UI immediately, server write in background
			patchCheckViewLocal(issue, edited, null);
			markIssueLocal(iid, 'fixed');
			patchCheckListAfterOne(iid);
			closeModals();
			requestAnimationFrame(function () { nextIssue(iid); });
			api(routes.checkResolve, {
				method: 'POST',
				body: {
					id: iid,
					action: 'apply',
					text: edited,
					needle: issue._editNeedle || issue.mark || issue.hit || ''
				}
			}).then(function (data) {
				if (!data.ok) toast(data.error || 'Грешка при запис');
			});
		});

		function isInlineMarker(mk) {
			return mk && mk.charAt(0) === '{';
		}

		/**
		 * Chitanka SFB stress: letter + `  (converter: ` → grave).
		 * Select о → о` ; or caret after the letter → insert `.
		 */
		function applyAccentMark() {
			// Check-screen textarea (txt/sfb)
			if (state.screen === 'check') {
				var ta = $('#check-view');
				if (!ta) { toast('Няма текст'); return false; }
				var a = ta.selectionStart|0;
				var b = ta.selectionEnd|0;
				var val = ta.value || '';
				if (a !== b) {
					var sel = val.slice(a, b);
					if (!/^\S$/u.test(sel) && sel.length !== 1) {
						// allow one grapheme / letter selection
						if (sel.length > 2) {
							toast('Маркирай една буква за ударение');
							return false;
						}
					}
					ta.value = val.slice(0, a) + sel + '`' + val.slice(b);
					ta.selectionStart = ta.selectionEnd = a + sel.length + 1;
				} else {
					ta.value = val.slice(0, a) + '`' + val.slice(b);
					ta.selectionStart = ta.selectionEnd = a + 1;
				}
				ta.focus();
				toast('Ударение: …`');
				return true;
			}
			// Word view
			rememberSelection();
			restoreSelection();
			var sel = window.getSelection();
			var root = $('#word-view');
			if (!sel || sel.rangeCount === 0 || !root) {
				toast('Маркирай буква в редактора');
				return false;
			}
			var range = sel.getRangeAt(0);
			if (!root.contains(range.commonAncestorContainer)) {
				toast('Маркирай буква в редактора');
				return false;
			}
			if (!sel.isCollapsed) {
				var selected = range.toString();
				if (!selected || selected.length > 2) {
					toast('Маркирай една буква → о`');
					return false;
				}
				range.deleteContents();
				var node = document.createTextNode(selected + '`');
				range.insertNode(node);
				range.setStartAfter(node);
				range.collapse(true);
				sel.removeAllRanges();
				sel.addRange(range);
			} else {
				if (!insertAtCaretOrSelection('`', false)) return false;
			}
			state.wordDirty = true;
			scheduleWordSave();
			showSfbResult(textFromWordView(), 'Ударение `');
			toast('Ударение: …`');
			return true;
		}

		function rememberSelection() {
			var sel = window.getSelection();
			if (!sel || sel.rangeCount === 0) {
				state.savedRange = null;
				return;
			}
			var range = sel.getRangeAt(0);
			var root = $('#word-view');
			if (!root || !root.contains(range.commonAncestorContainer)) {
				state.savedRange = null;
				return;
			}
			state.savedRange = range.cloneRange();
		}

		function restoreSelection() {
			if (!state.savedRange) return false;
			var sel = window.getSelection();
			sel.removeAllRanges();
			sel.addRange(state.savedRange);
			return true;
		}

		function selectionTouchesWord(range) {
			function edgeChar(container, offset, dir) {
				var node = container;
				var off = offset;
				if (node.nodeType !== 3) {
					try {
						var r = document.createRange();
						r.setStart(node, Math.max(0, off + (dir < 0 ? -1 : 0)));
						r.setEnd(node, Math.max(0, off + (dir < 0 ? 0 : 1)));
						var t = r.toString();
						return t ? t.charAt(dir < 0 ? t.length - 1 : 0) : '';
					} catch (e) { return ''; }
				}
				var text = node.nodeValue || '';
				if (dir < 0) {
					return off > 0 ? text.charAt(off - 1) : '';
				}
				return off < text.length ? text.charAt(off) : '';
			}
			var re = /[A-Za-zÀ-ÿА-Яа-яЁёІіЇїЄє0-9]/;
			var before = edgeChar(range.startContainer, range.startOffset, -1);
			var after = edgeChar(range.endContainer, range.endOffset, 1);
			return (before && re.test(before)) || (after && re.test(after));
		}

		function wrapSelectionWithMarker(mk) {
			restoreSelection();
			var sel = window.getSelection();
			if (!sel || sel.rangeCount === 0 || sel.isCollapsed) {
				toast('Селектирай текст за маркер в ред');
				return false;
			}
			var range = sel.getRangeAt(0);
			var root = $('#word-view');
			if (!root || !root.contains(range.commonAncestorContainer)) {
				toast('Селекцията трябва да е в редактора');
				return false;
			}
			var selected = range.toString();
			if (!selected) {
				toast('Селектирай текст');
				return false;
			}
			var code = mk.replace(/[{}]/g, '');
			var open = '{' + code + '}';
			var close = '{/' + code + '}';
			// Accent / strong always short _ / __ (mid-word glue → checker)
			if (code === 'e' || code === 's') {
				var wrap = code === 'e' ? '_' : '__';
				open = wrap;
				close = wrap;
			}
			// {m} needs a style arg: {m center}…{/m}
			if (code === 'm') {
				return wrapSelectionWithMStyle('');
			}
			range.deleteContents();
			var node = document.createTextNode(open + selected + close);
			range.insertNode(node);
			sel.removeAllRanges();
			noteWordChange('Маркер: ' + open + '…' + close);
			return true;
		}

		/** Inline style: {m center}…{/m} (docs/sfb/styles — rarely needed). */
		function wrapSelectionWithMStyle(style) {
			restoreSelection();
			var sel = window.getSelection();
			if (!sel || sel.rangeCount === 0 || sel.isCollapsed) {
				toast('Селектирай текст за {m …}');
				return false;
			}
			var range = sel.getRangeAt(0);
			var root = $('#word-view');
			if (!root || !root.contains(range.commonAncestorContainer)) {
				toast('Селекцията трябва да е в редактора');
				return false;
			}
			var selected = range.toString();
			if (!selected) {
				toast('Селектирай текст');
				return false;
			}
			style = String(style == null ? '' : style).trim();
			if (!style) {
				style = window.prompt('Стил за {m …} (напр. center, large, frame)', 'center');
				if (style === null) return false;
				style = String(style).trim();
			}
			if (!style) {
				toast('Нужен е стил');
				return false;
			}
			var open = '{m ' + style + '}';
			var close = '{/m}';
			range.deleteContents();
			var node = document.createTextNode(open + selected + close);
			range.insertNode(node);
			sel.removeAllRanges();
			noteWordChange(open + '…' + close);
			return true;
		}

		/** Block style: M>\tstyle … M$ around checked/selected paragraphs. */
		function wrapParasWithMStyle(style) {
			var ids = targetParaIdsForMarker();
			if (!ids.length) {
				toast('Кликни абзац или сложи отметка, после стил');
				return false;
			}
			style = String(style == null ? '' : style).trim();
			if (!style) {
				style = window.prompt('Стил за M> … (напр. center; няколко със запетая)', 'center');
				if (style === null) return false;
				style = String(style).trim();
			}
			if (!style) {
				toast('Нужен е стил');
				return false;
			}
			ensureTargetsChecked(ids);
			var bid = newBlockId();
			ids.forEach(function (pid) {
				var para = $('#word-view .para[data-pid="' + pid + '"]');
				if (!para) return;
				var old = (readParaMarkers(para).blocks || []).filter(function (b) { return b.mk !== 'M'; });
				setBlocksOnPara(para, [{ mk: 'M', id: bid, arg: style }].concat(old));
			});
			refreshBlockChrome(ids);
			noteWordChange('M>\t' + style + ' · ' + ids.length + (ids.length === 1 ? ' абзац' : ' абзаца'));
			return true;
		}

		/** Internal {#id}text{/#}, episode #N, external [[url|text]], anchor {a:id}. */
		function applyLinkMarker(kind) {
			restoreSelection();
			var sel = window.getSelection();
			var root = $('#word-view');
			if (!sel || sel.rangeCount === 0 || !root) {
				toast('Кликни в текста');
				return false;
			}
			var range = sel.getRangeAt(0);
			if (!root.contains(range.commonAncestorContainer)) {
				toast('Курсорът трябва да е в редактора');
				return false;
			}
			var selected = sel.isCollapsed ? '' : range.toString();

			if (kind === 'link-a') {
				var aid = window.prompt('Идентификатор на котвата (a:id)', selected || '');
				if (aid === null) return false;
				aid = String(aid).trim().replace(/[{}]/g, '');
				if (!aid) { toast('Нужен е идентификатор'); return false; }
				range.deleteContents();
				range.insertNode(document.createTextNode('{a:' + aid + '}'));
				sel.removeAllRanges();
				state.wordDirty = true;
				scheduleWordSave();
				toast('Котва: {a:' + aid + '}');
				return true;
			}

			if (kind === 'link-ep') {
				var ep = selected && /^\d+$/.test(selected.trim())
					? selected.trim()
					: window.prompt('Номер на епизод (#N)', selected.replace(/\D/g, '') || '');
				if (ep === null) return false;
				ep = String(ep).trim().replace(/\D/g, '');
				if (!ep) { toast('Нужен е номер'); return false; }
				range.deleteContents();
				range.insertNode(document.createTextNode('#' + ep));
				sel.removeAllRanges();
				state.wordDirty = true;
				scheduleWordSave();
				toast('Епизод: #' + ep);
				return true;
			}

			if (kind === 'link-ext') {
				if (!selected) {
					toast('Селектирай текста на връзката');
					return false;
				}
				var url = window.prompt('URL (външна препратка)', 'https://');
				if (url === null) return false;
				url = String(url).trim();
				if (!url || url === 'https://') { toast('Нужен е URL'); return false; }
				range.deleteContents();
				range.insertNode(document.createTextNode('[[' + url + '|' + selected + ']]'));
				sel.removeAllRanges();
				state.wordDirty = true;
				scheduleWordSave();
				toast('Външна: [[…|…]]');
				return true;
			}

			// link-int (Mandor):
			//   {#id}            when visible text == id
			//   {#id|text/}      short form — trailing / required
			//   {#id}text{/#}    when the visible text itself has markers
			if (!selected) {
				toast('Селектирай текста на препратката');
				return false;
			}
			var iid = window.prompt('Идентификатор (вътрешна {#id})', selected.trim());
			if (iid === null) return false;
			iid = String(iid).trim().replace(/^#/, '').replace(/[{}|]/g, '');
			if (!iid) { toast('Нужен е идентификатор'); return false; }
			var hasMarks = /[_*{}\[\]]/.test(selected);
			var sameAsId = selected.trim() === iid;
			var piece;
			var formHint;
			if (sameAsId) {
				piece = '{#' + iid + '}';
				formHint = '{#' + iid + '}';
			} else if (!hasMarks) {
				piece = '{#' + iid + '|' + selected + '/}';
				formHint = '{#…|…/}';
			} else {
				piece = '{#' + iid + '}' + selected + '{/#}';
				formHint = '{#…}…{/#}';
			}
			range.deleteContents();
			range.insertNode(document.createTextNode(piece));
			sel.removeAllRanges();
			state.wordDirty = true;
			scheduleWordSave();
			toast('Вътрешна: ' + formHint);
			return true;
		}

		/** Selected paragraphs → one SFB table (T> / ! / | ). Already-a-table → just reaffirm. */
		function makeTableFromSelection() {
			var ids = Object.keys(state.checkedPids);
			if (!ids.length && state.selectedPid) ids = [state.selectedPid];
			if (ids.length < 1) {
				toast('Маркирай редовете за таблицата');
				return false;
			}
			var paras = (state.session && state.session.paragraphs) || [];
			var byId = {};
			paras.forEach(function (p) { byId[p.id] = p; });

			// Already a Word/SFB table block — don't rebuild from plain (that flattens rows)
			if (ids.length === 1) {
				var existing = byId[ids[0]];
				var paraEl = $('#word-view .para[data-pid="' + ids[0] + '"]');
				var isTableDom = paraEl && (paraEl.getAttribute('data-ptype') === 'table' || paraEl.classList.contains('w-table'));
				if ((existing && existing.type === 'table') || isTableDom) {
					var rowsKeep = (paraEl && tableRowsFromDom(paraEl))
						|| (existing && existing.rows)
						|| [];
					if (!rowsKeep.length) {
						toast('Таблицата е празна — попълни клетки или „Към текст“');
						return false;
					}
					if (!existing) {
						existing = {
							id: ids[0],
							type: 'table',
							rows: rowsKeep,
							runs: [],
							applied: { table: true }
						};
						paras.push(existing);
					}
					existing.type = 'table';
					existing.rows = rowsKeep;
					existing.plain = tableRowsPlain(rowsKeep).map(function (r) { return r.join(' | '); }).join(' · ');
					existing.applied = existing.applied || {};
					existing.applied.table = true;
					// Drop accidental outer T block — table emits its own T>/T$
					existing.blockMarker = null;
					existing.blockId = null;
					existing.blocks = (existing.blocks || []).filter(function (b) { return b.mk !== 'T'; });
					if (paraEl) {
						paraEl.setAttribute('data-ptype', 'table');
						paraEl.classList.add('w-table');
						setBlocksOnPara(paraEl, existing.blocks || []);
					}
					state.wordDirty = true;
					refreshBlockChrome();
					showSfbResult(textFromWordView(), 'Таблица T> · ' + rowsKeep.length + ' реда');
					ensureWordSynced();
					toast('Таблицата пак е T>…T$ (маркерът е вътре в блока)');
					return true;
				}
			}

			var rows = [];
			ids.forEach(function (pid) {
				var p = byId[pid];
				if (!p) return;
				if (p.type === 'table' && p.rows && p.rows.length) {
					p.rows.forEach(function (r) { rows.push(r.map(normalizeTableCell)); });
					return;
				}
				var plain = String(p.plain || '').replace(/^\t+/, '');
				var cells;
				if (plain.indexOf('|') >= 0) {
					cells = plain.split('|').map(function (c) { return normalizeTableCell(c.trim()); });
				} else if (plain.indexOf('\t') >= 0) {
					cells = plain.split('\t').map(function (c) { return normalizeTableCell(c.trim()); });
				} else {
					cells = [normalizeTableCell(plain.trim())];
				}
				if (cells.length === 1 && cellPlain(cells[0]) === '') return;
				rows.push(cells);
			});
			if (!rows.length) {
				toast('Маркирай редовете на таблицата (клик + Shift), после пак „Оформи като T>“');
				return false;
			}
			var firstId = ids[0];
			var keep = [];
			var inserted = false;
			paras.forEach(function (p) {
				if (p.id === firstId) {
					keep.push({
						id: firstId,
						type: 'table',
						plain: tableRowsPlain(rows).map(function (r) { return r.join(' | '); }).join(' · '),
						rows: rows,
						sfbPreview: '',
						runs: [],
						headingLevel: null,
						centered: false,
						image: null,
						footnoteRefs: [],
						manualMarker: null,
						blockMarker: null,
						blockId: null,
						blocks: [],
						applied: { table: true },
						fline: false
					});
					inserted = true;
					return;
				}
				if (state.checkedPids[p.id] || p.id === state.selectedPid) return;
				keep.push(p);
			});
			if (!inserted) {
				toast('Неуспешно');
				return false;
			}
			state.session.paragraphs = keep;
			state.checkedPids = {};
			state.wordDirty = true;
			renderWordView();
			showSfbResult(textFromWordView(), 'Таблица T> от ' + rows.length + ' реда');
			ensureWordSynced();
			toast('Таблица: ' + rows.length + ' реда');
			return true;
		}

		/** Preview targets: checked paragraphs first, else current focused paragraph. */
		function previewTargetParaIds() {
			var checked = Object.keys(state.checkedPids);
			if (checked.length) {
				return $$('#word-view .para').map(function (p) {
					return p.getAttribute('data-pid');
				}).filter(function (id) {
					return !!state.checkedPids[id];
				});
			}
			if (state.selectedPid) return [state.selectedPid];
			return [];
		}

		/**
		 * SFB fragment for a subset of paragraphs (keeps M>/T>/line markers).
		 * Same open/close logic as textFromWordView, scoped to the ids.
		 */
		function sfbFragmentFromParaIds(ids) {
			if (!ids || !ids.length) return '';
			var idSet = {};
			ids.forEach(function (id) { idSet[id] = true; });
			var lines = [];
			var prevBlocks = [];
			var paras = $$('#word-view .para');
			var i;
			for (i = 0; i < paras.length; i++) {
				var para = paras[i];
				var pid = para.getAttribute('data-pid');
				if (!idSet[pid]) {
					if (prevBlocks.length) {
						for (var cOff = prevBlocks.length - 1; cOff >= 0; cOff--) {
							lines.push(prevBlocks[cOff].mk + '$');
						}
						prevBlocks = [];
					}
					continue;
				}
				var m = readParaMarkers(para);
				var cur = m.blocks || [];
				if (isLikelyEmptySpacer(para) && !m.lineMk && !cur.length) {
					lines.push('');
					continue;
				}
				var common = 0;
				while (
					common < prevBlocks.length
					&& common < cur.length
					&& prevBlocks[common].id === cur[common].id
				) {
					common++;
				}
				for (var c = prevBlocks.length - 1; c >= common; c--) {
					lines.push(prevBlocks[c].mk + '$');
				}
				for (var o = common; o < cur.length; o++) {
					lines.push(cur[o].mk + '>' + (cur[o].arg ? ('\t' + cur[o].arg) : ''));
				}
				if (para.getAttribute('data-ptype') === 'table' || para.classList.contains('w-table')) {
					var tOpts = {};
					var tTitle = para.getAttribute('data-table-title') || '';
					if (tTitle) tOpts.title = tTitle;
					var isChance = (cur || []).some(function (b) {
						return b.mk === 'M' && b.arg === 'js-chance-table';
					});
					if (isChance) {
						tOpts.noHeader = true;
						if (!tOpts.title) tOpts.title = 'Таблица на шанса';
					}
					tableToSfbLines(tableRowsFromDom(para), tOpts).forEach(function (tl) { lines.push(tl); });
					prevBlocks = cur;
					continue;
				}
				var imgOpts = readImageOptsFromPara(para);
				if (imgOpts && imgOpts.image) {
					lines.push('\t' + formatImageSfbMarker(imgOpts));
					prevBlocks = cur;
					continue;
				}
				var body = paraBodyText(para);
				var fnLines = footnoteLinesForPara(para);
				if (fnLines.length) {
					body = body.replace(/\[(\d+)\]/g, function (_, num) {
						return fnLines.length === 1 ? '*' : ('*' + num);
					});
				}
				lines.push(formatLineSfb(m.lineMk, body));
				fnLines.forEach(function (fl) { lines.push(fl); });
				prevBlocks = cur;
			}
			for (var x = prevBlocks.length - 1; x >= 0; x--) {
				lines.push(prevBlocks[x].mk + '$');
			}
			return lines.join('\n').replace(/\n{4,}/g, '\n\n\n');
		}

		function collectPreviewSfb() {
			// 1) Checked / selected paragraphs → real SFB
			var ids = previewTargetParaIds();
			if (ids.length) {
				var frag = sfbFragmentFromParaIds(ids);
				if (frag && String(frag).trim()) return frag;
			}
			// 2) Raw text selection fallback (only when nothing is checked/selected)
			var sel = window.getSelection();
			var root = $('#word-view');
			if (sel && !sel.isCollapsed && root && root.contains(sel.anchorNode)) {
				var t = sel.toString();
				if (t && t.trim()) return t.trim();
			}
			// 3) Check textarea selection
			if (state.screen === 'check') {
				var ta = $('#check-view');
				if (ta && ta.selectionStart !== ta.selectionEnd) {
					return ta.value.slice(ta.selectionStart, ta.selectionEnd);
				}
			}
			return '';
		}

		function applySandboxPreviewDom(html, isGamebook) {
			var box = $('#sfb-preview-html');
			if (!box) return;
			box.className = 'text-content text-content-main' + (isGamebook ? ' content-type-gamebook' : '');
			box.innerHTML = html || '';
			// Same gamebook hide/show as /sandbox (web/js/text.js)
			if (isGamebook && typeof window.prepareGamebook === 'function') {
				try { window.prepareGamebook(); } catch (e) { /* ignore */ }
			}
		}

		function openFragmentInSandbox(payload) {
			if (!routes.sandbox) {
				toast('Няма маршрут към пясъчника');
				return;
			}
			payload = payload || state.lastPreview;
			if (!payload || !payload.content) {
				toast('Няма фрагмент за пясъчника');
				return;
			}
			var form = document.createElement('form');
			form.method = 'POST';
			form.action = routes.sandbox;
			form.target = '_blank';
			form.acceptCharset = 'UTF-8';
			function addField(name, value) {
				var inp = document.createElement('input');
				inp.type = 'hidden';
				inp.name = name;
				inp.value = value == null ? '' : String(value);
				form.appendChild(inp);
			}
			addField('content', payload.content);
			if (payload.image_dir) addField('image_dir', payload.image_dir);
			if (payload.gamebook) addField('is_gamebook', '1');
			document.body.appendChild(form);
			form.submit();
			document.body.removeChild(form);
		}

		function openSfbPreview() {
			var content = collectPreviewSfb();
			if (!content || !String(content).trim()) {
				toast('Маркирай абзац(и) или селектирай текст за преглед');
				return;
			}
			if (!routes.preview) {
				toast('Няма маршрут за преглед');
				return;
			}
			withBusy('Преглед', 'Рендиране както в пясъчника…', function () {
				return api(routes.preview, {
					method: 'POST',
					body: { content: content, gamebook: state.mode === 'gamebook' }
				}).then(function (data) {
					if (!data || !data.ok) {
						toast((data && data.error) || 'Прегледът не успя');
						return;
					}
					state.lastPreview = {
						content: data.content || content,
						image_dir: data.image_dir || '',
						gamebook: !!data.gamebook
					};
					applySandboxPreviewDom(data.html || '', !!data.gamebook);
					var meta = $('#sfb-preview-meta');
					if (meta) {
						var nParas = previewTargetParaIds().length;
						meta.textContent = (data.gamebook ? 'книга-игра · ' : '') +
							(nParas ? (nParas + (nParas === 1 ? ' абзац · ' : ' абзаца · ')) : '') +
							'фрагмент ' + String(content).split('\n').length + ' реда · същият конвертор като /sandbox';
					}
					var modal = $('#modal-sfb-preview');
					if (modal) modal.classList.add('is-open');
				});
			});
		}

		function insertAtCaretOrSelection(text, asSup) {
			restoreSelection();
			var sel = window.getSelection();
			var root = $('#word-view');
			if (!sel || sel.rangeCount === 0 || !root) {
				toast('Кликни в текста, където да е знакът');
				return false;
			}
			var range = sel.getRangeAt(0);
			if (!root.contains(range.commonAncestorContainer)) {
				toast('Курсорът трябва да е в редактора');
				return false;
			}
			range.deleteContents();
			var node;
			if (asSup) {
				node = document.createElement('sup');
				node.className = 'w-sup';
				node.textContent = text;
			} else {
				node = document.createTextNode(text);
			}
			range.insertNode(node);
			range.setStartAfter(node);
			range.collapse(true);
			sel.removeAllRanges();
			sel.addRange(range);
			state.wordDirty = true;
			scheduleWordSave();
			return true;
		}

		function formatAsFootnoteLine(raw) {
			var t = String(raw || '').replace(/\u00a0/g, ' ').trim();
			t = t.replace(/^\[\s*[*\d]+(?:\s+|(?=\]))\s*/u, '').replace(/\s*\]\s*$/u, '').trim();
			if (!t) return '[* ]';
			return '[* ' + t + ']';
		}

		function applyFootnoteTool(kind) {
			rememberSelection();
			if (kind === 'fnmark') {
				restoreSelection();
				var sel = window.getSelection();
				if (sel && !sel.isCollapsed && sel.toString()) {
					if (wrapSelectionWithMarker('{sup}')) return true;
				}
				if (insertAtCaretOrSelection('*', true)) {
					toast('Знак за бележка *');
					return true;
				}
				return false;
			}
			/* fn — footnote body [* …] */
			restoreSelection();
			var sel2 = window.getSelection();
			var root = $('#word-view');
			if (sel2 && !sel2.isCollapsed && root && root.contains(sel2.anchorNode)) {
				var selected = sel2.toString();
				if (selected) {
					var range = sel2.getRangeAt(0);
					range.deleteContents();
					range.insertNode(document.createTextNode(formatAsFootnoteLine(selected)));
					sel2.removeAllRanges();
					state.wordDirty = true;
					scheduleWordSave();
					showSfbResult(textFromWordView(), 'Бележка: [* …]');
					toast('Бележка под линия върху селекцията');
					return true;
				}
			}
			var ids = Object.keys(state.checkedPids);
			if (!ids.length && state.selectedPid) ids = [state.selectedPid];
			if (!ids.length) {
				toast('Селектирай текст или избери абзац(и) за [* бележка]');
				return false;
			}
			var n = 0;
			ids.forEach(function (pid) {
				var para = $('#word-view .para[data-pid="' + pid + '"]');
				if (!para) return;
				var body = paraBodyEl(para);
				var raw = paraBodyText(para);
				var next = formatAsFootnoteLine(raw);
				var badges = $$('.mk', body);
				while (body.firstChild) body.removeChild(body.firstChild);
				badges.forEach(function (mk) { body.appendChild(mk); });
				body.appendChild(document.createTextNode(next));
				n++;
			});
			state.wordDirty = true;
			refreshBlockChrome();
			scheduleWordSave();
			showSfbResult(textFromWordView(), 'Бележка [* ] на ' + n + ' абз.');
			toast(n === 1 ? 'Абзацът е бележка под линия' : (n + ' абзаца са бележки'));
			return true;
		}

		function paraBodyEl(para) {
			return para.querySelector('.para-body') || para;
		}

		function paraBodyText(para) {
			var body = paraBodyEl(para);
			// Fast path: no marker badges / ws spans — avoid cloneNode on thousands of rows
			if (!body.querySelector('.mk, [data-ws]')) {
				return (body.innerText || body.textContent || '').replace(/\r/g, '').replace(/\n+/g, ' ');
			}
			var clone = body.cloneNode(true);
			$$('.mk', clone).forEach(function (mk) { mk.parentNode.removeChild(mk); });
			$$('[data-ws]', clone).forEach(function (el) {
				var kind = el.getAttribute('data-ws');
				var rep = document.createTextNode(
					kind === 'tab' ? '\t' : (kind === 'nbsp' ? '\u00a0' : ' ')
				);
				el.parentNode.replaceChild(rep, el);
			});
			return (clone.innerText || '').replace(/\r/g, '').replace(/\n+/g, ' ');
		}

		function isParaEmpty(para) {
			if (para.classList.contains('w-img') || para.querySelector('table')) return false;
			if (para.getAttribute('data-marker') || para.getAttribute('data-block') || para.getAttribute('data-blocks')) {
				return false;
			}
			var body = paraBodyEl(para);
			var t = (body.innerText || body.textContent || '').replace(/\u00a0/g, ' ').trim();
			return !t;
		}

		function isLikelyEmptySpacer(para) {
			if (!para || para.classList.contains('w-img') || para.querySelector('table')) return false;
			if (para.getAttribute('data-marker') || para.getAttribute('data-fline') === '1') return false;
			if (para.getAttribute('data-block') || para.getAttribute('data-blocks')) return false;
			var body = paraBodyEl(para);
			return !(body.innerText || body.textContent || '').replace(/\s/g, '');
		}

		function readParaMarkers(para) {
			// Attributes are the source of truth — never restore from .mk badges
			// (that made „Изчисти маркери“ put line markers back).
			var lineMk = para.getAttribute('data-marker') || null;
			if (lineMk === '') lineMk = null;
			if (para.getAttribute('data-fline') === '1' && (lineMk === 'F' || !lineMk)) {
				lineMk = 'Fline';
			}
			if (lineMk && isBlockMarker(lineMk)) lineMk = null;
			var blocks = decodeBlocksAttr(para.getAttribute('data-blocks'));
			if (!blocks.length) {
				blocks = normalizeBlocksList(
					null,
					para.getAttribute('data-block'),
					para.getAttribute('data-block-id'),
					para.getAttribute('data-pid')
				);
			}
			return {
				lineMk: lineMk,
				blockMk: blocks.length ? blocks[0].mk : null,
				blockId: blocks.length ? blocks[0].id : null,
				blocks: blocks
			};
		}

		function formatLineSfb(lineMk, body) {
			var t = (body || '').replace(/\u00a0/g, ' ').replace(/[ \t]+$/g, '').trim();
			if (lineMk === 'Fline') return 'F\t' + t;
			if (lineMk && isLineMarker(lineMk) && !isBlockMarker(lineMk)) {
				return lineMk + '\t' + t;
			}
			if (t === '') return '';
			return '\t' + t;
		}

		function footnoteLinesForPara(para) {
			var pid = para && para.getAttribute('data-pid');
			if (!pid || !state.session || !state.session.paragraphs) return [];
			var sp = null;
			for (var i = 0; i < state.session.paragraphs.length; i++) {
				if (state.session.paragraphs[i] && state.session.paragraphs[i].id === pid) {
					sp = state.session.paragraphs[i];
					break;
				}
			}
			if (!sp || !sp.applied || !sp.applied.footnotes || !sp.footnoteRefs || !sp.footnoteRefs.length) {
				return [];
			}
			var refs = sp.footnoteRefs;
			var n = refs.length;
			// Per-paragraph marks (docs/sfb/footnote + ConvertFootnotesToSFB):
			// one note → *; several → *1 *2 *3 — never Word's global 26.
			return refs.map(function (fn, idx) {
				var mark = (n === 1) ? '*' : ('*' + (idx + 1));
				var note = String(fn.text || '').replace(/\s+/g, ' ').trim();
				return '\t[' + mark + (note ? (' ' + note) : '') + ']';
			});
		}

		function textFromWordView() {
			var lines = [];
			var paras = $$('#word-view .para');
			var prevBlocks = [];
			var i;
			for (i = 0; i < paras.length; i++) {
				var para = paras[i];
				var m = readParaMarkers(para);
				var cur = m.blocks || [];
				// Empty spacer: attribute-only check (no paraBodyText / no O(n²) clones)
				if (isLikelyEmptySpacer(para) && !m.lineMk && !cur.length) {
					if (prevBlocks.length) {
						var nextBlocks = null;
						for (var look = i + 1; look < paras.length; look++) {
							if (isLikelyEmptySpacer(paras[look])) continue;
							nextBlocks = readParaMarkers(paras[look]).blocks || [];
							break;
						}
						if (nextBlocks && nextBlocks.length) {
							var same = prevBlocks.length <= nextBlocks.length;
							for (var s = 0; same && s < prevBlocks.length; s++) {
								if (prevBlocks[s].id !== nextBlocks[s].id) same = false;
							}
							if (same) continue; // inside block — skip spacer
						}
					}
					lines.push('');
					continue;
				}
				var common = 0;
				while (
					common < prevBlocks.length
					&& common < cur.length
					&& prevBlocks[common].id === cur[common].id
				) {
					common++;
				}
				for (var c = prevBlocks.length - 1; c >= common; c--) {
					lines.push(prevBlocks[c].mk + '$');
				}
				for (var o = common; o < cur.length; o++) {
					lines.push(cur[o].mk + '>' + (cur[o].arg ? ('\t' + cur[o].arg) : ''));
				}
				if (para.getAttribute('data-ptype') === 'table' || para.classList.contains('w-table')) {
					var tOpts = {};
					var tTitle = para.getAttribute('data-table-title') || '';
					if (tTitle) tOpts.title = tTitle;
					var isChance = (cur || []).some(function (b) {
						return b.mk === 'M' && b.arg === 'js-chance-table';
					});
					if (isChance) {
						tOpts.noHeader = true;
						if (!tOpts.title) tOpts.title = 'Таблица на шанса';
					}
					tableToSfbLines(tableRowsFromDom(para), tOpts).forEach(function (tl) { lines.push(tl); });
					prevBlocks = cur;
					continue;
				}
				var imgOpts = readImageOptsFromPara(para);
				if (imgOpts && imgOpts.image) {
					lines.push('\t' + formatImageSfbMarker(imgOpts));
					prevBlocks = cur;
					continue;
				}
				var body = paraBodyText(para);
				var fnLines = footnoteLinesForPara(para);
				if (fnLines.length) {
					body = body.replace(/\[(\d+)\]/g, function (_, num) {
						return fnLines.length === 1 ? '*' : ('*' + num);
					});
				}
				lines.push(formatLineSfb(m.lineMk, body));
				fnLines.forEach(function (fl) { lines.push(fl); });
				prevBlocks = cur;
			}
			for (var x = prevBlocks.length - 1; x >= 0; x--) {
				lines.push(prevBlocks[x].mk + '$');
			}
			return lines.join('\n').replace(/\n{4,}/g, '\n\n\n') + '\n';
		}

		function deleteParasByIds(ids) {
			if (!ids || !ids.length) return;
			var box = $('#word-view');
			if (!box) return;
			ids.forEach(function (pid) {
				var el = box.querySelector('.para[data-pid="' + pid + '"]');
				if (el) el.parentNode.removeChild(el);
				delete state.checkedPids[pid];
				if (state.selectedPid === pid) state.selectedPid = null;
				if (state.anchorPid === pid) state.anchorPid = null;
				if (state.session && state.session.paragraphs) {
					state.session.paragraphs = state.session.paragraphs.filter(function (p) {
						return p.id !== pid;
					});
				}
			});
			state.wordDirty = true;
			updateParaSelUi();
			scheduleWordSave();
			toast(ids.length === 1 ? 'Блокът е изтрит' : ('Изтрити блокове: ' + ids.length));
		}

		function selectRange(fromPid, toPid) {
			var paras = visibleWordParas();
			var a = -1;
			var b = -1;
			paras.forEach(function (p, i) {
				var id = p.getAttribute('data-pid');
				if (id === fromPid) a = i;
				if (id === toPid) b = i;
			});
			if (a < 0 || b < 0) return;
			var lo = Math.min(a, b);
			var hi = Math.max(a, b);
			for (var i = lo; i <= hi; i++) {
				setChecked(paras[i].getAttribute('data-pid'), true);
			}
		}

		var wordSaveTimer = null;
		function scheduleWordSave() {
			clearTimeout(wordSaveTimer);
			var st = $('#word-save-status');
			if (st) st.textContent = 'незаписани промени…';
			// Deliberately no autosave timer:
			// edits stay local until explicit "Запиши" or a server action truly needs sync.
		}

		function extractImageNameFromPara(para) {
			if (!para) return '';
			var named = para.getAttribute('data-image');
			if (named) return named;
			var body = paraBodyText(para).replace(/\u00a0/g, ' ').trim();
			var m = body.match(/^\{img:([^}|]+)(?:\|[^}]*)?\}$/i)
				|| body.match(/^картинка\s*[·.:\-–]?\s*(\S+)/i);
			return m ? String(m[1] || '').trim() : '';
		}

		function paragraphsFromWordView() {
			// Last row wins per data-pid — guards against a raced chunked render that
			// left duplicate DOM nodes (unformatted + formatted copies in SFB).
			var byId = {};
			var order = [];
			$$('#word-view .para').forEach(function (para) {
				var m = readParaMarkers(para);
				var pid = para.getAttribute('data-pid');
				if (!pid) return;
				var isTable = para.getAttribute('data-ptype') === 'table' || para.classList.contains('w-table');
				var row;
				if (isTable) {
					var trows = tableRowsFromDom(para);
					row = {
						id: pid,
						type: 'table',
						plain: trows.map(function (r) { return r.join(' | '); }).join(' · '),
						rows: trows,
						manualMarker: m.lineMk,
						blockMarker: m.blockMk,
						blockId: m.blockId,
						blocks: m.blocks || [],
						fline: false,
						applied: { table: true }
					};
					var tt = para.getAttribute('data-table-title');
					if (tt) row.tableTitle = tt;
				} else {
					var imgOpts = readImageOptsFromPara(para);
					if (imgOpts && imgOpts.image) {
						row = {
							id: pid,
							type: 'paragraph',
							plain: '',
							runs: [],
							image: imgOpts.image,
							imageAlt: imgOpts.imageAlt || '',
							imageCaption: imgOpts.imageCaption || '',
							imageFloat: imgOpts.imageFloat || '',
							manualMarker: m.lineMk,
							blockMarker: m.blockMk,
							blockId: m.blockId,
							blocks: m.blocks || [],
							fline: false,
							// Editor export is always the real SFB form — keep rebuildText from
							// reverting to the "[картинка: …]" placeholder.
							applied: { image: true }
						};
					} else {
						row = {
							id: pid,
							plain: paraBodyText(para).replace(/\u00a0/g, ' ').replace(/[ \t]+$/g, ''),
							manualMarker: m.lineMk,
							blockMarker: m.blockMk,
							blockId: m.blockId,
							blocks: m.blocks || [],
							fline: m.lineMk === 'Fline' || para.getAttribute('data-fline') === '1'
						};
					}
				}
				if (!Object.prototype.hasOwnProperty.call(byId, pid)) {
					order.push(pid);
				}
				byId[pid] = row;
			});
			return order.map(function (id) { return byId[id]; });
		}

		function saveWordEditor(silent) {
			if (!state.session) return Promise.resolve({ ok: true });
			// No local edits: do not hit the server just because the button was pressed.
			if (!state.wordDirty) {
				var st0 = $('#word-save-status');
				if (st0) st0.textContent = 'Записано';
				if (!silent) toast('Няма нови промени');
				return Promise.resolve({ ok: true, skipped: true });
			}
			var text = textFromWordView();
			var st = $('#word-save-status');
			if (st) st.textContent = 'Запис…';
			if (!String(text || '').trim()) {
				if (st) st.textContent = 'Празен текст — отказ';
				if (!silent) toast('Празен текст — записът е отказан');
				return Promise.resolve({ ok: false, error: 'empty' });
			}
			return api(routes.text, {
				method: 'POST',
				body: {
					text: text,
					paragraphs: paragraphsFromWordView(),
					light: !!silent
				}
			}).then(function (data) {
				if (!data.ok) {
					if (st) st.textContent = data.error || 'Грешка';
					if (!silent) toast(data.error || 'Грешка');
					return data;
				}
				state.wordDirty = false;
				setSession(data.session, { keepWord: true, skipFindList: true, skipSfbPreview: !!silent });
				if (st) st.textContent = 'Записано';
				if (!silent) toast('Редакторът е записан');
				var prev = $('#sfb-preview');
				if (prev && document.activeElement !== prev && data.session && !data.session.textOmitted) {
					prev.value = data.session.text || '';
					invalidateSfbParaIndex();
				} else if (prev && document.activeElement !== prev && silent) {
					prev.value = text;
					invalidateSfbParaIndex();
				}
				return data;
			});
		}

		/** Sync editor → server only when Word view has local edits. */
		function ensureWordSynced() {
			clearTimeout(wordSaveTimer);
			if (!state.session || !state.wordDirty) {
				return Promise.resolve({ ok: true });
			}
			return saveWordEditor(true);
		}

		$('#word-view').addEventListener('click', function (e) {
			var badge = e.target.closest('.para-find-badge');
			if (badge) {
				e.preventDefault();
				e.stopPropagation();
				var fid = badge.getAttribute('data-jump-fid');
				focusFinding(findingById(fid), true);
				return;
			}
			var addBtn = e.target.closest('.para-add');
			if (addBtn) {
				e.preventDefault();
				e.stopPropagation();
				var addPara = addBtn.closest('.para');
				if (addPara) insertParaAfter(addPara);
				return;
			}
			var delBtn = e.target.closest('.para-del');
			if (delBtn) {
				e.preventDefault();
				e.stopPropagation();
				var delPara = delBtn.closest('.para');
				if (!delPara) return;
				var delId = delPara.getAttribute('data-pid');
				var ids = checkedCount() && state.checkedPids[delId]
					? Object.keys(state.checkedPids)
					: [delId];
				deleteParasByIds(ids);
				return;
			}
			var pick = e.target.closest('.para-pick');
			var para = e.target.closest('.para');
			if (!para) return;
			var pid = para.getAttribute('data-pid');
			state.selectedPid = pid;
			// Cache last clicked/focused table cell so row/col add/remove doesn't
			// accidentally fall back to the last row/column when focus shifts to a button.
			var cell = e.target && e.target.closest ? e.target.closest('td,th') : null;
			if (cell && cell.closest && cell.closest('#word-view .w-table')) {
				state.tableActiveCell = cell;
			}
			if (pick) {
				// Capture BEFORE clearChecked — it patches checkbox DOM and would
				// make pick.checked look false (that was why marking "didn't work").
				var wantPick = !!pick.checked;
				if (!(e.ctrlKey || e.metaKey || e.shiftKey) && wantPick) {
					clearChecked();
				}
				setChecked(pid, wantPick);
				state.skipNextPickChangePid = pid;
				state.anchorPid = pid;
				updateParaSelUi();
				return;
			}
			if (e.shiftKey && state.anchorPid) {
				e.preventDefault();
				selectRange(state.anchorPid, pid);
				updateParaSelUi();
				return;
			}
			if (e.ctrlKey || e.metaKey) {
				e.preventDefault();
				setChecked(pid, !state.checkedPids[pid]);
				state.anchorPid = pid;
				updateParaSelUi();
				return;
			}
			/* Plain click marks this paragraph — no Ctrl needed. Text stays editable. */
			clearChecked();
			setChecked(pid, true);
			state.anchorPid = pid;
			updateParaSelUi();
			if (state.sfbClickSync) revealParaInSfb(para);
		});
		$('#word-view').addEventListener('change', function (e) {
			var pick = e.target.closest('.para-pick');
			if (!pick) return;
			var para = pick.closest('.para');
			if (!para) return;
			var pid = para.getAttribute('data-pid');
			if (state.skipNextPickChangePid === pid) {
				state.skipNextPickChangePid = null;
				return;
			}
			state.selectedPid = pid;
			state.anchorPid = pid;
			var wantCh = !!pick.checked;
			if (!(e.ctrlKey || e.metaKey || e.shiftKey) && wantCh) {
				clearChecked();
			}
			setChecked(pid, wantCh);
			updateParaSelUi();
		});
		$('#word-view').addEventListener('keyup', rememberSelection);
		$('#word-view').addEventListener('mouseup', rememberSelection);
		$('#word-view').addEventListener('input', function () {
			state.wordDirty = true;
			scheduleWordSave();
		});
		$('#word-view').addEventListener('keydown', function (e) {
			if (e.altKey && (e.key === 'ArrowUp' || e.key === 'ArrowDown')) {
				e.preventDefault();
				moveBlockSelection(e.key === 'ArrowUp' ? -1 : 1, e.shiftKey);
				return;
			}
			var inBody = e.target && e.target.closest && e.target.closest('.para-body');
			if (e.code === 'Space' && (e.altKey || !inBody)) {
				e.preventDefault();
				toggleSelectedBlockCheck();
				return;
			}
			if (e.key === 'Enter' && !e.shiftKey && !e.altKey) {
				if (inBody) {
					e.preventDefault();
					var para = inBody.closest('.para');
					insertParaAfter(para);
					return;
				}
			}
			if (!(e.ctrlKey || e.metaKey)) return;
			if (e.key !== 'Delete' && e.key !== 'Backspace') return;
			var ids = Object.keys(state.checkedPids);
			if (!ids.length && state.selectedPid) ids = [state.selectedPid];
			if (!ids.length) return;
			e.preventDefault();
			deleteParasByIds(ids);
		});

		function isSfbPanelOpen() {
			var box = $('#sfb-text-box');
			return !!(box && !box.classList.contains('is-collapsed'));
		}

		/**
		 * After a local Word edit: mark dirty + debounced save.
		 * Avoid full-document SFB rebuild / server POST on every click (lags big gamebooks).
		 */
		function noteWordChange(msg) {
			state.wordDirty = true;
			scheduleWordSave();
			if (isSfbPanelOpen()) {
				clearTimeout(noteWordChange._t);
				noteWordChange._t = setTimeout(function () {
					if (!isSfbPanelOpen()) return;
					showSfbResult(textFromWordView(), null);
				}, 500);
			}
			if (msg) toast(msg);
		}

		function showSfbResult(text, msg) {
			var open = isSfbPanelOpen();
			var prev = $('#sfb-preview');
			if (prev && open) {
				prev.value = text || '';
				prev.classList.add('just-updated');
				clearTimeout(showSfbResult._t);
				showSfbResult._t = setTimeout(function () { prev.classList.remove('just-updated'); }, 1800);
			}
			var box = $('#sfb-text-box');
			if (box && open) box.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
			if (msg) toast(msg);
		}

		/** Make style/marker targets visibly checked (not only orange focus). */
		function ensureTargetsChecked(ids) {
			if (!ids || !ids.length) return;
			ids.forEach(function (id) { setChecked(id, true); });
			if (!state.selectedPid) state.selectedPid = ids[0];
			updateParaSelUi();
		}

		function targetParaIdsForMarker() {
			var checked = Object.keys(state.checkedPids);
			if (checked.length) {
				return $$('#word-view .para').map(function (p) {
					return p.getAttribute('data-pid');
				}).filter(function (id) {
					return !!state.checkedPids[id];
				});
			}
			if (state.selectedPid) return [state.selectedPid];
			return [];
		}

		function syncSessionMarkersFromDom() {
			if (!state.session || !state.session.paragraphs) return;
			var byId = {};
			paragraphsFromWordView().forEach(function (ep) { byId[ep.id] = ep; });
			state.session.paragraphs.forEach(function (p) {
				var ep = byId[p.id];
				if (!ep) return;
				p.manualMarker = ep.manualMarker;
				p.blockMarker = ep.blockMarker;
				p.blockId = ep.blockId;
				p.blocks = ep.blocks || [];
			});
		}

		/**
		 * Refresh block badges/classes. Pass para ids to limit work (big gamebooks).
		 * Always keeps M> style args — previously they were stripped every refresh.
		 */
		function refreshBlockChrome(optIds) {
			var paras = $$('#word-view .para');
			var idxSet = null;
			if (optIds && optIds.length) {
				var want = {};
				optIds.forEach(function (id) { want[id] = true; });
				idxSet = {};
				paras.forEach(function (para, idx) {
					if (!want[para.getAttribute('data-pid')]) return;
					if (idx > 0) idxSet[idx - 1] = true;
					idxSet[idx] = true;
					if (idx < paras.length - 1) idxSet[idx + 1] = true;
				});
			}
			paras.forEach(function (para, idx) {
				if (idxSet && !idxSet[idx]) return;
				var m = readParaMarkers(para);
				var prev = idx > 0 ? readParaMarkers(paras[idx - 1]) : null;
				var next = idx < paras.length - 1 ? readParaMarkers(paras[idx + 1]) : null;
				var blocks = annotateBlockEdges(
					m.blocks || [],
					prev ? prev.blocks : [],
					next ? next.blocks : []
				);
				var start = blocks.some(function (b) { return b.start; });
				var end = blocks.some(function (b) { return b.end; });
				para.classList.toggle('has-marker', !!(m.lineMk || blocks.length));
				para.classList.toggle('in-block', !!blocks.length);
				para.classList.toggle('block-start', start);
				para.classList.toggle('block-end', end);
				if (m.lineMk) para.setAttribute('data-marker', m.lineMk);
				else para.removeAttribute('data-marker');
				if (m.lineMk === 'Fline') para.setAttribute('data-fline', '1');
				else para.removeAttribute('data-fline');
				setBlocksOnPara(para, blocks.map(function (b) {
					var item = { mk: b.mk, id: b.id };
					if (b.arg) item.arg = b.arg;
					return item;
				}));
				var body = paraBodyEl(para);
				$$('.mk', body).forEach(function (el) { el.parentNode.removeChild(el); });
				var badges = markerBadgesHtml({
					lineMk: m.lineMk,
					blocks: blocks,
					blockMk: blocks.length ? blocks[0].mk : null,
					blockStart: start,
					blockEnd: end
				});
				if (badges) {
					var wrap = document.createElement('div');
					wrap.innerHTML = badges;
					while (wrap.lastChild) {
						body.insertBefore(wrap.lastChild, body.firstChild);
					}
				}
			});
			if (!optIds || !optIds.length) {
				syncSessionMarkersFromDom();
				applyViewFilter();
			}
		}

		function setLineMarkerOnPara(para, mk) {
			if (mk === 'F') mk = 'Fline';
			if (mk) para.setAttribute('data-marker', mk);
			else para.removeAttribute('data-marker');
			if (mk === 'Fline') para.setAttribute('data-fline', '1');
			else para.removeAttribute('data-fline');
		}

		function setBlocksOnPara(para, blocks) {
			blocks = normalizeBlocksList(blocks, null, null, para.getAttribute('data-pid'));
			if (blocks.length) {
				para.setAttribute('data-blocks', encodeBlocksAttr(blocks));
				para.setAttribute('data-block', blocks[0].mk);
				para.setAttribute('data-block-id', blocks[0].id);
			} else {
				para.removeAttribute('data-blocks');
				para.removeAttribute('data-block');
				para.removeAttribute('data-block-id');
			}
		}

		function setBlockOnPara(para, blockMk, blockId) {
			if (blockMk) {
				setBlocksOnPara(para, [{ mk: blockMk, id: blockId || newBlockId() }]);
			} else {
				setBlocksOnPara(para, []);
			}
		}

		function blockIdExistsOutside(blockId, selectedSet, allParas) {
			for (var i = 0; i < allParas.length; i++) {
				var pid = allParas[i].getAttribute('data-pid');
				if (selectedSet[pid]) continue;
				var blocks = readParaMarkers(allParas[i]).blocks || [];
				for (var j = 0; j < blocks.length; j++) {
					if (blocks[j].id === blockId) return true;
				}
			}
			return false;
		}

		function selectionEqualsBlockGroup(blockId, selectedSet, allParas) {
			var groupCount = 0;
			var selectedInGroup = 0;
			allParas.forEach(function (para) {
				var pid = para.getAttribute('data-pid');
				var blocks = readParaMarkers(para).blocks || [];
				var has = blocks.some(function (b) { return b.id === blockId; });
				if (!has) return;
				groupCount++;
				if (selectedSet[pid]) selectedInGroup++;
			});
			return groupCount > 0 && groupCount === selectedInGroup
				&& selectedInGroup === Object.keys(selectedSet).length;
		}

		function applyNestedBlockMarker(mk, ids) {
			var bid = newBlockId();
			var selectedSet = {};
			ids.forEach(function (id) { selectedSet[id] = true; });
			var allParas = $$('#word-view .para');
			ids.forEach(function (pid) {
				var para = $('#word-view .para[data-pid="' + pid + '"]');
				if (!para) return;
				var old = (readParaMarkers(para).blocks || []).filter(function (b) { return b.mk !== mk; });
				var extendsOut = old.some(function (b) {
					return blockIdExistsOutside(b.id, selectedSet, allParas);
				});
				var next;
				if (extendsOut) {
					next = old.concat([{ mk: mk, id: bid }]);
				} else if (
					old.length === 1
					&& selectionEqualsBlockGroup(old[0].id, selectedSet, allParas)
				) {
					next = [{ mk: mk, id: bid }];
				} else {
					next = [{ mk: mk, id: bid }].concat(old);
				}
				setBlocksOnPara(para, next);
			});
		}

		function contiguousRuns(ids) {
			var set = {};
			ids.forEach(function (id) { set[id] = true; });
			var runs = [];
			var cur = [];
			$$('#word-view .para').forEach(function (para) {
				var id = para.getAttribute('data-pid');
				if (set[id]) {
					cur.push(para);
				} else if (cur.length) {
					runs.push(cur);
					cur = [];
				}
			});
			if (cur.length) runs.push(cur);
			return runs;
		}

		/** Strip {e}/{s}/… wrappers, short _/__, and [* …] footnote body wrap. Keep \* escapes. */
		function stripInlineMarkersFromText(raw) {
			var t = String(raw || '');
			// Combined bold+italic / collision artifact first
			t = t.replace(/\{s\}\{e\}([^\n]+?)\{\/e\}\{\/s\}/g, '$1');
			t = t.replace(/\{e\}\{s\}([^\n]+?)\{\/s\}\{\/e\}/g, '$1');
			t = t.replace(/\{s\}_([^\n]+?)_\{\/s\}/g, '$1');
			t = t.replace(/\{e\}__([^\n]+?)__\{\/e\}/g, '$1');
			t = t.replace(/(^|[^_])___([^_\n]+?)___(?!_)/g, '$1$2');
			t = t.replace(/\{\/(?:e|s|del|sup|sub|pre|m)\}/g, '');
			t = t.replace(/\{(?:e|s|del|sup|sub|pre|m)\}/g, '');
			// Short markers anywhere (repeat until stable for nested __ _ __)
			var prev;
			do {
				prev = t;
				t = t.replace(/__([^_\n]+?)__/g, '$1');
				t = t.replace(/(^|[^\\])_([^_\n]+?)_/g, '$1$2');
			} while (t !== prev);
			// Orphan _ / __ left from broken pairs (poetry lines often open-only)
			t = t.replace(/(^|[\t\s])__+(?=[\S])/gm, '$1');
			t = t.replace(/(^|[\t\s])_+(?=[\S])/gm, '$1');
			t = t.replace(/([^\s\t_])__+(?=[\t\s]|$)/gm, '$1');
			t = t.replace(/([^\s\t_])_+(?=[\t\s]|$)/gm, '$1');
			t = t.replace(/_+/g, function (m) {
				// leftover runs of _ with no letters around — drop
				return '';
			});
			var trimmed = t.replace(/\u00a0/g, ' ').trim();
			if (/^\[\s*\*+\d*(?:\s+|(?=\]))/u.test(trimmed) && /\]\s*$/u.test(trimmed)) {
				t = trimmed.replace(/^\[\s*\*+\d*\s*/u, '').replace(/\s*\]\s*$/u, '');
			}
			return t;
		}

		function clearMarkersOnPara(para) {
			setLineMarkerOnPara(para, null);
			setBlocksOnPara(para, []);
			para.classList.remove('has-marker', 'in-block', 'block-start', 'block-end');
			if (para.classList.contains('w-img') || para.querySelector('table')) {
				var bodyOnly = paraBodyEl(para);
				$$('.mk', bodyOnly).forEach(function (el) { el.parentNode.removeChild(el); });
				return;
			}
			var body = paraBodyEl(para);
			// Drop badge DOM first so nothing can resurrect markers
			$$('.mk', body).forEach(function (el) { el.parentNode.removeChild(el); });
			// Unwrap visual <sup class="w-sup">*</sup> footnote marks inserted by tools
			$$('sup.w-sup', body).forEach(function (el) {
				var tx = el.textContent || '';
				if (tx === '*' || /^\*+\d*$/.test(tx)) {
					el.parentNode.removeChild(el);
				} else {
					el.parentNode.replaceChild(document.createTextNode(tx), el);
				}
			});
			var raw = paraBodyText(para);
			var next = stripInlineMarkersFromText(raw);
			while (body.firstChild) body.removeChild(body.firstChild);
			if (next !== '') {
				body.appendChild(document.createTextNode(next));
			}
		}

		function clearInlineFromSelection() {
			restoreSelection();
			var sel = window.getSelection();
			var root = $('#word-view');
			if (!sel || sel.rangeCount === 0 || sel.isCollapsed || !root) return false;
			var range = sel.getRangeAt(0);
			if (!root.contains(range.commonAncestorContainer)) return false;
			var selected = range.toString();
			if (!selected) return false;
			var cleaned = stripInlineMarkersFromText(selected);
			if (cleaned === selected) return false;
			range.deleteContents();
			range.insertNode(document.createTextNode(cleaned));
			sel.removeAllRanges();
			return true;
		}

		/** Strip _/__/{e}/{s}/… and visual italic/bold from selected paras; keep >/C/… */
		function clearInlineAccentsOnPara(para) {
			if (!para || para.classList.contains('w-img') || para.querySelector('table')) return false;
			var body = paraBodyEl(para);
			if (!body) return false;
			// Unwrap visual emphasis / already-applied done-mark spans (keep .mk badges)
			$$('.w-italic, .w-bold, .w-underline, .w-strike, .done-mark, .w-sup, .w-sub', body).forEach(function (el) {
				if (el.classList.contains('mk')) return;
				var tx = el.textContent || '';
				el.parentNode.replaceChild(document.createTextNode(tx), el);
			});
			var raw = paraBodyText(para);
			var next = stripInlineMarkersFromText(raw).replace(/\u00a0/g, ' ').replace(/[ \t]+$/g, '');
			var badges = [];
			$$('.mk', body).forEach(function (el) { badges.push(el); });
			while (body.firstChild) body.removeChild(body.firstChild);
			badges.forEach(function (mk) { body.appendChild(mk); });
			if (next !== '') body.appendChild(document.createTextNode(next));
			var pid = para.getAttribute('data-pid');
			if (pid && state.session && state.session.paragraphs) {
				state.session.paragraphs.forEach(function (p) {
					if (!p || p.id !== pid) return;
					p.plain = next;
					p.runs = next === '' ? [] : [{
						text: next,
						flags: { bold: false, italic: false, underline: false, strike: false, sup: false, sub: false }
					}];
				});
			}
			return raw !== next;
		}

		/** If selection sits in P> (poem) blocks, clear the whole contiguous block. */
		function expandIdsToPoemBlocks(ids) {
			if (!ids || !ids.length) return ids || [];
			var paras = $$('#word-view .para');
			var want = {};
			ids.forEach(function (id) { want[id] = true; });
			var poemBlockIds = {};
			paras.forEach(function (para) {
				var pid = para.getAttribute('data-pid');
				if (!want[pid]) return;
				(readParaMarkers(para).blocks || []).forEach(function (b) {
					if (b && b.id && b.mk === 'P') poemBlockIds[b.id] = true;
				});
			});
			var poemKeys = Object.keys(poemBlockIds);
			if (!poemKeys.length) return ids;
			var out = [];
			var seen = {};
			paras.forEach(function (para) {
				var pid = para.getAttribute('data-pid');
				if (!pid || seen[pid]) return;
				var hit = want[pid] || (readParaMarkers(para).blocks || []).some(function (b) {
					return b && b.id && poemBlockIds[b.id];
				});
				if (!hit) return;
				seen[pid] = true;
				out.push(pid);
			});
			return out;
		}

		function clearInlineAccentsOnTargets() {
			var ids = expandIdsToPoemBlocks(targetParaIdsForMarker());
			if (!ids.length) {
				toast('Маркирай абзаци (или кликни един), после „Махни акценти“');
				return;
			}
			var n = 0;
			ids.forEach(function (pid) {
				var para = $('#word-view .para[data-pid="' + pid + '"]');
				if (para && clearInlineAccentsOnPara(para)) n++;
			});
			state.wordDirty = true;
			showSfbResult(textFromWordView(), 'без акценти');
			ensureWordSynced().then(function () {
				toast(n ? ('Махнати акценти на ' + n + ' абз. (записано)') : 'Нямаше _/__/курсив/болд в избраното');
			});
		}

		/** Clear every block marker in the whole Word view (not only selection). */
		function clearAllBlockMarkers() {
			var n = 0;
			$$('#word-view .para').forEach(function (para) {
				var m = readParaMarkers(para);
				if (!(m.blocks && m.blocks.length) && !para.getAttribute('data-block')) return;
				setBlocksOnPara(para, []);
				n++;
			});
			return n;
		}

		function applyMarkersToTargets(mk) {
			var ids = targetParaIdsForMarker();
			if (mk === null) {
				// Block markers: always whole document. Line/inline: selection if any.
				var blockN = clearAllBlockMarkers();
				var clearedInlineSel = clearInlineFromSelection();
				var lineN = 0;
				if (ids.length) {
					ids.forEach(function (pid) {
						var para = $('#word-view .para[data-pid="' + pid + '"]');
						if (!para) return;
						setLineMarkerOnPara(para, null);
						lineN++;
					});
				}
				refreshBlockChrome();
				var msg = 'Изчистени блокови маркери';
				if (blockN) msg += ' (' + blockN + ' абз.)';
				else msg += ' (нямаше)';
				if (lineN) msg += '; едноредови на ' + lineN;
				if (clearedInlineSel) msg += ' (+ селекция)';
				noteWordChange(msg);
			} else {
				if (!ids.length) {
					toast('Кликни абзац или сложи отметка, после маркер');
					return false;
				}
				ensureTargetsChecked(ids);
				if (isBlockMarker(mk)) {
					applyNestedBlockMarker(mk, ids);
					refreshBlockChrome(ids);
					var n = ids.length;
					var depthHint = '';
					var sample = $('#word-view .para[data-pid="' + ids[0] + '"]');
					if (sample) {
						var depth = (readParaMarkers(sample).blocks || []).length;
						if (depth > 1) depthHint = ' (вложени: ' + depth + ')';
					}
					noteWordChange(
						n > 1
							? (mk + '>…' + mk + '$ около ' + n + ' абзаца' + depthHint)
							: ('Блок: ' + mk + '>…' + mk + '$' + depthHint)
					);
				} else {
					ids.forEach(function (pid) {
						var para = $('#word-view .para[data-pid="' + pid + '"]');
						if (!para) return;
						setLineMarkerOnPara(para, mk);
					});
					refreshBlockChrome(ids);
					noteWordChange(
						ids.length > 1
							? ('Едноредов ' + displayMarker(mk) + ' на ' + ids.length + ' абзаца')
							: ('Маркер: ' + displayMarker(mk))
					);
				}
			}
			return true;
		}

		function onMarkerButtonClick(btn) {
			var mk = btn.getAttribute('data-mk');
			if (mk === 'accent') {
				applyAccentMark();
				return;
			}
			if (mk === 'fn' || mk === 'fnmark') {
				applyFootnoteTool(mk);
				return;
			}
			if (mk === 'table-make') {
				makeTableFromSelection();
				return;
			}
			if (mk === 'link-int' || mk === 'link-ext' || mk === 'link-a' || mk === 'link-ep') {
				applyLinkMarker(mk);
				return;
			}
			if (isInlineMarker(mk)) {
				wrapSelectionWithMarker(mk);
				return;
			}
			applyMarkersToTargets(mk);
		}

		$$('#marker-bar [data-mk], [data-ribbon-pane="tables"] [data-mk]').forEach(function (btn) {
			btn.addEventListener('mousedown', function (e) {
				// Keep text selection when clicking marker buttons
				e.preventDefault();
				rememberSelection();
			});
			btn.addEventListener('click', function () { onMarkerButtonClick(btn); });
		});

		var btnTableMake = $('#btn-table-make');
		if (btnTableMake) {
			btnTableMake.addEventListener('mousedown', function (e) {
				e.preventDefault();
				rememberSelection();
			});
			btnTableMake.addEventListener('click', function () {
				makeTableFromSelection();
			});
		}
		var btnTableNew = $('#btn-table-new');
		if (btnTableNew) {
			btnTableNew.addEventListener('mousedown', function (e) { e.preventDefault(); });
			btnTableNew.addEventListener('click', insertEmptyTable);
		}

		function wrapSelectedTableWithM(arg) {
			var para = selectedTablePara();
			if (!para) {
				toast('Кликни таблицата, после Шанс/Дневник');
				return;
			}
			var pid = para.getAttribute('data-pid');
			var blocks = (readParaMarkers(para).blocks || []).filter(function (b) { return b.mk !== 'M'; });
			blocks.unshift({ mk: 'M', id: newBlockId(), arg: arg });
			setBlocksOnPara(para, blocks);
			refreshBlockChrome(pid ? [pid] : null);
			if (arg === 'js-chance-table') {
				para.setAttribute('data-table-title', 'Таблица на шанса');
				ensureTableCaptionDom(para, 'Таблица на шанса');
				syncTableParaFromDom(para);
			}
			noteWordChange('Обвито с M> ' + arg);
			if (pid) focusPara(pid);
		}

		// Styles tab: block M> / inline {m …}
		$$('[data-m-block]').forEach(function (btn) {
			btn.addEventListener('mousedown', function (e) {
				e.preventDefault();
				rememberSelection();
			});
			btn.addEventListener('click', function () {
				wrapParasWithMStyle(btn.getAttribute('data-m-block') || '');
			});
		});
		$$('[data-m-inline]').forEach(function (btn) {
			btn.addEventListener('mousedown', function (e) {
				e.preventDefault();
				rememberSelection();
			});
			btn.addEventListener('click', function () {
				wrapSelectionWithMStyle(btn.getAttribute('data-m-inline') || '');
			});
		});
		$$('[data-img-style]').forEach(function (btn) {
			btn.addEventListener('mousedown', function (e) {
				e.preventDefault();
			});
			btn.addEventListener('click', function () {
				applyImageStyle(btn.getAttribute('data-img-style') || '');
			});
		});

		function insertTableAtSelection(p, toastMsg) {
			if (!state.session) {
				toast('Няма зареден документ');
				return null;
			}
			if (!state.session.paragraphs) state.session.paragraphs = [];
			var list = state.session.paragraphs;
			var idx = -1;
			list.forEach(function (x, i) { if (x.id === state.selectedPid) idx = i; });
			if (idx >= 0) list.splice(idx + 1, 0, p);
			else list.push(p);
			state.checkedPids = {};
			state.checkedPids[p.id] = true;
			state.selectedPid = p.id;
			state.wordDirty = true;
			renderWordView().then(function () {
				focusPara(p.id);
				var para = $('#word-view .para[data-pid="' + p.id + '"]');
				if (para && p.tableTitle) para.setAttribute('data-table-title', p.tableTitle);
				var firstTd = para ? para.querySelector('td') : null;
				if (firstTd) {
					state.tableActiveCell = firstTd;
					try { firstTd.focus(); } catch (err) {}
				}
				showSfbResult(textFromWordView(), toastMsg || 'Нова таблица');
			});
			scheduleWordSave();
			toast(toastMsg || 'Нова таблица');
			return p;
		}

		function insertEmptyTable() {
			if (!state.session || state.session.kind !== 'word') {
				toast('Нужен е Word документ');
				return;
			}
			var raw = window.prompt('Размер: редове × колони (напр. 3x2 или 3 2)', '3x2');
			if (raw === null) return;
			var m = String(raw).trim().match(/^(\d+)\s*[xх×,\s]\s*(\d+)$/i)
				|| String(raw).trim().match(/^(\d+)\s+(\d+)$/);
			if (!m) {
				toast('Пример: 3x2');
				return;
			}
			var nrows = Math.max(1, Math.min(40, parseInt(m[1], 10) || 1));
			var ncols = Math.max(1, Math.min(20, parseInt(m[2], 10) || 1));
			var rows = [];
			for (var r = 0; r < nrows; r++) {
				var row = [];
				for (var c = 0; c < ncols; c++) row.push(normalizeTableCell(''));
				rows.push(row);
			}
			var pid = newParaId();
			insertTableAtSelection({
				id: pid,
				type: 'table',
				plain: '',
				rows: rows,
				runs: [],
				manualMarker: null,
				blockMarker: null,
				blockId: null,
				blocks: [],
				applied: { table: true },
				headingLevel: 0,
				centered: false,
				image: null,
				footnoteRefs: [],
				fline: false
			}, 'Нова таблица ' + nrows + '×' + ncols + ' — пиши в клетките');
		}

		function insertChanceTableTemplate() {
			var rows = [
				['7', '5', '10', '7', '8', '4', '11', '6', '9'],
				['4', '9', '6', '11', '5', '10', '7', '8', '12'],
				['8', '2', '5', '9', '7', '8', '3', '7', '6'],
				['6', '3', '7', '8', '4', '6', '9', '5', '10']
			];
			var pid = newParaId();
			var bid = newBlockId();
			insertTableAtSelection({
				id: pid,
				type: 'table',
				plain: 'Таблица на шанса',
				rows: rows,
				tableTitle: 'Таблица на шанса',
				runs: [],
				manualMarker: null,
				blockMarker: 'M',
				blockId: bid,
				blocks: [{ mk: 'M', id: bid, arg: 'js-chance-table' }],
				applied: { table: true },
				headingLevel: 0,
				centered: false,
				image: null,
				footnoteRefs: [],
				fline: false
			}, 'Нова таблица на шанса — редактирай клетките');
		}

		function tableAddRow() {
			var para = selectedTablePara();
			if (!para) { toast('Кликни таблицата'); return; }
			var rows = tableRowsFromDom(para);
			var cols = 1;
			rows.forEach(function (r) { cols = Math.max(cols, (r || []).length); });
			var blank = [];
			for (var i = 0; i < cols; i++) blank.push(normalizeTableCell(''));
			var td = activeTableCell();
			var ri = rows.length;
			if (td && td.parentNode) {
				var tr = td.parentNode;
				ri = Array.prototype.indexOf.call(tr.parentNode.children, tr);
				if (ri < 0) ri = rows.length;
				ri = ri + 1; // insert after active row
			}
			rows.splice(ri, 0, blank);
			rebuildSelectedTable(rows, { noSchedule: true });
			toast('Добавен ред');
		}

		function tableAddCol() {
			var para = selectedTablePara();
			if (!para) { toast('Кликни таблицата'); return; }
			var rows = tableRowsFromDom(para);
			var cols = 1;
			rows.forEach(function (r) { cols = Math.max(cols, (r || []).length); });
			var td = activeTableCell();
			var insCi = cols; // append by default
			if (td && td.parentNode) {
				var tr = td.parentNode;
				var ci = Array.prototype.indexOf.call(tr.children, td);
				if (ci >= 0) insCi = ci + 1; // insert after active cell column
			}
			rows = rows.map(function (r) {
				var copy = (r || []).slice();
				copy.splice(insCi, 0, normalizeTableCell(''));
				return copy;
			});
			rebuildSelectedTable(rows, { noSchedule: true });
			toast('Добавена колона');
		}

		function tableDelRow() {
			var para = selectedTablePara();
			if (!para) { toast('Кликни таблицата'); return; }
			var rows = tableRowsFromDom(para);
			if (rows.length <= 1) { toast('Остава поне 1 ред'); return; }
			var td = activeTableCell();
			var ri = 0;
			if (td) {
				var tr = td.parentNode;
				ri = Array.prototype.indexOf.call(tr.parentNode.children, tr);
			} else {
				ri = rows.length - 1;
			}
			rows.splice(ri, 1);
			rebuildSelectedTable(rows, { noSchedule: true });
			toast('Изтрит ред');
		}

		function tableDelCol() {
			var para = selectedTablePara();
			if (!para) { toast('Кликни таблицата'); return; }
			var rows = tableRowsFromDom(para);
			if (!rows[0] || rows[0].length <= 1) { toast('Остава поне 1 колона'); return; }
			var td = activeTableCell();
			var ci = rows[0].length - 1;
			if (td) ci = Array.prototype.indexOf.call(td.parentNode.children, td);
			rows = rows.map(function (r) {
				var copy = r.slice();
				if (ci >= 0 && ci < copy.length) copy.splice(ci, 1);
				return copy;
			});
			rebuildSelectedTable(rows, { noSchedule: true });
			toast('Изтрита колона');
		}

		function tableMergeNext() {
			var td = activeTableCell();
			if (!td) {
				toast('Кликни клетката, после Слепи текст →');
				return;
			}
			var next = td.nextElementSibling;
			if (!next || next.tagName !== 'TD') {
				toast('Няма клетка вдясно');
				return;
			}
			var a = (td.textContent || '').replace(/\u00a0/g, ' ').trim();
			var b = (next.textContent || '').replace(/\u00a0/g, ' ').trim();
			td.textContent = (a && b) ? (a + ' ' + b) : (a || b);
			next.parentNode.removeChild(next);
			var para = td.closest('.para');
			syncTableParaFromDom(para);
			toast('Текстът е слепен (поправка). За SFB colspan ползвай „|| кол.“');
		}

		function tableSetTitle() {
			var para = selectedTablePara();
			if (!para) {
				toast('Кликни таблицата първо');
				return;
			}
			var cur = para.getAttribute('data-table-title') || '';
			var raw = window.prompt('Заглавие на таблицата (# … след T>)', cur);
			if (raw === null) return;
			var title = String(raw).replace(/\s+/g, ' ').trim();
			if (title) {
				para.setAttribute('data-table-title', title);
			} else {
				para.removeAttribute('data-table-title');
			}
			ensureTableCaptionDom(para, title);
			syncTableParaFromDom(para);
			showSfbResult(textFromWordView(), title ? ('#\t' + title) : 'без заглавие');
			toast(title ? ('Заглавие: # ' + title) : 'Махнато заглавие');
		}

		function tableToggleTh() {
			var td = patchActiveCell(function (c) { c.th = !c.th; });
			if (td) toast(readCellFromTd(td).th ? 'Заглавна !' : 'Махнато !');
		}

		function tableBumpColspan() {
			var td = patchActiveCell(function (c) {
				c.colspan = (c.colspan || 1) + 1;
				if (c.colspan > 8) c.colspan = 1;
			});
			if (td) {
				var n = readCellFromTd(td).colspan || 1;
				toast(n > 1 ? ('Сливане на колони ' + new Array(n + 1).join('|')) : 'Без сливане на колони');
			}
		}

		function tableToggleRowMerge() {
			var td = patchActiveCell(function (c) {
				c.rowMerge = !c.rowMerge;
				if (c.rowMerge && !c.text) c.text = '';
			});
			if (td) toast(readCellFromTd(td).rowMerge ? 'Сливане с горния ред ^' : 'Махнато ^');
		}

		function tableSetAlign(ch) {
			var td = patchActiveCell(function (c) {
				c.align = c.align === ch ? '' : ch;
			});
			if (!td) return;
			var a = readCellFromTd(td).align;
			toast(a ? ('Подравняване ' + a) : 'Без хоризонтално подравняване');
		}

		function tableSetValign(ch) {
			var td = patchActiveCell(function (c) {
				c.valign = c.valign === ch ? '' : ch;
			});
			if (!td) return;
			var v = readCellFromTd(td).valign;
			toast(v ? ('Вертикално ' + v) : 'Без вертикално подравняване');
		}

		function tableToTextRows() {
			var para = selectedTablePara();
			if (!para) { toast('Кликни таблицата'); return; }
			var pid = para.getAttribute('data-pid');
			var rows = tableRowsFromDom(para);
			var list = state.session.paragraphs || [];
			var idx = -1;
			list.forEach(function (p, i) { if (p.id === pid) idx = i; });
			if (idx < 0) return;
			var newParas = rows.map(function (r) {
				var plain = (r || []).map(cellPlain).join(' | ');
				var id = newParaId();
				return makeParaData(id, plain, {});
			});
			list.splice.apply(list, [idx, 1].concat(newParas));
			state.checkedPids = {};
			state.selectedPid = newParas[0] ? newParas[0].id : null;
			newParas.forEach(function (p) { state.checkedPids[p.id] = true; });
			state.wordDirty = true;
			renderWordView();
			ensureWordSynced();
			toast('Таблица → текст с |. Оправи и „Оформи като T>“');
		}

		[
			['btn-table-add-row', tableAddRow],
			['btn-table-add-col', tableAddCol],
			['btn-table-del-row', tableDelRow],
			['btn-table-del-col', tableDelCol],
			['btn-table-merge-next', tableMergeNext],
			['btn-table-to-text', tableToTextRows],
			['btn-table-title', tableSetTitle],
			['btn-table-th', tableToggleTh],
			['btn-table-colspan', tableBumpColspan],
			['btn-table-rowspan', tableToggleRowMerge],
			['btn-table-align-l', function () { tableSetAlign('<'); }],
			['btn-table-align-c', function () { tableSetAlign('.'); }],
			['btn-table-align-r', function () { tableSetAlign('>'); }],
			['btn-table-valign-t', function () { tableSetValign('-'); }],
			['btn-table-valign-m', function () { tableSetValign('='); }],
			['btn-table-valign-b', function () { tableSetValign('_'); }],
			['btn-table-chance', function () { wrapSelectedTableWithM('js-chance-table'); }],
			['btn-table-gb-input', function () { wrapSelectedTableWithM('js-gamebook-input'); }],
			['btn-table-chance-new', insertChanceTableTemplate]
		].forEach(function (pair) {
			var el = $('#' + pair[0]);
			if (!el) return;
			// Keep cell focus — otherwise activeTableCell is lost on button click
			el.addEventListener('mousedown', function (e) { e.preventDefault(); });
			el.addEventListener('click', pair[1]);
		});

		var wordViewEl = $('#word-view');
		if (wordViewEl) {
			wordViewEl.addEventListener('focusin', function (e) {
				var cell = e.target && e.target.closest ? e.target.closest('#word-view .w-table td, #word-view .w-table th') : null;
				if (cell) state.tableActiveCell = cell;
			});
		}

		function syncTablesGamebookTools() {
			var box = $('#tables-gamebook-tools');
			if (!box) return;
			box.hidden = state.mode !== 'gamebook';
		}
		syncTablesGamebookTools();

		function syncGamebookEpBar() {
			var bar = $('#gamebook-ep-bar');
			if (!bar) return;
			bar.hidden = !(state.mode === 'gamebook' && state.screen === 'format' && state.session && state.session.kind === 'word');
			updateGamebookEpStatus();
		}

		function findEpisodesHeaderPid(paras) {
			for (var i = 0; i < paras.length; i++) {
				var p = paras[i];
				var plain = String(p.plain || '').trim();
				if (!/^епизоди\b/i.test(plain)) continue;
				var mk = p.manualMarker || '';
				if (mk === '>' || p.headingLevel === 1 || p.centered) return p.id;
				if (/^епизоди$/i.test(plain)) return p.id;
			}
			return null;
		}

		function setParaPlainAndMarker(pid, plain, lineMk) {
			var para = $('#word-view .para[data-pid="' + pid + '"]');
			if (!para) return;
			var body = paraBodyEl(para);
			if (body) {
				$$('.mk', body).forEach(function (el) { el.parentNode.removeChild(el); });
				// keep structure simple — plain text + marker badges via refresh
				var textNode = document.createTextNode(plain);
				body.innerHTML = '';
				body.appendChild(textNode);
			}
			setLineMarkerOnPara(para, lineMk);
			if (state.session && state.session.paragraphs) {
				state.session.paragraphs.forEach(function (p) {
					if (p.id !== pid) return;
					p.plain = plain;
					p.runs = [{ text: plain, flags: {} }];
					p.manualMarker = lineMk;
					p.headingLevel = lineMk === '>' ? 1 : (lineMk === '>>' ? 2 : (p.headingLevel || 0));
					p.applied = p.applied || {};
					if (lineMk === '>' || lineMk === '>>') {
						p.applied.heading = { level: lineMk.length };
					}
				});
			}
		}

		function updateGamebookEpStatus() {
			var st = $('#gamebook-ep-status');
			if (!st) return;
			var paras = (state.session && state.session.paragraphs) || [];
			var hid = findEpisodesHeaderPid(paras);
			if (hid) {
				st.textContent = 'Има „Епизоди“ · при нужда пак посочи първия епизод и натисни бутона';
				return;
			}
			if (state.selectedPid) {
				st.textContent = 'Избран абзац · натисни „Епизоди оттук →“';
			} else {
				st.textContent = 'Кликни абзаца на първия епизод';
			}
		}

		function startEpisodesFromHere() {
			if (state.mode !== 'gamebook') return;
			var startPid = state.selectedPid;
			if (!startPid && checkedCount() === 1) {
				startPid = Object.keys(state.checkedPids)[0];
			}
			if (!startPid) {
				toast('Кликни първия епизод (напр. „1“)');
				return;
			}
			var paras = state.session.paragraphs || [];
			var startIdx = -1;
			paras.forEach(function (p, i) { if (p.id === startPid) startIdx = i; });
			if (startIdx < 0) {
				toast('Ненамерен абзац');
				return;
			}

			var headerPid = findEpisodesHeaderPid(paras);
			var headerBefore = false;
			if (headerPid) {
				paras.forEach(function (p, i) {
					if (p.id === headerPid && i < startIdx) headerBefore = true;
				});
			}

			if (!headerBefore) {
				var refPara = $('#word-view .para[data-pid="' + startPid + '"]');
				var headerEl = insertParaAfter(refPara, { before: true });
				if (!headerEl) {
					toast('Неуспешно поставяне на „Епизоди“');
					return;
				}
				headerPid = headerEl.getAttribute('data-pid');
				setParaPlainAndMarker(headerPid, 'Епизоди', '>');
				// re-resolve startIdx after insert
				paras = state.session.paragraphs || [];
				paras.forEach(function (p, i) { if (p.id === startPid) startIdx = i; });
			} else {
				// ensure marker on existing header
				var hp = paras.filter(function (p) { return p.id === headerPid; })[0];
				if (hp && (hp.manualMarker || '') !== '>') {
					setParaPlainAndMarker(headerPid, String(hp.plain || 'Епизоди').trim() || 'Епизоди', '>');
				}
			}

			var n = 0;
			paras = state.session.paragraphs || [];
			startIdx = -1;
			paras.forEach(function (p, i) { if (p.id === startPid) startIdx = i; });
			for (var i = startIdx; i < paras.length; i++) {
				var p = paras[i];
				if (!p || p.type === 'table' || p.image) continue;
				var trim = String(p.plain || '').trim();
				if (!/^\d{1,4}$/.test(trim)) continue;
				setParaPlainAndMarker(p.id, trim, '>>');
				n++;
			}

			// Mark related findings done
			if (state.session.findings) {
				state.session.findings.forEach(function (f) {
					if (f.kind === 'episode' && (f.label === 'Епизоди' || f.label === 'епизод >>')) {
						f.status = 'fixed';
					}
				});
			}

			refreshBlockChrome();
			state.wordDirty = true;
			showSfbResult(textFromWordView(), '> Епизоди + ' + n + ' × >>');
			ensureWordSynced();
			renderFindList();
			updateGamebookEpStatus();
			toast(n
				? ('Епизоди: заглавка + ' + n + ' епизода >> (крият се до мелето)')
				: 'Поставено „> Епизоди“ — няма числа за >> след избрания абзац');
		}

		var btnEpStart = $('#btn-ep-start-here');
		if (btnEpStart) {
			btnEpStart.addEventListener('click', startEpisodesFromHere);
		}

		var wordViewEl = $('#word-view');
		if (wordViewEl) {
			wordViewEl.addEventListener('input', function (e) {
				var td = e.target && e.target.closest ? e.target.closest('td') : null;
				if (!td || !td.closest('.w-table')) return;
				var para = td.closest('.para');
				syncTableParaFromDom(para);
			});
			wordViewEl.addEventListener('focusin', function (e) {
				var td = e.target && e.target.closest ? e.target.closest('td') : null;
				if (!td) return;
				var para = td.closest('.para');
				if (para) {
					var pid = para.getAttribute('data-pid');
					if (pid) focusPara(pid);
				}
			});
		}
		var btnCheckAccent = $('#btn-check-accent');
		if (btnCheckAccent) {
			btnCheckAccent.addEventListener('mousedown', function (e) {
				// keep textarea selection
				e.preventDefault();
			});
			btnCheckAccent.addEventListener('click', function () {
				applyAccentMark();
			});
		}
		$('#btn-clear-mk').addEventListener('mousedown', function (e) { e.preventDefault(); });
		$('#btn-clear-mk').addEventListener('click', function () {
			applyMarkersToTargets(null);
		});
		var btnClearInline = $('#btn-clear-inline');
		if (btnClearInline) {
			btnClearInline.addEventListener('mousedown', function (e) { e.preventDefault(); });
			btnClearInline.addEventListener('click', clearInlineAccentsOnTargets);
		}

		var btnSaveWord = $('#btn-save-word');
		if (btnSaveWord) {
			btnSaveWord.addEventListener('click', function () { saveWordEditor(false); });
		}
		var btnSfbClickSync = $('#btn-sfb-click-sync');
		if (btnSfbClickSync) {
			btnSfbClickSync.addEventListener('click', function () {
				var turningOn = !state.sfbClickSync;
				if (turningOn) {
					var box = $('#sfb-text-box');
					var prev = $('#sfb-preview');
					var openPane = function () {
						setSfbClickSync(true);
						if (!prev.value) {
							refreshSfbFromServer().then(function () {
								buildSfbParaIndex();
								toast('Синхрон → SFB: кликай в редактора');
							});
						} else {
							buildSfbParaIndex();
							toast('Синхрон → SFB: кликай в редактора');
						}
					};
					if (box && box.classList.contains('is-collapsed')) {
						setFoldOpen(box, true);
						refreshSfbFromServer().then(function () {
							setSfbClickSync(true);
							buildSfbParaIndex();
							toast('Синхрон → SFB включен');
						});
					} else {
						openPane();
					}
				} else {
					setSfbClickSync(false);
					toast('Синхрон → SFB изключен');
				}
			});
			setSfbClickSync(false);
		}
		var btnRefreshEditor = $('#btn-refresh-editor');
		if (btnRefreshEditor) {
			btnRefreshEditor.addEventListener('click', function () {
				if (state.wordDirty && !confirm('Има незаписани промени в редактора. Опресняването ги заменя със сървърния документ. Продължаваме?')) {
					return;
				}
				refreshEditorFromServer();
			});
		}
		var btnDelParas = $('#btn-del-paras');
		if (btnDelParas) {
			btnDelParas.addEventListener('click', function () {
				var ids = Object.keys(state.checkedPids);
				if (!ids.length) return;
				deleteParasByIds(ids);
			});
		}
		var btnAddPara = $('#btn-add-para');
		if (btnAddPara) {
			btnAddPara.addEventListener('click', function () {
				var ref = state.selectedPid
					? $('#word-view .para[data-pid="' + state.selectedPid + '"]')
					: $$('#word-view .para').slice(-1)[0];
				insertParaAfter(ref || null);
			});
		}
		var btnAddParaEnd = $('#btn-add-para-end');
		if (btnAddParaEnd) {
			btnAddParaEnd.addEventListener('click', function () {
				insertParaAfter(null);
			});
		}
		var btnClearSel = $('#btn-clear-sel');
		if (btnClearSel) {
			btnClearSel.addEventListener('click', function () { clearChecked(); });
		}
		var btnSelectAll = $('#btn-select-all');
		if (btnSelectAll) {
			btnSelectAll.addEventListener('click', function () {
				var n = 0;
				visibleWordParas().forEach(function (para) {
					setChecked(para.getAttribute('data-pid'), true);
					n++;
				});
				updateParaSelUi();
				toast(n ? ('Маркирани видимите: ' + n) : 'Няма видими абзаци');
			});
		}
		var btnSelectEmpty = $('#btn-select-empty');
		if (btnSelectEmpty) {
			btnSelectEmpty.addEventListener('click', function () {
				var n = 0;
				visibleWordParas().forEach(function (para) {
					if (isParaEmpty(para)) {
						setChecked(para.getAttribute('data-pid'), true);
						n++;
					}
				});
				updateParaSelUi();
				toast(n ? ('Маркирани празни: ' + n) : 'Няма празни блокове');
			});
		}
		$$('[data-view-filter]').forEach(function (btn) {
			btn.addEventListener('click', function () {
				state.viewFilter = btn.getAttribute('data-view-filter') || 'all';
				applyViewFilter();
				if (state.viewFilter === 'markers') {
					toast('Само редове с маркери — Alt+↑↓ за навигация');
				}
			});
		});
		var viewFilterQ = $('#view-filter-q');
		if (viewFilterQ) {
			viewFilterQ.addEventListener('input', function () {
				state.viewFilterQ = viewFilterQ.value || '';
				applyViewFilter();
			});
		}
		var btnClearViewFilter = $('#btn-clear-view-filter');
		if (btnClearViewFilter) {
			btnClearViewFilter.addEventListener('click', function () {
				resetViewFilter('all');
				toast('Показани са всички редове');
			});
		}

		function resetViewFilter(mode) {
			state.viewFilter = mode || 'all';
			state.viewFilterQ = '';
			var qEl = $('#view-filter-q');
			if (qEl) qEl.value = '';
			applyViewFilter();
		}

		function setRibbonTab(name) {
			var tabs = $$('.ws-tab[data-ribbon]');
			var panes = $$('[data-ribbon-pane]');
			if (!tabs.length) return;
			var found = false;
			tabs.forEach(function (tab) {
				var on = tab.getAttribute('data-ribbon') === name;
				if (on) found = true;
				tab.classList.toggle('is-active', on);
				tab.setAttribute('aria-selected', on ? 'true' : 'false');
			});
			if (!found) name = 'home';
			panes.forEach(function (pane) {
				var on = pane.getAttribute('data-ribbon-pane') === name;
				pane.classList.toggle('is-active', on);
				pane.hidden = !on;
			});
			state.ribbonTab = name;
			// Tables/Images filters must not stick after leaving those tabs —
			// otherwise a normal book looks like a blank Word pane ("0 таблици / N").
			if (name === 'tables') {
				state.viewFilter = 'tables';
				applyViewFilter();
			} else if (name === 'images') {
				state.viewFilter = 'images';
				applyViewFilter();
			} else if (state.viewFilter === 'tables' || state.viewFilter === 'images') {
				resetViewFilter('all');
			}
		}

		$$('.ws-tab[data-ribbon]').forEach(function (tab) {
			tab.addEventListener('click', function () {
				setRibbonTab(tab.getAttribute('data-ribbon'));
			});
		});
		setRibbonTab('home');

		$$('.sfb-fold-toggle').forEach(function (btn) {
			btn.addEventListener('click', function () {
				var fold = btn.closest ? btn.closest('.sfb-fold') : null;
				if (!fold) {
					fold = btn.parentNode;
					while (fold && !(fold.classList && fold.classList.contains('sfb-fold'))) {
						fold = fold.parentNode;
					}
				}
				if (!fold) return;
				var opening = fold.classList.contains('is-collapsed');
				setFoldOpen(fold, opening);
				// SFB preview may be stale/empty after fast one-by-one applies
				if (opening && fold.id === 'sfb-text-box') {
					refreshSfbFromServer();
				}
			});
		});
		syncSfbSplitter();

		(function initSfbSplitterDrag() {
			var split = $('#sfb-splitter');
			var box = $('#sfb-text-box');
			var ws = $('#doc-workspace');
			if (!split || !box || !ws) return;
			var dragging = false;
			var startY = 0;
			var startH = 0;
			split.addEventListener('mousedown', function (e) {
				if (box.classList.contains('is-collapsed')) return;
				e.preventDefault();
				dragging = true;
				startY = e.clientY;
				startH = box.getBoundingClientRect().height;
				split.classList.add('is-dragging');
				document.body.style.cursor = 'row-resize';
				document.body.style.userSelect = 'none';
			});
			document.addEventListener('mousemove', function (e) {
				if (!dragging) return;
				var dy = startY - e.clientY; // up → taller SFB pane
				var maxH = Math.max(160, Math.floor(ws.clientHeight * 0.7));
				var h = Math.min(maxH, Math.max(120, Math.round(startH + dy)));
				box.style.setProperty('--sfb-text-h', h + 'px');
				box.style.height = h + 'px';
			});
			document.addEventListener('mouseup', function () {
				if (!dragging) return;
				dragging = false;
				split.classList.remove('is-dragging');
				document.body.style.cursor = '';
				document.body.style.userSelect = '';
			});
		})();

		function transformCaseText(str, mode) {
			if (mode === 'upper') return str.toLocaleUpperCase('bg');
			if (mode === 'lower') return str.toLocaleLowerCase('bg');
			/* sentence: ПЪРВА ГЛАВА → Първа глава (per line) */
			return str.split('\n').map(function (line) {
				var m = line.match(/^((?:[ACDEFIPMST][>$]|>>>>>|>>>>|>>>|>>|>|@@|[|#@!F])?\t*)(.*)$/);
				var prefix = m ? m[1] : '';
				var rest = m ? m[2] : line;
				rest = rest.toLocaleLowerCase('bg');
						rest = rest.replace(/^([^A-Za-zÀ-ÿА-Яа-яЁёІіЇїЄє]*)([A-Za-zÀ-ÿА-Яа-яЁёІіЇїЄє])/, function (_, a, ch) {
					return a + ch.toLocaleUpperCase('bg');
				});
				return prefix + rest;
			}).join('\n');
		}

		function applyCaseToWordBodies(mode, targets) {
			var n = 0;
			targets.forEach(function (para) {
				var body = paraBodyEl(para);
				var raw = paraBodyText(para);
				var next = transformCaseText(raw, mode);
				var badges = $$('.mk', body);
				while (body.firstChild) body.removeChild(body.firstChild);
				badges.forEach(function (mk) { body.appendChild(mk); });
				body.appendChild(document.createTextNode(next));
				n++;
			});
			state.wordDirty = true;
			scheduleWordSave();
			updateParaSelUi();
			return n;
		}

		function applyCaseViaApi(mode, btn, st) {
			if (st) st.textContent = 'Замяна…';
			if (btn) btn.disabled = true;
			var action = mode === 'upper' ? 'case_upper' : (mode === 'lower' ? 'case_lower' : 'case_sentence');
			withBusy('Букви накуп', 'Сменя се регистърът — работи се…', function () {
				return ensureWordSynced().then(function (saved) {
					if (saved && saved.ok === false) {
						return { ok: false, error: (saved && saved.error) || 'Неуспешен запис' };
					}
					return api(routes.replace, {
						method: 'POST',
						body: { action: action }
					});
				}).then(function (data) {
					if (btn) btn.disabled = false;
					if (!data.ok) {
						if (st) st.textContent = data.error || 'Грешка';
						toast(data.error || 'Грешка');
						return;
					}
					state.wordDirty = false;
					setSession(data.session, {
						keepWord: false,
						skipWordRender: true,
						skipFindList: true,
						skipSfbPreview: true
					});
					return renderWordView().then(function () {
						showSfbResult(data.session.text || '', 'Букви: ' + mode);
						if (btn) btn.classList.add('is-done');
						if (st) st.textContent = 'Готово: ' + mode;
					});
				}).catch(function (err) {
					if (btn) btn.disabled = false;
					if (st) st.textContent = String(err);
				});
			});
		}

		function applyCaseMode(mode, btn) {
			var st = $('#replace-status');
			var rootView = $('#word-view');
			var sel = window.getSelection();
			/* Explicit text selection wins */
			if (sel && !sel.isCollapsed && rootView && rootView.contains(sel.anchorNode)) {
				var selected = sel.toString();
				if (selected) {
					try {
						var converted = transformCaseText(selected, mode);
						var range = sel.getRangeAt(0);
						range.deleteContents();
						range.insertNode(document.createTextNode(converted));
						sel.removeAllRanges();
					} catch (err) {
						toast('Неуспешна смяна на букви: ' + err);
						return;
					}
					state.wordDirty = true;
					scheduleWordSave();
					if (st) st.textContent = 'Букви (селекция): ' + mode;
					toast('Букви върху селекцията');
					return;
				}
			}
			var paras = rootView ? $$('#word-view .para') : [];
			var checked = paras.filter(function (p) {
				return state.checkedPids[p.getAttribute('data-pid')];
			});
			/* Checked blocks, otherwise whole document — not only the focused paragraph */
			var targets = checked.length ? checked : paras;
			if (!targets.length) {
				applyCaseViaApi(mode, btn, st);
				return;
			}
			var n = applyCaseToWordBodies(mode, targets);
			refreshBlockChrome();
			showSfbResult(textFromWordView());
			ensureWordSynced();
			if (st) {
				st.textContent = checked.length
					? ('Букви върху ' + n + ' избрани: ' + mode)
					: ('Букви върху целия документ (' + n + '): ' + mode);
			}
			toast(checked.length
				? ('Буквите са сменени в ' + n + ' блока')
				: ('Буквите са сменени в целия документ'));
			if (btn) btn.classList.add('is-done');
		}

		var replaceBusyTitles = {
			blank_lines: 'Празни редове',
			blanks: 'Празни редове',
			blank_single: 'Единичен празен',
			single_blank: 'Единичен празен',
			yi: 'ѝ → й',
			dashes: 'Тирета',
			quotes_bg: 'Кавички',
			quotes_fr: 'Кавички',
			quotes_straight: 'Кавички',
			spaces: 'Интервали',
			ellipsis: '… многоточие',
			dots: '… многоточие',
			tabs: 'Табулации',
			misc: 'Разни замени',
			optimize: 'Optimize _/__'
		};
		$$('[data-replace]').forEach(function (btn) {
			btn.addEventListener('click', function () {
				var action = btn.getAttribute('data-replace');
				var fromCheck = state.screen === 'check' || (btn.closest && btn.closest('#check-replace-toolbar'));
				var st = fromCheck ? $('#replace-status-check') : $('#replace-status');
				if (st) st.textContent = 'Замяна…';
				btn.disabled = true;
				var title = replaceBusyTitles[action] || ('Замяна: ' + action);
				withBusy(title, 'Оправя се целият документ — работи се…', function () {
					var runReplace = function () {
						var body = { action: action };
						// txt/sfb check screen: send the textarea so edits aren't lost
						if (fromCheck) {
							var cv = $('#check-view');
							if (cv && cv.value != null) body.text = cv.value;
						}
						return api(routes.replace, {
							method: 'POST',
							body: body
						});
					};
					var prep = fromCheck
						? Promise.resolve({ ok: true })
						: ensureWordSynced();
					return prep.then(function (saved) {
						if (saved && saved.ok === false) {
							toast((saved && saved.error) || 'Неуспешен запис преди замяна');
							return null;
						}
						return runReplace();
					}).then(function (data) {
						btn.disabled = false;
						if (!data) return;
						if (!data.ok) {
							if (st) st.textContent = data.error || 'Грешка';
							toast(data.error || 'Грешка');
							return;
						}
						state.wordDirty = false;
						setSession(data.session, {
							keepWord: fromCheck,
							skipWordRender: true,
							skipFindList: true,
							skipSfbPreview: true
						});
						if (fromCheck) {
							var text = (data.session && data.session.text != null)
								? data.session.text
								: '';
							var cv = $('#check-view');
							if (cv) cv.value = text;
							btn.classList.add('is-done');
							if (st) st.textContent = 'Готово: ' + action;
							toast('Замяна: ' + (replaceBusyTitles[action] || action));
							return null;
						}
						return renderWordView().then(function () {
							showSfbResult(data.session.text || '', 'Замяна: ' + action);
							btn.classList.add('is-done');
							if (st) st.textContent = 'Готово: ' + action;
						});
					}).catch(function (err) {
						btn.disabled = false;
						if (st) st.textContent = String(err);
						toast(String(err));
					});
				});
			});
		});

		$$('[data-case]').forEach(function (btn) {
			btn.addEventListener('click', function () {
				applyCaseMode(btn.getAttribute('data-case'), btn);
			});
		});

		$$('#find-bar [data-find-style]').forEach(function (btn) {
			btn.addEventListener('click', function () { startStyleFind(btn.getAttribute('data-find-style')); });
		});
		$('#btn-find-next').addEventListener('click', function () { jumpFind(1); });
		$('#btn-find-prev').addEventListener('click', function () { jumpFind(-1); });
		$('#find-text').addEventListener('keydown', function (e) {
			if (e.key !== 'Enter') return;
			e.preventDefault();
			var q = this.value.trim().toLowerCase();
			if (!q) return;
			findNav.nodes = $$('#word-view .para').filter(function (p) {
				return (p.textContent || '').toLowerCase().indexOf(q) !== -1;
			});
			findNav.idx = -1;
			if (!findNav.nodes.length) { toast('Няма съвпадения'); $('#find-status').textContent = '0'; return; }
			jumpFind(1);
		});

		function expandToggle() { setExpanded(!$('#doc-workspace').classList.contains('is-expanded')); }
		$('#btn-expand-doc').addEventListener('click', expandToggle);
		$('#btn-expand-open').addEventListener('click', function () { setExpanded(true); });
		$('#btn-expand-close').addEventListener('click', function () { setExpanded(false); });
		var btnWsTop = $('#btn-ws-top');
		if (btnWsTop) {
			btnWsTop.addEventListener('click', function () {
				var ws = $('#doc-workspace');
				var wordFold = $('#word-fold');
				if (wordFold) setFoldOpen(wordFold, true);
				if (ws && ws.classList.contains('is-expanded')) {
					ws.scrollTop = 0;
					var tools = ws.querySelector('.sfb-tools-stack');
					if (tools) tools.scrollTop = 0;
				} else {
					var anchor = $('#sfb-editor') || ws;
					if (anchor && anchor.scrollIntoView) {
						anchor.scrollIntoView({ behavior: 'smooth', block: 'start' });
					}
					if (window.scrollTo) window.scrollTo({ top: 0, behavior: 'smooth' });
				}
			});
		}
		$('#btn-scroll-focus').addEventListener('click', function () {
			var wordFold = $('#word-fold');
			if (wordFold) setFoldOpen(wordFold, true);
			var ws = $('#doc-workspace');
			var view = $('#word-view');
			if (ws && ws.classList.contains('is-expanded')) {
				if (view) view.scrollIntoView({ behavior: 'smooth', block: 'start' });
				else ws.scrollTop = 0;
			}
			if (view) {
				view.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
				view.focus();
			}
		});
		document.addEventListener('keydown', function (e) {
			if (e.key === 'Escape') {
				if ($('#doc-workspace').classList.contains('is-expanded')) setExpanded(false);
				closeModals();
			}
		});

		initInfoForm();

		// Restore session if any
		api(routes.session, { method: 'GET' }).then(function (data) {
			if (data.ok && data.session) {
				state.mode = data.session.mode;
				$('#mode-label').textContent = MODE_LABELS[state.mode] || state.mode;
				syncTablesGamebookTools();
				setSession(data.session);
				if (data.session.kind === 'txt') setScreen('check');
				else if (data.session.formatted && data.session.infoApplied) setScreen('check');
				else if (data.session.formatted) setScreen('info');
				else setScreen('format');
			}
		});
	}

	if (typeof user_functions !== 'undefined') {
		user_functions.push(boot);
	} else if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', boot);
	} else {
		boot();
	}
})();
