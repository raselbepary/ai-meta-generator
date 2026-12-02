(function () {
	'use strict';
	var cfg = window.AIMG || {};

	function request(action, data) {
		var fd = new FormData();
		fd.append('action', action);
		fd.append('nonce', cfg.nonce);
		if (cfg.taxonomy) {
			fd.append('object_type', 'term');
			fd.append('taxonomy', cfg.taxonomy);
		}
		Object.keys(data || {}).forEach(function (k) { fd.append(k, data[k]); });
		return fetch(cfg.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
			.then(function (r) { return r.json(); })
			.then(function (res) {
				if (!res || !res.success) {
					throw new Error((res && res.data && res.data.message) || 'Request failed.');
				}
				return res.data;
			});
	}

	// Grab unsaved title/content from Gutenberg or the classic editor.
	function liveEditorData() {
		try {
			if (window.wp && wp.data && wp.data.select('core/editor')) {
				var ed = wp.data.select('core/editor');
				return { title: ed.getEditedPostAttribute('title') || '', content: ed.getEditedPostContent() || '' };
			}
		} catch (e) {}
		var title = document.getElementById('title');
		var content = '';
		if (window.tinymce && tinymce.get('content') && !tinymce.get('content').isHidden()) {
			content = tinymce.get('content').getContent();
		} else if (document.getElementById('content')) {
			content = document.getElementById('content').value;
		}
		return { title: title ? title.value : '', content: content };
	}

	// Pick a sensible default: generate only what's missing.
	function defaultMode(title, desc) {
		var t = title.trim() !== '', d = desc.trim() !== '';
		if (t && !d) return 'description';
		if (d && !t) return 'title';
		return 'both';
	}

	// Highlight the button for whatever is missing, so the likely click stands out.
	function highlight(buttons, title, desc) {
		var mode = defaultMode(title, desc);
		buttons.forEach(function (b) { b.classList.toggle('button-primary', b.dataset.mode === mode); });
	}

	function setBusy(buttons, busy) {
		buttons.forEach(function (b) { b.disabled = busy; });
	}

	function applyResult(mode, d, titleEl, descEl) {
		if (mode !== 'description') { titleEl.value = d.title; titleEl.dispatchEvent(new Event('input')); }
		if (mode !== 'title') { descEl.value = d.description; descEl.dispatchEvent(new Event('input')); }
	}

	function setupCounters() {
		document.querySelectorAll('.aimg-count').forEach(function (el) {
			var input = document.getElementById(el.dataset.for);
			var max = parseInt(el.dataset.max, 10);
			function update() {
				var n = input.value.length;
				el.textContent = n + ' / ' + max;
				el.style.color = n > max ? '#d63638' : (n === 0 ? '#646970' : '#00a32a');
			}
			input.addEventListener('input', update);
			update();
		});
	}

	function setupMetaBox() {
		var gens = Array.prototype.slice.call(document.querySelectorAll('.aimg-gen'));
		if (!gens.length) return;
		var save = document.getElementById('aimg-save');
		var status = document.getElementById('aimg-status');
		var title = document.getElementById('aimg-title');
		var desc = document.getElementById('aimg-desc');
		var focus = document.getElementById('aimg-focus');
		highlight(gens, title.value, desc.value);

		function postId() {
			if (cfg.taxonomy) return cfg.postId;
			try {
				if (window.wp && wp.data && wp.data.select('core/editor')) {
					return wp.data.select('core/editor').getCurrentPostId();
				}
			} catch (e) {}
			var f = document.getElementById('post_ID');
			return f ? f.value : cfg.postId;
		}
		function say(msg, ok) {
			status.textContent = msg;
			status.style.color = ok === false ? '#d63638' : (ok ? '#00a32a' : '#646970');
		}

		gens.forEach(function (gen) { gen.addEventListener('click', function () {
			var live = liveEditorData();
			setBusy(gens, true);
			var mode = gen.dataset.mode;
			say(mode === 'both' ? 'Generating title and description…' : 'Generating ' + mode + '…');
			request('aimg_generate', {
				post_id: postId(),
				focus: focus.value,
				mode: mode,
				existing_title: title.value,
				existing_desc: desc.value,
				live_title: live.title,
				live_content: live.content
			}).then(function (d) {
				applyResult(mode, d, title, desc);
				say('Done. Review, then click “Save meta”.', true);
			}).catch(function (e) {
				say(e.message, false);
			}).finally(function () {
				setBusy(gens, false);
			});
		}); });

		save.addEventListener('click', function () {
			save.disabled = true;
			say('Saving…');
			request('aimg_save', { post_id: postId(), title: title.value, description: desc.value })
				.then(function () { say('Saved ✓', true); })
				.catch(function (e) { say(e.message, false); })
				.finally(function () { save.disabled = false; });
		});
	}

	function setupSettings() {
		var prov = document.getElementById('aimg-provider');
		if (!prov) return;
		var model = document.getElementById('aimg-model');
		var row = document.getElementById('aimg-endpoint-row');
		function sync() {
			var opt = prov.options[prov.selectedIndex];
			model.placeholder = opt.dataset.model ? 'Default: ' + opt.dataset.model : 'Model ID (required)';
			row.style.display = prov.value === 'custom' ? '' : 'none';
		}
		prov.addEventListener('change', sync);
		sync();

		var btn = document.getElementById('aimg-test');
		var out = document.getElementById('aimg-test-result');
		btn.addEventListener('click', function () {
			btn.disabled = true;
			out.style.color = '#646970';
			out.textContent = 'Testing…';
			request('aimg_test', {})
				.then(function (d) { out.style.color = '#00a32a'; out.textContent = d.message; })
				.catch(function (e) { out.style.color = '#d63638'; out.textContent = e.message; })
				.finally(function () { btn.disabled = false; });
		});
	}

	function bindCounter(input, out, max) {
		function update() {
			var n = input.value.length;
			out.textContent = n + ' / ' + max;
			out.style.color = n > max ? '#d63638' : (n === 0 ? '#646970' : '#00a32a');
		}
		input.addEventListener('input', update);
		update();
	}

	function hookQuickEdit(editor, rowPrefix) {
		var original = editor.edit;

		editor.edit = function (id) {
			var ret = original.apply(this, arguments);

			var objId = typeof id === 'object' ? parseInt(this.getId(id), 10) : parseInt(id, 10);
			var row = document.getElementById(rowPrefix + objId);
			var editRow = document.getElementById('edit-' + objId);
			if (!row || !editRow) return ret;

			var box = editRow.querySelector('.aimg-qe');
			if (!box) return ret;
			var data = row.querySelector('.aimg-data');
			var title = box.querySelector('.aimg-qe-title');
			var desc = box.querySelector('.aimg-qe-desc');
			var focus = box.querySelector('.aimg-qe-focus');
			var btns = Array.prototype.slice.call(box.querySelectorAll('.aimg-qe-gen'));
			var status = box.querySelector('.aimg-qe-status');

			title.value = data ? data.dataset.title : '';
			desc.value = data ? data.dataset.desc : '';
			focus.value = '';
			status.textContent = '';
			highlight(btns, title.value, desc.value);
			bindCounter(title, box.querySelector('.aimg-qe-count-title'), cfg.titleMax || 60);
			bindCounter(desc, box.querySelector('.aimg-qe-count-desc'), cfg.descMax || 155);

			btns.forEach(function (btn) { btn.onclick = function () {
				setBusy(btns, true);
				var mode = btn.dataset.mode;
				status.style.color = '#646970';
				status.textContent = mode === 'both' ? 'Generating title and description…' : 'Generating ' + mode + '…';
				request('aimg_generate', {
					post_id: objId,
					focus: focus.value,
					mode: mode,
					existing_title: title.value,
					existing_desc: desc.value
				})
					.then(function (d) {
						applyResult(mode, d, title, desc);
						status.style.color = '#00a32a';
						status.textContent = 'Done. Click Update to save.';
					})
					.catch(function (e) {
						status.style.color = '#d63638';
						status.textContent = e.message;
					})
					.finally(function () { setBusy(btns, false); });
			}; });
			return ret;
		};
	}

	function setupQuickEdit() {
		if (cfg.taxonomy && typeof window.inlineEditTax !== 'undefined') {
			hookQuickEdit(window.inlineEditTax, 'tag-');
		} else if (!cfg.taxonomy && typeof window.inlineEditPost !== 'undefined') {
			hookQuickEdit(window.inlineEditPost, 'post-');
		}
	}

	document.addEventListener('DOMContentLoaded', function () {
		setupCounters();
		setupMetaBox();
		setupSettings();
		setupQuickEdit();
	});
})();
