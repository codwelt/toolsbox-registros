/* global tbreg_builder, jQuery */
(function () {
	'use strict';
	const config = window.tbreg_builder || { labels: {} };
	const labels = config.labels;
	const clone = value => JSON.parse(JSON.stringify(value));
	const el = (tag, text, className) => {
		const node = document.createElement(tag);
		if (text !== undefined) node.textContent = text;
		if (className) node.className = className;
		return node;
	};
	const button = (text, callback, className = 'button') => {
		const node = el('button', text, className);
		node.type = 'button';
		node.addEventListener('click', callback);
		return node;
	};
	document.querySelectorAll('[data-tbreg-copy], [data-tbreg-copy-target]').forEach(node => {
		node.addEventListener('click', async () => {
			const status = document.getElementById('tbreg-copy-status') || document.getElementById('tbreg-builder-status');
			const input = node.dataset.tbregCopyTarget ? document.getElementById(node.dataset.tbregCopyTarget) : node.parentElement.querySelector('input');
			if (status) status.textContent = '';
			try {
				await navigator.clipboard.writeText(input ? input.value : node.dataset.tbregCopy);
				if (status) status.textContent = labels.copied;
			} catch (error) {
				if (input) { input.focus(); input.select(); }
				if (status) status.textContent = labels.copyManual;
			}
		});
	});
	const form = document.getElementById('tbreg-editor');
	if (!form) return;
	const slugInput = document.getElementById('tbreg-slug');
	const slugSummary = document.getElementById('tbreg-slug-summary');
	if (slugInput && slugSummary) slugInput.addEventListener('input', () => {
		slugSummary.textContent = slugInput.value || labels.slugAutomatic;
	});
	const list = document.getElementById('tbreg-fields');
	const hidden = document.getElementById('tbreg-fields-json');
	const used = new Set(config.used);
	let fields = clone(config.fields);
	let changed = false;
	let checksReady = false;
	let submitting = false;
	let serial = 0;
	const saveStatus = document.getElementById('tbreg-builder-status');
	const savedStatus = saveStatus.textContent;
	const saveButtons = [...form.querySelectorAll('[data-tbreg-save]')];
	const showSaveStatus = text => {
		if (saveStatus.textContent !== text) saveStatus.textContent = text;
		form.querySelectorAll('[data-tbreg-save-status]').forEach(node => { node.textContent = text; });
	};
	const publishDetails = form.querySelector('.tbreg-publish-details');
	if (publishDetails && window.matchMedia) {
		const desktop = window.matchMedia('(min-width: 1100px)');
		const adaptPanel = () => { publishDetails.open = desktop.matches; };
		adaptPanel(); desktop.addEventListener('change', adaptPanel);
	}
	const mobileSavebar = form.querySelector('.tbreg-mobile-savebar');
	if (mobileSavebar && window.IntersectionObserver) {
		const observer = new IntersectionObserver(entries => {
			mobileSavebar.hidden = entries[0].isIntersecting;
		}, { rootMargin: '-46px 0px 0px 0px', threshold: 0 });
		observer.observe(saveButtons[0]);
	}
	const updatePublishSummary = () => {
		const status = form.elements.namedItem('tbreg_status');
		const warning = document.getElementById('tbreg-email-warning');
		if (warning) warning.hidden = status.value !== 'published' || fields.some(field => !field.archived && field.role === 'email');
		const capacity = form.elements.namedItem('tbreg_settings[capacity]');
		const progress = document.getElementById('tbreg-capacity-progress');
		if (capacity && progress) {
			const limit = Number.isFinite(capacity.valueAsNumber) && capacity.valueAsNumber > 0 ? capacity.valueAsNumber : 0;
			document.getElementById('tbreg-capacity-summary').textContent = limit ? String(limit) : '∞';
			progress.hidden = !limit; progress.max = limit || 1; progress.value = Math.min(Number(progress.dataset.count), limit || 1);
		}
		for (const key of ['opens', 'closes']) {
			const input = form.elements.namedItem('tbreg_settings[' + key + '_at]');
			const output = document.getElementById('tbreg-' + key + '-summary');
			if (input && output) output.textContent = input.value ? input.value.replace('T', ' ').slice(0, 16) : labels.noDate;
		}
	};
	const savedRedirectUrl = form.elements.namedItem('tbreg_settings[redirect_url]')?.value || '';
	const updateSettingsUI = () => {
		const setting = name => form.elements.namedItem('tbreg_settings[' + name + ']');
		const mode = form.querySelector('[name="tbreg_after_submit"]:checked')?.value;
		const visible = {
			waitlist: Number(setting('capacity')?.value) > 0,
			pdf: setting('pdf_enabled')?.checked,
			pdf_receipt: form.elements.namedItem('tbreg_settings[pdf][template]')?.value !== 'enrollment',
			pdf_enrollment: form.elements.namedItem('tbreg_settings[pdf][template]')?.value === 'enrollment',
			pdf_compact: form.elements.namedItem('tbreg_settings[pdf][template]')?.value === 'enrollment' && form.elements.namedItem('tbreg_settings[pdf][page_format]')?.value === 'japanese',
			message: mode !== 'redirect',
			redirect: mode === 'redirect',
			notify_admin: form.elements.namedItem('tbreg_settings[notify_admin][enabled]')?.checked,
			confirm_attendee: form.elements.namedItem('tbreg_settings[confirm_attendee][enabled]')?.checked
		};
		form.querySelectorAll('[data-tbreg-dependent]').forEach(panel => { panel.hidden = !visible[panel.dataset.tbregDependent]; });
		const url = setting('redirect_url');
		if (url) { url.disabled = mode === 'message'; url.required = mode === 'redirect'; url.setAttribute('aria-describedby', 'tbreg-redirect-help'); }
		const redirectHelp = document.getElementById('tbreg-redirect-help');
		if (redirectHelp && url) {
			const destination = url.value.trim() || savedRedirectUrl;
			redirectHelp.hidden = mode !== 'message' || !destination;
			redirectHelp.textContent = destination ? labels.redirectRemoval.replace('%s', destination) : '';
			if (redirectHelp.hidden) url.removeAttribute('aria-describedby');
		}
		const capacity = setting('capacity');
		if (capacity) { capacity.setAttribute('aria-describedby', 'tbreg-capacity-help'); capacity.setAttribute('aria-controls', 'tbreg-waitlist-options'); }
		const warning = document.getElementById('tbreg-duplicate-email-warning');
		if (warning) warning.hidden = setting('prevent_duplicates').value !== 'email' || fields.some(field => !field.archived && field.role === 'email');
	};
	const newKey = () => {
		const bytes = new Uint8Array(8);
		window.crypto.getRandomValues(bytes);
		return 'f_' + Array.from(bytes, value => value.toString(16).padStart(2, '0')).join('');
	};
	// Vista previa: sanitize_title() en PHP genera el valor definitivo al guardar.
	const slug = text => text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim().replace(/[^a-z0-9\s_-]/g, '').replace(/[\s-]+/g, '-');
	const isChoice = field => ['select', 'radio', 'checkbox'].includes(field.type);
	const hasPlaceholder = type => ['text', 'tel', 'document', 'textarea', 'email', 'url', 'number'].includes(type);
	const hasLength = type => ['text', 'tel', 'document', 'textarea', 'email', 'url'].includes(type);
	const hasPattern = type => ['text', 'tel', 'document'].includes(type);
	const rolesFor = type => type === 'email' ? ['email'] : type === 'document' ? ['document'] : type === 'text' ? ['name', 'document'] : type === 'textarea' ? ['name'] : [];
	const pdfDefaults = { hidden: false, width: 'inherit', help: false, label_bold: 'inherit', columns: 0, column_order: 'rows', striped: 'inherit', other_line: false, hide_title: false };
	const normalize = field => {
		field.validation = field.validation || {};
		if (!hasPlaceholder(field.type)) field.placeholder = '';
		if (!rolesFor(field.type).includes(field.role)) field.role = null;
		if (['heading', 'hidden'].includes(field.type)) field.required = false;
		if (field.type === 'photo') field.default = '';
		if (field.type === 'consent') { field.required = true; field.default = ''; }
		if (field.type === 'heading') { field.default = ''; field.width = 'full'; }
		if (field.type !== 'hidden') field.query_param = '';
		for (const name of ['min', 'max', 'minlength', 'maxlength', 'pattern']) {
			const allowed = name.includes('length') ? hasLength(field.type) : name === 'pattern' ? hasPattern(field.type) : ['number', 'date', 'time'].includes(field.type);
			if (!allowed) field.validation[name] = null;
		}
		if (field.pdf && typeof field.pdf === 'object' && !Array.isArray(field.pdf)) field.pdf = { ...pdfDefaults, ...field.pdf };
	};
	const sync = (dirty = true) => {
		fields.forEach(normalize);
		hidden.value = JSON.stringify(fields);
		if (dirty) {
			changed = true;
			showSaveStatus(labels.changed);
		}
		updatePublishSummary();
		updateSettingsUI();
		refreshSummaries();
		refreshStyleUI();
		refreshHeaderChoices();
		refreshTitleSample();
		if (checksReady) runChecks();
	};
	// Estilos del PDF: un color opcional desactivado hereda; los preajustes rellenan todos los controles.
	form.querySelectorAll('[data-tbreg-color-toggle]').forEach(toggle => {
		toggle.addEventListener('change', () => { toggle.closest('.tbreg-style-color').querySelector('input[type="color"]').disabled = !toggle.checked; });
	});
	const styleInput = key => form.elements.namedItem('tbreg_settings[pdf][style][' + key + ']');
	const styleValue = key => {
		const input = styleInput(key);
		if (!input) return undefined;
		if (input.type === 'checkbox') return input.checked;
		return input.disabled ? '' : input.value;
	};
	const sameStyle = (current, wanted) => typeof wanted === 'boolean' ? current === wanted : typeof wanted === 'number' ? current !== '' && Number(current) === wanted : String(current ?? '').toLowerCase() === String(wanted).toLowerCase();
	const matchesStyle = values => Object.entries(values).every(([key, value]) => styleInput(key) === null || sameStyle(styleValue(key), value));
	const applyStyle = values => {
		Object.entries(values).forEach(([key, value]) => {
			const input = styleInput(key);
			if (!input) return;
			if (input.type === 'checkbox') { input.checked = value === true; return; }
			const toggle = input.closest('.tbreg-style-color')?.querySelector('[data-tbreg-color-toggle]');
			if (toggle) { toggle.checked = value !== ''; input.disabled = value === ''; if (value !== '') input.value = value; return; }
			input.value = String(value);
		});
		sync();
	};
	form.querySelectorAll('[data-tbreg-style-preset]').forEach(button => button.addEventListener('click', () => applyStyle(JSON.parse(button.dataset.tbregStylePreset))));
	form.querySelectorAll('[data-tbreg-quick-values]').forEach(button => button.addEventListener('click', () => applyStyle(JSON.parse(button.dataset.tbregQuickValues))));
	form.querySelectorAll('[data-tbreg-quick-color]').forEach(input => input.addEventListener('input', () => {
		applyStyle(Object.fromEntries(JSON.parse(input.dataset.tbregQuickColor).map(key => [key, input.value])));
	}));
	// Vista previa: traduce los estilos del PDF (en puntos) a variables CSS de la maqueta.
	const pdfColor = name => form.elements.namedItem('tbreg_settings[pdf][' + name + ']')?.value || '#123b5c';
	const paintMock = (mock, read) => {
		const pt = Number(mock.classList.contains('tbreg-mock-mini') ? 0.75 : 1.3);
		const size = key => (Number(read(key)) || 0) * pt + 'px';
		const accent = pdfColor('accent_color'); const primary = pdfColor('primary_color');
		const color = (key, fallback) => read(key) || fallback;
		const mark = color('checkbox_mark_color', primary);
		const vars = {
			'--title-bg': color('section_title_background', accent), '--title-color': color('section_title_color', '#ffffff'), '--title-size': size('section_title_size'), '--title-radius': size('section_title_radius'),
			'--border-color': color('card_border_color', accent), '--border-w': Number(read('card_border_width')) > 0 ? Math.max(1, Number(read('card_border_width')) * pt) + 'px' : '0px', '--radius': size('card_radius'), '--card-bg': color('card_background', 'transparent'),
			'--pad-x': size('card_padding_x'), '--pad-y': size('card_padding_y'), '--gap': size('card_gap'),
			'--group-bg': color('group_title_background', accent), '--group-color': color('group_title_color', '#ffffff'), '--group-radius': size('group_title_radius'), '--group-gap': size('group_title_gap'), '--group-spacing': size('group_spacing'),
			'--label-color': color('label_color', '#1a1a1a'), '--label-size': size('label_size'), '--value-color': color('value_color', '#1a1a1a'),
			'--line-color': color('input_line_color', '#6b6b6b'), '--line-w': Math.max(1, Number(read('input_line_width')) * pt) + 'px', '--input-bg': color('input_background', 'transparent'), '--input-radius': size('input_radius'),
			'--check-size': size('checkbox_size'), '--check-border': color('checkbox_border_color', '#1a1a1a'), '--check-bw': Math.max(1, Number(read('checkbox_border_width')) * pt) + 'px', '--check-radius': size('checkbox_radius'), '--check-bg': color('checkbox_background', 'transparent'), '--mark': mark,
			'--radio-border': color('radio_border_color', color('checkbox_border_color', '#1a1a1a')), '--radio-mark': color('radio_mark_color', mark),
			'--option-color': color('option_text_color', '#1a1a1a'), '--option-size': size('option_size'), '--row-h': size('option_row_height'), '--stripe': color('stripe_color', '#ececec'), '--text-color': color('text_color', '#1a1a1a')
		};
		Object.entries(vars).forEach(([name, value]) => mock.style.setProperty(name, value));
		const titleAlign = form.querySelector('[name="tbreg_settings[pdf][title_alignment]"]:checked')?.value || 'left';
		Object.assign(mock.dataset, {
			header: read('section_header'), input: read('input_label_position') === 'inline' ? 'inline' : read('input_style'), check: read('checkbox_position'), radio: read('radio_shape'), striped: String(read('options_striped') === true),
			groupWidth: read('group_title_width'), groupAlign: read('group_title_alignment') === 'inherit' ? titleAlign : read('group_title_alignment'), titleAlign,
			titleUpper: String(read('section_title_uppercase') === true), labelUpper: String(read('label_uppercase') === true), labelBold: String(read('label_bold') === true)
		});
	};
	const pageDiagram = form.querySelector('[data-tbreg-page]');
	const refreshPage = () => {
		form.querySelectorAll('[data-tbreg-range-output]').forEach(output => {
			const points = Number(document.getElementById(output.getAttribute('for'))?.value || 0);
			output.textContent = points + ' pt · ' + (points / 72 * 2.54).toFixed(1).replace('.', ',') + ' cm';
		});
		if (!pageDiagram) return;
		const sheet = pageDiagram.querySelector('.tbreg-page-sheet'); const scale = 1 / 3;
		const number = name => Number(form.elements.namedItem('tbreg_settings[pdf][' + name + ']')?.value || 0);
		const pageSize = form.elements.namedItem('tbreg_settings[pdf][page_size]')?.value || 'letter';
		const heights = { letter: 792, legal: 1008, oficio: 936, a4: 841.89 };
		const pageHeight = pageSize === 'custom' ? number('page_height') : (heights[pageSize] || 792);
		const pageWidth = pageSize === 'a4' ? 595.28 : 612;
		sheet.style.width = pageWidth * scale + 'px'; sheet.style.height = pageHeight * scale + 'px';
		const background = form.elements.namedItem('tbreg_settings[pdf][page_background]')?.value || 'none';
		const image = pageDiagram.querySelector('img'); const custom = form.querySelector('.tbreg-pdf-background img');
		const source = background === 'codwelt' ? pageDiagram.dataset.codwelt : background === 'custom' && custom && !custom.hidden ? custom.getAttribute('src') : '';
		if (source) { if (image.getAttribute('src') !== source) image.src = source; image.hidden = false; } else { image.hidden = true; image.removeAttribute('src'); }
		const align = name => form.querySelector('[name="tbreg_settings[pdf][' + name + ']"]:checked')?.value || 'left';
		sheet.style.setProperty('--band', background === 'none' ? pdfColor('primary_color') : 'transparent');
		sheet.style.setProperty('--top', number('top_margin') * scale + 'px');
		sheet.style.setProperty('--bottom', number('bottom_margin') * scale + 'px');
		sheet.style.setProperty('--row', Math.max(2, number('field_padding') * scale) + 'px');
		sheet.dataset.textAlign = align('text_alignment'); sheet.dataset.titleAlign = align('title_alignment');
	};
	const blockOrder = form.querySelector('[data-tbreg-pdf-order]');
	if (blockOrder) {
		let dragged = null;
		blockOrder.querySelectorAll('li').forEach(item => {
			item.addEventListener('dragstart', () => { dragged = item; item.classList.add('is-dragged'); });
			item.addEventListener('dragend', () => { dragged = null; item.classList.remove('is-dragged'); });
			item.addEventListener('dragover', event => { event.preventDefault(); if (dragged && dragged !== item) item.parentNode.insertBefore(dragged, item); });
			item.addEventListener('keydown', event => {
				if (!['ArrowUp', 'ArrowDown'].includes(event.key)) return;
				event.preventDefault(); const sibling = event.key === 'ArrowUp' ? item.previousElementSibling : item.nextElementSibling;
				if (!sibling) return;
				if (event.key === 'ArrowUp') item.parentNode.insertBefore(item, sibling); else item.parentNode.insertBefore(sibling, item);
				item.focus();
			});
		});
	}
	const refreshStyleUI = () => {
		form.querySelectorAll('[data-tbreg-quick]').forEach(group => {
			let found = false;
			group.querySelectorAll('[data-tbreg-quick-values]').forEach(button => {
				const on = !found && matchesStyle(JSON.parse(button.dataset.tbregQuickValues)); found = found || on;
				button.setAttribute('aria-pressed', String(on));
			});
			group.closest('.tbreg-quick-row').classList.toggle('is-custom', !found);
		});
		form.querySelectorAll('[data-tbreg-quick-color]').forEach(input => {
			if (document.activeElement === input) return;
			const value = JSON.parse(input.dataset.tbregQuickColor).map(styleValue).find(item => item);
			if (/^#[0-9a-f]{6}$/i.test(value || '')) input.value = value;
		});
		form.querySelectorAll('[data-tbreg-style-preset]').forEach(button => {
			const preset = JSON.parse(button.dataset.tbregStylePreset);
			button.setAttribute('aria-pressed', String(matchesStyle(preset)));
			const mock = button.querySelector('[data-tbreg-mock]');
			if (mock) paintMock(mock, key => preset[key]);
		});
		form.querySelectorAll('.tbreg-style-preview [data-tbreg-mock]').forEach(mock => paintMock(mock, styleValue));
		refreshPage();
	};
	const logo = form.querySelector('.tbreg-pdf-logo');
	if (logo) {
		const input = logo.querySelector('input'); const preview = logo.querySelector('img'); const remove = logo.querySelector('[data-tbreg-logo="remove"]');
		const setLogo = (id, url) => { input.value = String(id); preview.src = url || ''; preview.hidden = !url; remove.hidden = !url; input.dispatchEvent(new Event('change', { bubbles: true })); };
		let frame = null;
		logo.querySelector('[data-tbreg-logo="choose"]').addEventListener('click', () => {
			if (!window.wp || !window.wp.media) return;
			frame = frame || window.wp.media({ title: labels.logoTitle, button: { text: labels.logoButton }, library: { type: ['image/jpeg', 'image/png', 'image/webp'] }, multiple: false });
			frame.off('select').on('select', () => { const image = frame.state().get('selection').first().toJSON(); setLogo(image.id, image.sizes?.thumbnail?.url || image.url); });
			frame.open();
		});
		remove.addEventListener('click', () => setLogo(0, ''));
	}
	const background = form.querySelector('.tbreg-pdf-background');
	if (background) {
		const input = background.querySelector('input'); const preview = background.querySelector('img'); const remove = background.querySelector('[data-tbreg-background="remove"]');
		const setBackground = (id, url) => { input.value = String(id); preview.src = url || ''; preview.hidden = !url; remove.hidden = !url; input.dispatchEvent(new Event('change', { bubbles: true })); };
		let frame = null;
		background.querySelector('[data-tbreg-background="choose"]').addEventListener('click', () => {
			if (!window.wp || !window.wp.media) return;
			frame = frame || window.wp.media({ title: labels.backgroundTitle, button: { text: labels.backgroundButton }, library: { type: ['image/jpeg', 'image/png', 'image/webp'] }, multiple: false });
			frame.off('select').on('select', () => { const image = frame.state().get('selection').first().toJSON(); const select = form.elements['tbreg_settings[pdf][page_background]']; if (select) select.value = 'custom'; setBackground(image.id, image.sizes?.medium?.url || image.url); });
			frame.open();
		});
		remove.addEventListener('click', () => setBackground(0, ''));
	}
	// Fuentes .ttf de la biblioteca de medios (título y encabezado) con vista previa en la fuente real.
	const fontFamilies = { title: '', header: '', fallback: '' };
	const loadFont = (key, url) => {
		fontFamilies[key] = '';
		if (!url || !window.FontFace || !document.fonts) { refreshTitleSample(); return; }
		const family = 'tbreg-' + key + '-' + Math.random().toString(36).slice(2);
		new window.FontFace(family, 'url("' + url.replace(/"/g, '%22') + '")').load().then(face => { document.fonts.add(face); fontFamilies[key] = family; refreshTitleSample(); }).catch(() => refreshTitleSample());
	};
	const familyFor = key => {
		const chain = [fontFamilies[key], key === 'header' || key === 'subtitle' ? fontFamilies.title : '', fontFamilies.fallback].filter(Boolean).map(name => '"' + name + '"');
		return chain.concat(['"DejaVu Sans"', 'Verdana', 'sans-serif']).join(', ');
	};
	const pdfSetting = name => form.elements.namedItem('tbreg_settings[pdf][' + name + ']');
	const headerField = form.querySelector('[data-tbreg-header-field]');
	const headerTry = form.querySelector('[data-tbreg-header-try]');
	const choiceFields = () => fields.filter(field => !field.archived && ['radio', 'select', 'checkbox'].includes(field.type));
	const headerMapped = (label, value) => {
		for (const line of (pdfSetting('header_map')?.value || '').split(/\r?\n/)) {
			const at = line.indexOf('='); if (at < 0) continue;
			const from = line.slice(0, at).trim().toLocaleLowerCase(); const to = line.slice(at + 1).trim();
			if (from && to && (from === label.trim().toLocaleLowerCase() || from === String(value).trim().toLocaleLowerCase())) return to;
		}
		return label;
	};
	const refreshHeaderChoices = () => {
		if (!headerField) return;
		const current = headerField.value;
		const available = choiceFields();
		[...headerField.options].forEach(option => { if (option.value) option.remove(); });
		available.forEach(field => headerField.add(new Option(field.label || field.key, field.key)));
		if (current && !available.some(field => field.key === current)) headerField.add(new Option(labels.headerMissing, current));
		headerField.value = current;
		const field = available.find(item => item.key === current);
		const tried = headerTry.value;
		headerTry.replaceChildren(...(field?.options || []).map(option => new Option(option.label, option.value)));
		if ([...headerTry.options].some(option => option.value === tried)) headerTry.value = tried;
		form.querySelector('[data-tbreg-header-options]').hidden = !current;
	};
	const refreshHeaderPreview = () => {
		const preview = form.querySelector('[data-tbreg-header-preview]');
		if (!preview || form.querySelector('[data-tbreg-header-options]').hidden) return;
		const sample = preview.querySelector('[data-tbreg-font-sample="header"]');
		const field = choiceFields().find(item => item.key === headerField.value);
		const option = (field?.options || []).find(item => String(item.value) === headerTry.value) || field?.options?.[0];
		const text = option ? headerMapped(option.label, option.value) : '';
		const scale = preview.clientWidth / 612 || 0.5;
		const size = (Number(pdfSetting('header_size')?.value) || 24); const top = Number(pdfSetting('header_top')?.value || 0); const margin = Number(pdfSetting('header_margin')?.value || 0);
		const align = form.querySelector('[name="tbreg_settings[pdf][header_alignment]"]:checked')?.value || 'left';
		sample.textContent = pdfSetting('header_uppercase')?.checked ? text.toLocaleUpperCase() : text;
		Object.assign(sample.style, { fontFamily: familyFor('header'), fontWeight: pdfSetting('header_bold')?.checked ? '700' : '400', fontSize: size * scale + 'px', color: pdfSetting('header_color')?.value || '#ffffff', top: (top - size * 0.8) * scale + 'px', left: align === 'left' ? margin * scale + 'px' : 'auto', right: align === 'right' ? margin * scale + 'px' : 'auto', width: align === 'center' ? '100%' : 'auto', textAlign: align });
		const background = pdfSetting('page_background')?.value || 'none'; const custom = form.querySelector('.tbreg-pdf-background img');
		const image = preview.querySelector('img');
		const source = background === 'codwelt' ? pageDiagram?.dataset.codwelt : background === 'custom' && custom && !custom.hidden ? custom.getAttribute('src') : '';
		image.hidden = !source; if (source && image.getAttribute('src') !== source) image.src = source;
		preview.style.setProperty('--band', background === 'none' ? pdfColor('primary_color') : 'transparent');
		preview.style.height = Math.max(70, (Math.max(top, 48) + size * 0.6 + 30) * scale) + 'px';
	};
	const refreshTitleSample = () => {
		refreshHeaderPreview();
		const titleSample = form.querySelector('[data-tbreg-title-sample]');
		if (!titleSample) return;
		const sections = pdfSetting('page_format')?.value === 'japanese';
		const text = pdfSetting('title')?.value.trim() || (sections ? labels.titleDefault : labels.siteName);
		const size = Number(pdfSetting('title_size')?.value) || (sections ? 14 : 16); const color = pdfSetting('title_color');
		titleSample.textContent = pdfSetting('title_uppercase')?.checked ? text.toLocaleUpperCase() : text;
		titleSample.style.fontFamily = familyFor('title');
		titleSample.style.fontWeight = pdfSetting('title_bold')?.checked ? '700' : '400';
		titleSample.style.fontSize = Math.min(48, size * 1.5) + 'px';
		titleSample.style.color = color && !color.disabled ? color.value : pdfColor('primary_color');
	};
	form.querySelectorAll('.tbreg-pdf-font').forEach(control => {
		const key = control.dataset.tbregFontFor;
		const input = control.querySelector('input'); const name = control.querySelector('[data-tbreg-font-name]'); const remove = control.querySelector('[data-tbreg-font="remove"]');
		const setFont = (id, filename, url) => { input.value = String(id); name.textContent = filename || (key === 'header' || key === 'subtitle' ? labels.fontSameAsTitle : labels.fontDefault); remove.hidden = !id; loadFont(key, url); input.dispatchEvent(new Event('change', { bubbles: true })); };
		let frame = null;
		control.querySelector('[data-tbreg-font="choose"]').addEventListener('click', () => {
			if (!window.wp || !window.wp.media) return;
			frame = frame || window.wp.media({ title: labels.fontTitle, button: { text: labels.fontButton }, library: { type: 'font' }, multiple: false });
			frame.off('select').on('select', () => { const file = frame.state().get('selection').first().toJSON(); setFont(file.id, file.filename || file.title, file.url); });
			frame.open();
		});
		remove.addEventListener('click', () => setFont(0, '', ''));
		loadFont(key, control.dataset.url);
	});
	// El PDF de ejemplo imprime en el encabezado la opción elegida en «Probar con».
	const sampleLink = form.querySelector('.tbreg-pdf-sample') || document.querySelector('.tbreg-pdf-sample');
	const refreshSampleLink = () => {
		if (!sampleLink || !headerTry) return;
		const url = new URL(sampleLink.href, window.location.href);
		if (headerTry.value) url.searchParams.set('header_option', headerTry.value); else url.searchParams.delete('header_option');
		sampleLink.href = url.toString();
	};
	headerTry?.addEventListener('change', () => { refreshHeaderPreview(); refreshSampleLink(); });
	sampleLink?.addEventListener('click', refreshSampleLink);
	form.querySelector('[data-tbreg-header-fill]')?.addEventListener('click', () => {
		const map = pdfSetting('header_map'); const field = choiceFields().find(item => item.key === headerField.value);
		if (!map || !field) return;
		const lines = map.value.split(/\r?\n/).filter(line => line.trim());
		const known = lines.map(line => line.split('=')[0].trim().toLocaleLowerCase());
		field.options.filter(option => !known.includes(String(option.label).trim().toLocaleLowerCase())).forEach(option => lines.push(option.label + ' = ' + option.label));
		map.value = lines.join('\n'); map.dispatchEvent(new Event('input', { bubbles: true })); map.focus();
	});
	// Las tarjetas de tipo de PDF fijan la plantilla y el formato de página que se guardan.
	const pdfKinds = { receipt: ['receipt', 'letter'], classic: ['enrollment', 'letter'], sections: ['enrollment', 'japanese'] };
	form.querySelectorAll('[name="tbreg_pdf_kind"]').forEach(radio => radio.addEventListener('change', () => {
		const pair = pdfKinds[radio.value]; if (!pair || !radio.checked) return;
		form.elements.namedItem('tbreg_settings[pdf][template]').value = pair[0];
		form.elements.namedItem('tbreg_settings[pdf][page_format]').value = pair[1];
	}));
	const changedControl = event => { if (!event.target.closest('[data-tbreg-ui]')) sync(); };
	form.addEventListener('input', changedControl);
	form.addEventListener('change', changedControl);
	window.addEventListener('beforeunload', event => {
		if (changed) { event.preventDefault(); event.returnValue = ''; }
	});
	window.addEventListener('pageshow', event => {
		if (!event.persisted) return;
		submitting = false; changed = true; showSaveStatus(labels.changed);
		saveButtons.forEach(button => { button.disabled = false; });
	});
	const activateTab = name => {
		form.querySelectorAll('.tbreg-tabs [role="tab"]').forEach(tab => {
			const active = tab.dataset.tab === name;
			tab.setAttribute('aria-selected', String(active));
			tab.tabIndex = active ? 0 : -1;
			document.getElementById(tab.getAttribute('aria-controls')).hidden = !active;
		});
	};
	const tabs = Array.from(form.querySelectorAll('.tbreg-tabs [role="tab"]'));
	form.querySelectorAll('[data-tbreg-settings-link]').forEach(link => link.addEventListener('click', event => {
		event.preventDefault(); activateTab('settings'); document.getElementById('tbreg-opens-at').focus();
	}));
	document.addEventListener('keydown', event => {
		if (!(event.ctrlKey || event.metaKey) || event.altKey || event.key.toLowerCase() !== 's') return;
		event.preventDefault();
		if (event.repeat || submitting) return;
		if (form.requestSubmit) form.requestSubmit(saveButtons[0]); else saveButtons[0].click();
	});
	// La validación nativa debe mostrar también los controles de pestañas ocultas.
	form.addEventListener('invalid', event => {
		const panel = event.target.closest('[role="tabpanel"]');
		if (panel) {
			activateTab('fields');
			const card = event.target.closest('.tbreg-field-details');
			if (card) { card.open = true; card.querySelector('[aria-controls="' + panel.id + '"]')?.click(); }
			else activateTab(panel.id.replace('tbreg-panel-', ''));
		}
	}, true);
	tabs.forEach((tab, index) => {
		tab.addEventListener('click', () => activateTab(tab.dataset.tab));
		tab.addEventListener('keydown', event => {
			if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
			event.preventDefault();
			const target = event.key === 'Home' ? 0 : event.key === 'End' ? tabs.length - 1 : (index + (event.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length;
			activateTab(tabs[target].dataset.tab);
			tabs[target].focus();
		});
	});
	const mergePicker = document.getElementById('tbreg-merge-picker');
	const mergeHome = mergePicker.parentElement;
	const mergeSearch = document.getElementById('tbreg-merge-search');
	const mergeChoices = document.getElementById('tbreg-merge-choices');
	const mergeStatus = document.getElementById('tbreg-merge-status');
	let mergeTrigger = null;
	let mergeTarget = null;
	let mergeRange = [0, 0];
	const closeMergePicker = (restoreFocus = true) => {
		mergePicker.hidden = true; if (mergePicker.parentElement !== mergeHome) mergeHome.append(mergePicker);
		if (mergeTrigger) { mergeTrigger.setAttribute('aria-expanded', 'false'); if (restoreFocus) mergeTrigger.focus(); }
	};
	const visibleMergeChoices = () => [...mergeChoices.querySelectorAll('button')].filter(node => !node.hidden);
	const filterMergeChoices = () => {
		const simplify = text => text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLocaleLowerCase();
		const query = simplify(mergeSearch.value.trim());
		mergeChoices.querySelectorAll('button').forEach(node => { node.hidden = !simplify(node.textContent).includes(query); });
		mergeChoices.querySelectorAll('section').forEach(group => { group.hidden = ![...group.querySelectorAll('button')].some(node => !node.hidden); });
		document.getElementById('tbreg-merge-empty').hidden = visibleMergeChoices().length > 0;
	};
	const openMergePicker = trigger => {
		if (mergeTrigger === trigger && !mergePicker.hidden) { closeMergePicker(); return; }
		closeMergePicker(false); mergeTrigger = trigger; mergeTarget = document.getElementById(trigger.dataset.tbregMergeTarget);
		mergeRange = [mergeTarget.selectionStart ?? mergeTarget.value.length, mergeTarget.selectionEnd ?? mergeTarget.value.length];
		mergeChoices.replaceChildren();
		const groups = [
			[labels.mergeGeneral, [[labels.mergeEvent, '{event_name}'], [labels.mergeEntry, '{entry_id}'], [labels.mergeAll, '{all_fields}']]],
			[labels.mergeFields, fields.filter(field => !field.archived && !['heading', 'photo'].includes(field.type)).map(field => [field.label, '{field:' + field.key + '}'])]
		];
		groups.forEach(([heading, choices]) => {
			if (!choices.length) return;
			const group = el('section'); group.append(el('h4', heading));
			choices.forEach(([text, token]) => group.append(button(text, () => {
				mergeTarget.setRangeText(token, ...mergeRange, 'end');
				closeMergePicker(false); mergeTarget.focus(); mergeTarget.dispatchEvent(new Event('input', { bubbles: true }));
				mergeStatus.textContent = labels.mergeInserted.replace('%s', text);
			}, 'button tbreg-merge-choice')));
			mergeChoices.append(group);
		});
		trigger.closest('.tbreg-merge-control').append(mergePicker); mergePicker.hidden = false;
		trigger.setAttribute('aria-expanded', 'true'); mergeSearch.value = ''; filterMergeChoices(); mergeSearch.focus();
	};
	form.querySelectorAll('[data-tbreg-merge-target]').forEach(trigger => {
		trigger.hidden = false;
		trigger.addEventListener('click', () => openMergePicker(trigger));
		trigger.addEventListener('keydown', event => { if (event.key === 'ArrowDown') { event.preventDefault(); openMergePicker(trigger); visibleMergeChoices()[0]?.focus(); } });
	});
	mergeSearch.addEventListener('input', filterMergeChoices);
	document.getElementById('tbreg-merge-close').addEventListener('click', () => closeMergePicker());
	mergePicker.addEventListener('keydown', event => {
		if (event.key === 'Escape') { event.preventDefault(); closeMergePicker(); return; }
		const choices = visibleMergeChoices(); const index = choices.indexOf(document.activeElement);
		if (event.key === 'Enter' && event.target === mergeSearch) { event.preventDefault(); choices[0]?.click(); return; }
		if (!['ArrowUp', 'ArrowDown', 'Home', 'End'].includes(event.key) || (index < 0 && !['ArrowUp', 'ArrowDown'].includes(event.key))) return;
		event.preventDefault(); if (!choices.length) return;
		const next = event.key === 'Home' ? 0 : event.key === 'End' ? choices.length - 1 : index < 0 ? (event.key === 'ArrowUp' ? choices.length - 1 : 0) : (index + (event.key === 'ArrowUp' ? -1 : 1) + choices.length) % choices.length;
		choices[next].focus();
	});
	mergePicker.addEventListener('focusout', event => { if (!mergePicker.hidden && !mergePicker.contains(event.relatedTarget) && event.relatedTarget !== mergeTrigger) closeMergePicker(false); });
	document.addEventListener('click', event => { if (!mergePicker.hidden && !mergePicker.contains(event.target) && !mergeTrigger.contains(event.target)) closeMergePicker(false); });
	const control = (parent, title, value, update, choices, type = 'text') => {
		const wrapper = el('label', undefined, 'tbreg-control');
		wrapper.append(el('span', title));
		const input = el(choices ? 'select' : type === 'textarea' ? 'textarea' : 'input');
		if (choices) Object.entries(choices).forEach(([key, label]) => {
			const option = el('option', label); option.value = key; input.append(option);
		});
		else if (type !== 'textarea') input.type = type;
		input.value = value === null || value === undefined ? '' : value;
		input.addEventListener(choices ? 'change' : 'input', () => { update(input.value); sync(); });
		wrapper.append(input); parent.append(wrapper);
		return input;
	};
	const move = (collection, item, step) => {
		const index = collection.indexOf(item);
		const target = index + step;
		if (target >= 0 && target < collection.length) {
			collection.splice(index, 1); collection.splice(target, 0, item); sync();
		}
	};
	const pendingRelated = new Set();
	const refreshRelatedOptions = field => {
		if (pendingRelated.has(field.key)) return;
		pendingRelated.add(field.key);
		queueMicrotask(() => {
			pendingRelated.delete(field.key);
			fields.filter(child => child.key !== field.key && !child.archived && child.options.some(option => Object.hasOwnProperty.call(option.when || {}, field.key))).forEach(child => {
				const host = document.getElementById('tbreg-section-' + child.key + '-options-panel'); if (!host) return;
				if (window.jQuery && jQuery.fn.sortable) jQuery(host).find('.tbreg-options.ui-sortable').sortable('destroy');
				host.replaceChildren(); renderOptions(host, child); const defaults = el('div', undefined, 'tbreg-default'); defaults.dataset.defaultKey = child.key; host.append(defaults); renderDefault(defaults, child);
			});
		});
	};
	const refreshDefault = field => {
		const host = form.querySelector('[data-default-key="' + field.key + '"]');
		if (host) { host.replaceChildren(); renderDefault(host, field); }
	};
	const remapDefault = (field, oldValue, value) => {
		if (!oldValue) return;
		fields.forEach(child=>(child.options||[]).forEach(option=>{if(option.when && option.when[field.key]) option.when[field.key]=option.when[field.key].map(item=>item===oldValue?value:item);}));
		if (Array.isArray(field.default)) field.default = field.default.map(item => item === oldValue ? value : item);
		else if (field.default === oldValue) field.default = value;
	};
	const renderDefault = (parent, field) => {
		if (field.type === 'checkbox') {
			const group = el('fieldset'); group.append(el('legend', labels.default)); parent.append(group);
			field.options.forEach(option => {
				const label = el('label', undefined, 'tbreg-checkbox'); const input = el('input'); input.type = 'checkbox'; input.value = option.value;
				input.checked = Array.isArray(field.default) && field.default.includes(option.value);
				input.addEventListener('change', () => { field.default = Array.from(group.querySelectorAll('input:checked'), node => node.value); sync(); });
				label.append(input, document.createTextNode(option.label)); group.append(label);
			});
		} else if (isChoice(field)) {
			const choices = { '': labels.none }; field.options.forEach(option => { if (option.value) choices[option.value] = option.label; });
			control(parent, labels.default, field.default, value => { field.default = value; }, choices);
		} else {
			const type = ['number', 'date', 'time'].includes(field.type) ? field.type : 'text';
			const input = control(parent, labels.default, field.default, value => { field.default = value; }, null, type);
			if (type === 'number') input.step = 'any';
		}
	};
	// UI state never becomes part of the saved field schema.
	const sections = new Map();
	const optionViews = new Map();
	const parentViews = new Map();
	const parentsFor = field => fields.filter(parent => !parent.archived && parent.key !== field.key && ['select', 'radio'].includes(parent.type));
	const primaryParent = field => {
		if (parentViews.has(field.key)) return parentViews.get(field.key);
		const keys = field.options.flatMap(option => Object.keys(option.when || {}));
		const key = keys[0] || ''; parentViews.set(field.key, key); return key;
	};
	const setRule = (option, key, values) => {
		if (values === null) {
			if (option.when) { delete option.when[key]; if (!Object.keys(option.when).length) delete option.when; }
		} else {
			if (!option.when || Array.isArray(option.when)) option.when = {};
			option.when[key] = values;
		}
		sync();
	};
	const ruleSummary = option => Object.entries(option.when || {}).map(([key, values]) => {
		const parent = fields.find(item => item.key === key);
		return (parent ? parent.label : key) + ' = ' + values.map(value => parent?.options.find(choice => choice.value === value)?.label || value).join(labels.or);
	}).join(labels.and) || labels.always;
	const renderRuleChoices = (host, field, option, key, changedRule) => {
		const parent = fields.find(item => item.key === key);
		if (!parent) return;
		const group = el('fieldset', undefined, 'tbreg-rule-chips tbreg-option-conditions');
		const legend = el('legend', parent.label); legend.className = 'screen-reader-text'; group.append(legend);
		const unrestricted = !Object.hasOwnProperty.call(option.when || {}, key);
		const always = button(labels.always, () => { setRule(option, key, unrestricted ? [] : null); changedRule(null); }, 'tbreg-always-switch');
		always.setAttribute('role', 'switch'); always.setAttribute('aria-checked', String(unrestricted));
		const choices = el('span', undefined, 'tbreg-rule-values'); choices.id = 'tbreg-rule-values-' + (++serial); always.setAttribute('aria-controls', choices.id);
		always.title = labels.alwaysHelp; always.disabled = unrestricted && Object.keys(option.when || {}).length >= 8; group.append(always, choices);
		parent.options.forEach(choice => {
			const label = el('label', undefined, 'tbreg-rule-chip');
			const check = el('input'); check.type = 'checkbox'; check.value = choice.value;
			check.checked = !unrestricted && option.when[key].includes(choice.value);
			check.disabled = unrestricted;
			check.addEventListener('change', () => {
				const selected = [...group.querySelectorAll('input:checked')].map(input => input.value);
				setRule(option, key, selected); changedRule(choice.value);
			});
			label.append(check, document.createTextNode(choice.label)); choices.append(label);
		});
		group.classList.toggle('tbreg-rule-invalid', !unrestricted && !option.when[key].length);
		host.append(group);
	};
	const renderConditions = (host, field, option, primary) => {
		const advanced = el('details', undefined, 'tbreg-extra-conditions');
		const summary = el('summary', ruleSummary(option)); advanced.append(summary);
		const refresh = () => { summary.textContent = ruleSummary(option); };
		Object.entries(option.when || {}).filter(([key]) => key !== primary).forEach(([key]) => {
			const line = el('div', undefined, 'tbreg-condition'); advanced.append(line);
			const candidates = parentsFor(field).filter(parent => parent.key === key || !Object.hasOwnProperty.call(option.when || {}, parent.key));
			const choices = Object.fromEntries(candidates.map(parent => [parent.key, parent.label]));
			if (!choices[key]) choices[key] = key;
			control(line, labels.condition, key, next => {
				if (next === key) return;
				setRule(option, key, null);
				const parent = fields.find(item => item.key === next);
				setRule(option, next, parent.options.length ? [parent.options[0].value] : []); render(field.key);
			}, choices);
			const ruleHost = el('div'); line.append(ruleHost);
			const refreshChoices = value => { ruleHost.replaceChildren(); renderRuleChoices(ruleHost, field, option, key, refreshChoices); refresh(); ([...ruleHost.querySelectorAll('input')].find(input => input.value === value) || ruleHost.querySelector('button')).focus(); };
			renderRuleChoices(ruleHost, field, option, key, refreshChoices);
			line.append(button(labels.remove, () => { setRule(option, key, null); render(field.key); }));
		});
		const add = button(labels.otherCondition, () => {
			const parent = parentsFor(field).find(item => !Object.hasOwnProperty.call(option.when || {}, item.key));
			if (!parent) return;
			setRule(option, parent.key, parent.options.length ? [parent.options[0].value] : []);
			render(field.key);
			const rows = form.querySelectorAll('[data-key="' + field.key + '"] .tbreg-option');
			const row = [...rows].find(row => row.tbregOption === option);
			if (row) { row.querySelector('.tbreg-option-actions').open = true; row.querySelector('.tbreg-extra-conditions').open = true; row.querySelector('.tbreg-extra-conditions button')?.focus(); }
		});
		add.disabled = Object.keys(option.when || {}).length >= 8 || !parentsFor(field).some(item => !Object.hasOwnProperty.call(option.when || {}, item.key));
		advanced.append(add); host.append(advanced);
	};
	const renderMatrix = (host, field, key) => {
		const parent = fields.find(item => item.key === key);
		if (!parent) return;
		const table = el('table', undefined, 'widefat striped tbreg-matrix');
		table.append(el('caption', field.label + ' × ' + parent.label));
		const head = el('thead'); const headings = el('tr'); head.append(headings); table.append(head);
		[field.label, labels.always, ...parent.options.map(option => option.label), labels.otherConditions].forEach(text => { const th = el('th', text); th.scope = 'col'; headings.append(th); });
		const body = el('tbody'); table.append(body);
		field.options.forEach(option => {
			const row = el('tr'); const th = el('th', option.label); th.scope = 'row'; row.append(th); body.append(row);
			const unrestricted = !Object.hasOwnProperty.call(option.when || {}, key);
			[null, ...parent.options.map(choice => choice.value)].forEach((value, index) => {
				const cell = el('td'); const check = el('input'); check.type = 'checkbox';
				check.setAttribute('aria-label', option.label + ': ' + (index ? parent.options[index - 1].label : labels.always));
				check.checked = value === null ? unrestricted : !unrestricted && option.when[key].includes(value);
				check.disabled = index === 0 ? unrestricted && Object.keys(option.when || {}).length >= 8 : unrestricted;
				if (index === 0) check.setAttribute('role', 'switch');
				check.addEventListener('change', () => {
					if (value === null) setRule(option, key, check.checked ? null : []);
					else {
						const allowed = [...(option.when?.[key] || [])];
						const selected = check.checked ? [...allowed, value] : allowed.filter(item => item !== value);
						setRule(option, key, parent.options.filter(choice => selected.includes(choice.value)).map(choice => choice.value));
					}
					const checks = row.querySelectorAll('input'); const always = !Object.hasOwnProperty.call(option.when || {}, key);
					checks.forEach((input, i) => { input.checked = i === 0 ? always : !always && option.when[key].includes(parent.options[i - 1].value); input.disabled = i === 0 ? always && Object.keys(option.when || {}).length >= 8 : always; });
					row.classList.toggle('tbreg-rule-invalid', !always && !option.when[key].length);
				});
				cell.append(check); row.append(cell);
			});
			const other = Object.fromEntries(Object.entries(option.when || {}).filter(([parentKey]) => parentKey !== key));
			row.append(el('td', Object.keys(other).length ? ruleSummary({ when: other }) : labels.noOtherRules));
			row.classList.toggle('tbreg-rule-invalid', !unrestricted && !option.when[key].length);
		});
		table.addEventListener('keydown', event => {
			if (event.target.tagName !== 'INPUT' || !['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Home', 'End'].includes(event.key)) return;
			event.preventDefault(); const rows = [...body.rows]; const row = event.target.closest('tr'); const inputs = [...row.querySelectorAll('input')]; const column = inputs.indexOf(event.target); const index = rows.indexOf(row);
			let target;
			if (event.key === 'Home' || event.key === 'End') {
				const enabled = inputs.filter(input => !input.disabled); target = event.key === 'Home' ? enabled[0] : enabled.at(-1);
			} else if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
				const step = event.key === 'ArrowLeft' ? -1 : 1;
				for (let next = column + step; next >= 0 && next < inputs.length; next += step) { if (!inputs[next].disabled) { target = inputs[next]; break; } }
			} else {
				const step = event.key === 'ArrowUp' ? -1 : 1;
				for (let next = index + step; next >= 0 && next < rows.length; next += step) { const candidate = rows[next].querySelectorAll('input')[column]; if (candidate && !candidate.disabled) { target = candidate; break; } }
			}
			if (target) target.focus();
		});
		const scroll = el('div', undefined, 'tbreg-matrix-scroll'); scroll.tabIndex = 0; scroll.setAttribute('role', 'region'); scroll.setAttribute('aria-label', field.label + ' × ' + parent.label); scroll.append(table); host.append(scroll);
	};
	const renderOptions = (parent, field) => {
		if (used.has(field.key)) parent.append(el('p', labels.optionWarning, 'description tbreg-warning'));
		const primary = primaryParent(field);
		const toolbar = el('div', undefined, 'tbreg-option-toolbar'); toolbar.dataset.tbregUi = '';
		const selector = el('label', undefined, 'tbreg-control'); selector.append(el('span', labels.parentField));
		const select = el('select');
		const candidates = { '': labels.none, ...Object.fromEntries(parentsFor(field).map(item => [item.key, item.label])) };
		if (primary && !candidates[primary]) candidates[primary] = primary;
		Object.entries(candidates).forEach(([value, text]) => { const option = el('option', text); option.value = value; select.append(option); }); select.value = primary;
		select.addEventListener('change', () => { parentViews.set(field.key, select.value); render(field.key); form.querySelector('[data-key="' + field.key + '"] .tbreg-option-toolbar select').focus(); });
		selector.append(select); toolbar.append(selector);
		const matrix = optionViews.get(field.key) === 'matrix' && !!primary;
		const toggle = button(matrix ? labels.optionTable : labels.matrix, () => { optionViews.set(field.key, matrix ? 'table' : 'matrix'); render(field.key); form.querySelector('[data-key="' + field.key + '"] .tbreg-matrix-toggle').focus(); }, 'button tbreg-matrix-toggle');
		toggle.disabled = !primary; toggle.setAttribute('aria-pressed', String(matrix)); toolbar.append(toggle); parent.append(toolbar, el('p', labels.parentHelp, 'description tbreg-parent-help'));
		if (matrix) renderMatrix(parent, field, primary);
		const columns = el('div', undefined, 'tbreg-options-heading'); columns.hidden = matrix; columns.setAttribute('aria-hidden', 'true'); columns.append(el('span'), el('span', labels.label), el('span', labels.value), el('span', labels.condition), el('span')); parent.append(columns);
		const optionList = el('ul', undefined, 'tbreg-options'); optionList.hidden = matrix; parent.append(optionList);
		field.options.forEach((option, optionIndex) => {
			const row = el('li', undefined, 'tbreg-option'); row.id = 'tbreg-option-' + (++serial); row.tbregOption = option;
			const handle = el('span', '↕', 'tbreg-option-handle'); handle.title = labels.drag; handle.setAttribute('aria-hidden', 'true'); row.append(handle);
			let valueInput; let valueText;
			const labelInput = control(row, labels.label, option.label, value => {
				option.label = value;
				if (option.auto) { const next = slug(value); remapDefault(field, option.value, next); option.value = next; valueInput.value = next; valueText.textContent = next; }
				refreshDefault(field); refreshRelatedOptions(field);
			}); labelInput.setAttribute('aria-label', labels.label + ' ' + (optionIndex + 1));
			const valueHost = el('div', undefined, 'tbreg-value'); row.append(valueHost);
			valueText = el('code', option.value); const valueEditor = el('div'); valueEditor.hidden = true;
			valueInput = control(valueEditor, labels.value, option.value, value => { remapDefault(field, option.value, value); option.auto = false; option.value = value; valueText.textContent = value; refreshDefault(field); refreshRelatedOptions(field); });
			valueInput.setAttribute('aria-label', labels.value + ' ' + (optionIndex + 1));
			const edit = button('✎', () => { valueEditor.hidden = !valueEditor.hidden; valueText.hidden = !valueEditor.hidden; edit.setAttribute('aria-expanded', String(!valueEditor.hidden)); if (!valueEditor.hidden) valueInput.focus(); }, 'tbreg-icon');
			edit.setAttribute('aria-label', labels.editValue + ' ' + (optionIndex + 1)); edit.setAttribute('aria-expanded', 'false'); valueEditor.id = row.id + '-value'; edit.setAttribute('aria-controls', valueEditor.id);
			valueHost.append(valueText, edit, valueEditor);
			const conditionCell = el('div', undefined, 'tbreg-primary-condition'); row.append(conditionCell);
			const refreshRule = value => { const always = value === null; conditionCell.replaceChildren(); renderRuleChoices(conditionCell, field, option, primary, refreshRule); const next = always ? conditionCell.querySelector('button') : [...conditionCell.querySelectorAll('input')].find(input => input.value === value); if (next) next.focus(); const summary = actions.querySelector('.tbreg-extra-conditions > summary'); if (summary) summary.textContent = ruleSummary(option); };
			renderRuleChoices(conditionCell, field, option, primary, refreshRule);
			const actions = el('details', undefined, 'tbreg-option-actions'); const actionSummary = el('summary', '⋯'); actionSummary.setAttribute('aria-label', labels.options + ' ' + (optionIndex + 1)); actions.append(actionSummary);
			const actionButtons = el('div', undefined, 'tbreg-option-buttons');
			actionButtons.append(button(labels.up, () => { move(field.options, option, -1); render(field.key); }), button(labels.down, () => { move(field.options, option, 1); render(field.key); }), button(labels.remove, () => {
				field.options.splice(field.options.indexOf(option), 1);
				if (Array.isArray(field.default)) field.default = field.default.filter(value => value !== option.value);
				else if (field.default === option.value) field.default = '';
				sync(); render(field.key);
			}));
			actionButtons.children[0].disabled = optionIndex === 0; actionButtons.children[1].disabled = optionIndex === field.options.length - 1;
			actions.append(actionButtons); renderConditions(actions, field, option, primary); row.append(actions); optionList.append(row);
		});
		if (window.jQuery && jQuery.fn.sortable) jQuery(optionList).sortable({ handle: '.tbreg-option-handle', items: '> li', update: () => { field.options = [...optionList.children].map(row => row.tbregOption); sync(); } });
		const tools = el('div', undefined, 'tbreg-option-tools'); parent.append(tools);
		tools.append(button(labels.addOption, () => {
			field.options.push({ label: '', value: '', auto: true }); optionViews.set(field.key, 'table'); sections.set(field.key, 'options'); sync(); render(field.key);
			form.querySelector('[data-key="' + field.key + '"] .tbreg-options li:last-child input').focus();
		}));
		const bulk = el('div', undefined, 'tbreg-bulk'); bulk.hidden = true; bulk.dataset.tbregUi = ''; bulk.id = 'tbreg-bulk-' + field.key;
		const help = el('label', labels.bulkHelp); const textarea = el('textarea'); textarea.id = bulk.id + '-text'; help.htmlFor = textarea.id;
		const status = el('p'); status.setAttribute('role', 'status'); status.setAttribute('aria-live', 'polite');
		const paste = button(labels.bulkPaste, () => { bulk.hidden = !bulk.hidden; paste.setAttribute('aria-expanded', String(!bulk.hidden)); if (!bulk.hidden) textarea.focus(); }); paste.setAttribute('aria-expanded', 'false'); paste.setAttribute('aria-controls', bulk.id); tools.append(paste);
		bulk.append(help, textarea, button(labels.bulkApply, () => {
			const incoming = textarea.value.split(/\r?\n/).filter(line => line.trim()).map(line => {
				const parts = line.split('|'); return { label: parts[0].trim(), value: parts.length === 1 ? slug(parts[0].trim()) : parts.length === 2 ? parts[1].trim() : '' };
			});
			const values = new Set(field.options.map(option => option.value));
			if (!incoming.length || incoming.length + field.options.length > 500 || incoming.some(option => { if (!option.label || !option.value || values.has(option.value)) return true; values.add(option.value); return false; })) { status.textContent = labels.bulkInvalid; return; }
			field.options.push(...incoming); optionViews.set(field.key, 'table'); sync(); render(field.key); announce(labels.bulkAdded);
			form.querySelector('[data-key="' + field.key + '"] .tbreg-options li:nth-child(' + (field.options.length - incoming.length + 1) + ') input').focus();
		}), button(labels.cancel, () => { bulk.hidden = true; paste.setAttribute('aria-expanded', 'false'); paste.focus(); }), status); parent.append(bulk);
	};
	const inserter = document.getElementById('tbreg-inserter');
	const inserterEnd = document.getElementById('tbreg-inserter-end');
	const addFieldButton = document.getElementById('tbreg-add-field');
	const searchTypes = document.getElementById('tbreg-inserter-search');
	const expandAll = document.getElementById('tbreg-expand-all');
	let insertionBefore = null;
	let inserterTrigger = null;
	const announce = text => { document.getElementById('tbreg-field-status').textContent = text; };
	const closeInserter = (restoreFocus = true) => {
		inserter.hidden = true; inserterEnd.append(inserter);
		if (inserterTrigger) inserterTrigger.setAttribute('aria-expanded', 'false');
		if (restoreFocus) (inserterTrigger && inserterTrigger.isConnected ? inserterTrigger : addFieldButton).focus();
		insertionBefore = null;
	};
	const visibleTypes = () => [...inserter.querySelectorAll('[data-type]')].filter(node => !node.hidden);
	const filterTypes = () => {
		const query = searchTypes.value.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLocaleLowerCase().trim();
		inserter.querySelectorAll('[data-type]').forEach(node => {
			node.hidden = !node.textContent.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLocaleLowerCase().includes(query);
		});
		inserter.querySelectorAll('.tbreg-inserter-group').forEach(group => { group.hidden = ![...group.querySelectorAll('[data-type]')].some(node => !node.hidden); });
		document.getElementById('tbreg-inserter-empty').hidden = visibleTypes().length > 0;
	};
	const openInserter = (trigger, before = null) => {
		closeInserter(false); insertionBefore = before; inserterTrigger = trigger;
		trigger.parentElement.append(inserter); inserter.hidden = false;
		trigger.setAttribute('aria-expanded', 'true'); searchTypes.value = ''; filterTypes(); searchTypes.focus();
	};
	addFieldButton.addEventListener('click', () => openInserter(addFieldButton));
	document.getElementById('tbreg-close-inserter').addEventListener('click', () => closeInserter());
	searchTypes.addEventListener('input', filterTypes);
	inserter.addEventListener('keydown', event => {
		if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); closeInserter(); return; }
		const choices = visibleTypes(); const index = choices.indexOf(document.activeElement);
		if (event.key === 'Enter' && event.target === searchTypes) { event.preventDefault(); if (choices[0]) choices[0].click(); return; }
		if (!['ArrowDown', 'ArrowUp', 'ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key) || (index < 0 && !['ArrowDown', 'ArrowUp'].includes(event.key))) return;
		event.preventDefault(); if (!choices.length) return;
		const next = event.key === 'Home' ? 0 : event.key === 'End' ? choices.length - 1 : index < 0 ? (event.key === 'ArrowUp' ? choices.length - 1 : 0) : (index + (['ArrowUp', 'ArrowLeft'].includes(event.key) ? -1 : 1) + choices.length) % choices.length;
		choices[next].focus();
	});
	const closeMenus = () => {
		list.querySelectorAll('.tbreg-field-menu').forEach(menu => {
			menu.querySelector('[role="menu"]').hidden = true;
			menu.querySelector('[aria-haspopup]').setAttribute('aria-expanded', 'false');
		});
	};
	document.addEventListener('click', event => {
		if (!inserter.hidden && !inserter.contains(event.target) && !inserterTrigger.contains(event.target)) closeInserter(false);
		if (!event.target.closest('.tbreg-field-menu')) closeMenus();
	});
	const updateExpandLabel = () => {
		const cards = [...list.querySelectorAll('.tbreg-field-details')];
		expandAll.disabled = cards.length === 0;
		expandAll.textContent = cards.length && cards.every(node => node.open) ? labels.collapseAll : labels.expandAll;
	};
	expandAll.addEventListener('click', () => {
		const cards = [...list.querySelectorAll('.tbreg-field-details')]; const open = !cards.every(node => node.open);
		cards.forEach(node => { node.open = open; }); updateExpandLabel();
	});
	function refreshSummaries() {
		const active = fields.filter(field => !field.archived);
		document.getElementById('tbreg-fields-count').textContent = String(active.length);
		active.forEach((field, index) => {
			const item = [...list.children].find(node => node.dataset.key === field.key); if (!item) return;
			item.classList.toggle('tbreg-field-heading', field.type === 'heading');
			item.querySelector('.tbreg-field-title').textContent = field.label || config.types[field.type];
			const chips = item.querySelector('.tbreg-summary-chips'); chips.replaceChildren();
			const chip = text => chips.append(el('span', text, 'tbreg-type-badge'));
			chip(config.types[field.type]);
			if (field.required) chip(labels.required);
			const width = el('span', labels[field.width || 'full'] || labels.full, 'tbreg-type-badge');
			width.setAttribute('aria-label', labels.width + ': ' + labels[field.width || 'full']); chips.append(width);
			if (field.role === 'email') chip(labels.emailPrincipal);
			if (field.role === 'document') chip(labels.docPrincipal);
			const parents = [...new Set((field.options || []).flatMap(option => Object.keys(option.when || {})))];
			if (parents.length) chip('⇢ ' + labels.dependsOn.replace('%s', parents.map(key => fields.find(parent => parent.key === key)?.label || key).join(', ')));
			if (isChoice(field)) chip(field.options.length === 1 ? labels.oneOption : labels.optionCount.replace('%s', String(field.options.length)));
			if (field.pdf?.hidden) chip(labels.pdfHidden);
			item.querySelector('[data-action="up"]').disabled = index === 0;
			item.querySelector('[data-action="down"]').disabled = index === active.length - 1;
			item.querySelector('[aria-haspopup]').setAttribute('aria-label', labels.fieldActions.replace('%s', field.label));
			item.querySelector('.tbreg-insert-button').setAttribute('aria-label', labels.insertBefore.replace('%s', field.label));
		});
		updateExpandLabel();
	}
	const fieldMenu = (field, index, total) => {
		const menu = el('div', undefined, 'tbreg-field-menu'); const panel = el('div', undefined, 'tbreg-menu-panel');
		panel.id = 'tbreg-actions-' + field.key; panel.hidden = true; panel.setAttribute('role', 'menu');
		const toggle = button('⋯', () => {
			const open = panel.hidden; closeMenus(); panel.hidden = !open; toggle.setAttribute('aria-expanded', String(open));
			if (open) panel.querySelector('button:not(:disabled)').focus();
		}, 'tbreg-icon tbreg-menu-toggle');
		toggle.id = 'tbreg-menu-toggle-' + field.key; panel.setAttribute('aria-labelledby', toggle.id);
		toggle.setAttribute('aria-haspopup', 'menu'); toggle.setAttribute('aria-expanded', 'false'); toggle.setAttribute('aria-controls', panel.id);
		const duplicate = button(labels.duplicate, () => {
			const copy = clone(field); copy.key = newKey(); copy.label = labels.copyLabel.replace('%s', field.label); copy.archived = false; copy.role = null;
			fields.splice(fields.indexOf(field) + 1, 0, copy); sync(); render(copy.key); announce(labels.duplicated.replace('%s', copy.label));
		});
		const up = button(labels.up, () => { move(fields, field, -1); render(field.key, labels.up, false); }); up.dataset.action = 'up'; up.disabled = index === 0;
		const down = button(labels.down, () => { move(fields, field, 1); render(field.key, labels.down, false); }); down.dataset.action = 'down'; down.disabled = index === total - 1;
		const remove = button(labels.remove, () => {
			if (used.has(field.key)) { if (!window.confirm(labels.archiveWarning)) return; field.archived = true; }
			else fields.splice(fields.indexOf(field), 1);
			sync(); render(); const next = list.children[Math.min(index, list.children.length - 1)]; (next ? next.querySelector('summary') : addFieldButton).focus();
		});
		[duplicate, up, down, remove].forEach(node => { node.setAttribute('role', 'menuitem'); node.tabIndex = -1; panel.append(node); });
		menu.append(toggle, panel);
		menu.addEventListener('focusout', event => {
			if (!menu.contains(event.relatedTarget)) { panel.hidden = true; toggle.setAttribute('aria-expanded', 'false'); }
		});
		menu.addEventListener('keydown', event => {
			if (event.key === 'Escape') { event.preventDefault(); closeMenus(); toggle.focus(); return; }
			if (!['ArrowUp', 'ArrowDown', 'Home', 'End'].includes(event.key)) return;
			event.preventDefault(); const choices = [...panel.querySelectorAll('button:not(:disabled)')]; const current = choices.indexOf(document.activeElement);
			panel.hidden = false; toggle.setAttribute('aria-expanded', 'true');
			choices[event.key === 'Home' ? 0 : event.key === 'End' ? choices.length - 1 : current < 0 ? (event.key === 'ArrowUp' ? choices.length - 1 : 0) : (current + (event.key === 'ArrowUp' ? -1 : 1) + choices.length) % choices.length].focus();
		});
		return menu;
	};
	const renderCard = (field, index, total, openKeys) => {
		const item = el('li', undefined, 'tbreg-field'); item.dataset.key = field.key;
		const slot = el('div', undefined, 'tbreg-insert-slot'); const insert = button('+', () => openInserter(insert, field.key), 'button tbreg-insert-button');
		insert.setAttribute('aria-controls', 'tbreg-inserter'); insert.setAttribute('aria-expanded', 'false'); slot.append(insert); item.append(slot);
		const shell = el('div', undefined, 'tbreg-field-shell'); shell.append(fieldMenu(field, index, total)); item.append(shell);
		const details = el('details', undefined, 'tbreg-field-details'); details.open = openKeys.has(field.key); details.addEventListener('toggle', updateExpandLabel);
		const summary = el('summary');
		const handle = el('span', '↕', 'tbreg-field-handle'); handle.title = labels.drag; handle.setAttribute('aria-hidden', 'true');
		const title = el('strong', field.label || config.types[field.type], 'tbreg-field-title');
		const heading = el('span', undefined, 'tbreg-summary-text'); heading.append(title, el('span', undefined, 'tbreg-summary-chips'));
		summary.append(handle, heading); details.append(summary);
		const body = el('div', undefined, 'tbreg-field-body'); details.append(body);
		const navigation = el('div', undefined, 'tbreg-field-tabs'); navigation.setAttribute('role', 'tablist'); navigation.setAttribute('aria-label', field.label); navigation.dataset.tbregUi = ''; body.append(navigation);
		const panels = {};
		const names = ['general', ...(isChoice(field) ? ['options'] : []), ...(['number', 'date', 'time'].includes(field.type) || hasLength(field.type) || hasPattern(field.type) ? ['validation'] : []), 'advanced', 'pdf'];
		const activate = name => {
			sections.set(field.key, name);
			[...navigation.children].forEach(tab => { const active = tab.dataset.section === name; tab.setAttribute('aria-selected', String(active)); tab.tabIndex = active ? 0 : -1; panels[tab.dataset.section].hidden = !active; });
		};
		names.forEach((name, index) => {
			const tab = button(labels[name], () => activate(name), 'tbreg-field-tab'); tab.dataset.section = name; tab.id = 'tbreg-section-' + field.key + '-' + name; tab.setAttribute('role', 'tab');
			const panel = el('div', undefined, 'tbreg-field-section'); panel.id = tab.id + '-panel'; panel.setAttribute('role', 'tabpanel'); panel.setAttribute('aria-labelledby', tab.id); tab.setAttribute('aria-controls', panel.id);
			panels[name] = panel; navigation.append(tab); body.append(panel);
			tab.addEventListener('keydown', event => { if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return; event.preventDefault(); const next = event.key === 'Home' ? 0 : event.key === 'End' ? names.length - 1 : (index + (event.key === 'ArrowRight' ? 1 : -1) + names.length) % names.length; activate(names[next]); navigation.children[next].focus(); });
		});
		const grid = el('div', undefined, 'tbreg-field-grid'); panels.general.append(grid);
		control(grid, labels.label, field.label, value => { field.label = value; title.textContent = value || config.types[field.type]; });
		const typeControl = control(grid, labels.type, field.type, value => {
			field.type = value; field.options = isChoice(field) ? [{ label: '', value: '', auto: true }] : [];
			if (value !== 'hidden') field.query_param = '';
			field.default = ''; sections.set(field.key, 'general'); normalize(field); render();
		}, config.types);
		typeControl.disabled = used.has(field.key);
		if (typeControl.disabled) grid.append(el('p', labels.lockedType, 'description'));
		control(grid, labels.help, field.help || '', value => { field.help = value; }, null, 'textarea');
		if (hasPlaceholder(field.type)) control(grid, labels.placeholder, field.placeholder || '', value => { field.placeholder = value; });
		if (!['heading', 'hidden'].includes(field.type)) {
			const required = el('label', undefined, 'tbreg-checkbox tbreg-switch');
			const check = el('input'); check.type = 'checkbox'; check.setAttribute('role', 'switch'); check.checked = !!field.required || field.type === 'consent'; check.disabled = field.type === 'consent';
			check.addEventListener('change', () => { field.required = check.checked; sync(); }); required.append(check, document.createTextNode(labels.required)); grid.append(required);
		}
		const advanced = el('div', undefined, 'tbreg-field-grid'); panels.advanced.append(advanced);
		if (field.type !== 'heading') control(advanced, labels.width, field.width || 'full', value => { field.width = value; }, { full: labels.full, half: labels.half, third: labels.third });
		const roles = rolesFor(field.type);
		if (roles.length) { const choices = { '': labels.none }; roles.forEach(role => { choices[role] = labels[role]; }); control(advanced, labels.role, field.role || '', value => { field.role = value || null; }, choices); }
		control(advanced, labels.css_class, field.css_class || '', value => { field.css_class = value; });
		if (field.type === 'hidden') control(advanced, labels.queryParam, field.query_param || '', value => { field.query_param = value; });
		const pdfPanel = el('div', undefined, 'tbreg-field-grid'); panels.pdf.append(pdfPanel);
		const ensurePdf = () => { if (!field.pdf) field.pdf = { ...pdfDefaults }; return field.pdf; };
		const pdfChoice = (label, key, options) => control(pdfPanel, label, field.pdf?.[key] ?? pdfDefaults[key], value => { ensurePdf()[key] = key === 'columns' ? Number(value) : value; }, options);
		const pdfCheck = (label, key) => {
			const line = el('label', undefined, 'tbreg-checkbox tbreg-switch'); const input = el('input'); input.type = 'checkbox'; input.checked = !!field.pdf?.[key];
			input.addEventListener('change', () => { ensurePdf()[key] = input.checked; sync(); }); line.append(input, document.createTextNode(label)); pdfPanel.append(line);
		};
		pdfCheck(labels.pdfHidden, 'hidden');
		if (field.type === 'heading') pdfCheck(labels.pdfHideTitle, 'hide_title');
		else {
			// Ancho, ayuda y negrita no aplican a un título: abre una caja completa.
			pdfChoice(labels.pdfWidth, 'width', { inherit: labels.inherit, full: labels.full, half: labels.half, third: labels.third, two_thirds: labels.two_thirds });
			pdfCheck(labels.pdfHelp, 'help');
			pdfChoice(labels.pdfLabelBold, 'label_bold', { inherit: labels.inherit, yes: labels.yes, no: labels.no });
		}
		if (isChoice(field)) {
			pdfChoice(labels.pdfColumns, 'columns', { 0: labels.auto, 1: '1', 2: '2', 3: '3', 4: '4' });
			pdfChoice(labels.pdfOrder, 'column_order', { rows: labels.rows, columns: labels.columns });
			pdfChoice(labels.pdfStriped, 'striped', { inherit: labels.inherit, yes: labels.yes, no: labels.no });
			pdfCheck(labels.pdfOther, 'other_line');
		}
		const keyHost = el('div', undefined, 'tbreg-full tbreg-key-control'); keyHost.dataset.tbregUi = '';
		const keyLabel = el('label', labels.key); const keyInput = el('input', undefined, 'tbreg-key'); keyInput.readOnly = true; keyInput.value = field.key; keyInput.id = 'tbreg-key-' + field.key; keyLabel.htmlFor = keyInput.id;
		const keyStatus = el('p', undefined, 'description'); keyStatus.setAttribute('role', 'status'); keyStatus.setAttribute('aria-live', 'polite');
		keyHost.append(keyLabel, keyInput, button(labels.copyKey, async () => {
			keyStatus.textContent = '';
			try { await navigator.clipboard.writeText(field.key); keyStatus.textContent = labels.keyCopied; }
			catch (error) { keyInput.focus(); keyInput.select(); keyStatus.textContent = labels.keyManual; }
		}), keyStatus); advanced.append(keyHost);
		if (panels.validation) {
			const validation = el('div', undefined, 'tbreg-field-grid'); panels.validation.append(validation);
			if (['number', 'date', 'time'].includes(field.type)) ['min', 'max'].forEach(name => {
				const type = field.type; const input = control(validation, labels[name], field.validation[name], value => { field.validation[name] = value === '' ? null : type === 'number' ? Number(value) : value; }, null, type); if (type === 'number') input.step = 'any';
			});
			if (hasLength(field.type)) ['minlength', 'maxlength'].forEach(name => { const input = control(validation, labels[name], field.validation[name], value => { field.validation[name] = value === '' ? null : Number(value); }, null, 'number'); input.step = '1'; input.min = '0'; });
			if (hasPattern(field.type)) control(validation, labels.pattern, field.validation.pattern, value => { field.validation.pattern = value || null; });
		}
		if (isChoice(field)) renderOptions(panels.options, field);
		if (!['heading', 'consent', 'photo'].includes(field.type)) {
			const defaults = el('div', undefined, 'tbreg-default'); defaults.dataset.defaultKey = field.key; (panels.options || panels.general).append(defaults); renderDefault(defaults, field);
		}
		activate(names.includes(sections.get(field.key)) ? sections.get(field.key) : 'general');
		shell.append(details); return item;
	};
	function render(focusKey, focusLabel, openField = true) {
		const openKeys = new Set(Array.from(list.querySelectorAll('.tbreg-field-details[open]'), node => node.closest('.tbreg-field').dataset.key));
		closeInserter(false);
		if (focusKey && openField) openKeys.add(focusKey);
		if (window.jQuery && jQuery.fn.sortable) {
			jQuery(list).find('.tbreg-options.ui-sortable').sortable('destroy');
			if (jQuery(list).hasClass('ui-sortable')) jQuery(list).sortable('destroy');
		}
		list.replaceChildren();
		const active = fields.filter(field => !field.archived);
		fields = active.concat(fields.filter(field => field.archived));
		active.forEach((field, index) => list.append(renderCard(field, index, active.length, openKeys)));
		document.getElementById('tbreg-fields-empty').hidden = active.length > 0;
		const archived = document.getElementById('tbreg-archived');
		const archivedList = archived.querySelector('ul'); archivedList.replaceChildren();
		fields.filter(field => field.archived).forEach(field => archivedList.append(el('li', field.label + ' — ' + field.key)));
		archived.hidden = archivedList.children.length === 0;
		if (window.jQuery && jQuery.fn.sortable) jQuery(list).sortable({ handle: '.tbreg-field-handle', items: '> li', placeholder: 'tbreg-sort-placeholder', update: () => {
			const keys = Array.from(list.children, node => node.dataset.key);
			fields = keys.map(key => fields.find(field => field.key === key)).concat(fields.filter(field => field.archived)); sync();
		} });
		if (focusKey) {
			const card = Array.from(list.children).find(node => node.dataset.key === focusKey);
			const requested = focusLabel && card ? Array.from(card.querySelectorAll('button')).find(node => node.textContent === focusLabel && !node.disabled) : null;
			const target = requested || (card && card.querySelector(focusLabel ? '[data-action]:not(:disabled)' : '.tbreg-field-section:not([hidden]) input:not([type="checkbox"])'));
			if (target && target.closest('[role="menu"]')) {
				target.closest('[role="menu"]').hidden = false; card.querySelector('[aria-haspopup]').setAttribute('aria-expanded', 'true');
			}
			if (target) { const panel = target.closest('.tbreg-field-section'); if (panel) card.querySelector('[aria-controls="' + panel.id + '"]').click(); target.focus(); }
		}
		sync(false);
	}
	form.querySelectorAll('[data-type]').forEach(node => node.addEventListener('click', () => {
		const field = { key: newKey(), type: node.dataset.type, label: config.types[node.dataset.type], required: node.dataset.type === 'consent', archived: false, options: [], validation: {}, width: 'full', role: null, default: '' };
		if (isChoice(field)) field.options = [{ label: '', value: '', auto: true }];
		const index = insertionBefore === null ? -1 : fields.findIndex(item => item.key === insertionBefore);
		fields.splice(index < 0 ? fields.filter(item => !item.archived).length : index, 0, field);
		sync(); render(field.key); announce(labels.added.replace('%s', field.label));
	}));
	const applyTemplate = name => {
		const template = config.templates[name];
		if (!template || (fields.some(field => !field.archived) && !window.confirm(labels.templateWarning))) return;
		fields = fields.filter(field => field.archived || used.has(field.key)).map(field => ({ ...field, archived: true }));
		const incoming=clone(template.fields); const keyMap=Object.fromEntries(incoming.map(field=>[field.key,newKey()]));
		incoming.forEach(field=>{field.key=keyMap[field.key];(field.options||[]).forEach(option=>{if(option.when) option.when=Object.fromEntries(Object.entries(option.when).map(([parent,values])=>[keyMap[parent]||parent,values]));});});
		fields = fields.concat(incoming);
		if (template.settings && template.settings.pdf_enabled !== undefined) form.elements['tbreg_settings[pdf_enabled]'].checked = template.settings.pdf_enabled;
		if (template.settings && template.settings.receipt_text !== undefined) form.elements['tbreg_settings[receipt_text]'].value = template.settings.receipt_text;
		if (template.settings && template.settings.event) form.elements['tbreg_settings[event][modality]'].value = template.settings.event.modality;
		sync(); render(fields.find(field => !field.archived).key); document.querySelector('.tbreg-templates').open = false; announce(labels.templateApplied);
	};
	document.getElementById('tbreg-apply-template').addEventListener('click', () => applyTemplate(document.getElementById('tbreg-template').value));
	form.querySelectorAll('[data-tbreg-template]').forEach(node => node.addEventListener('click', () => applyTemplate(node.dataset.tbregTemplate)));
	// Primer problema de un campo, con el mismo texto que bloquea el guardado.
	const problemFor = (field, keys, roles) => {
		{
			const name = field.label?.trim() || field.key || labels.unknownField || labels.field;
			const error = message => ({ field, message: labels.invalidField.replace('%1$s', name).replace('%2$s', message) });
			if (!/^[a-z0-9_]{3,64}$/.test(field.key) || keys.has(field.key)) return error(labels.invalidKey);
			keys.add(field.key);
			if (field.archived) return false;
			if (!field.label?.trim() || !config.types[field.type]) return error(labels.invalidLabel);
			if (field.role) { if (roles.has(field.role)) return error(labels.invalidRole.replace('%s', field.role)); roles.add(field.role); }
			if (isChoice(field)) {
				const values = new Set();
				if (!field.options.length) return error(labels.invalidOptions);
				for (let index = 0; index < field.options.length; index++) {
					const option = field.options[index]; const optionNumber = String(index + 1);
					if (!option.label?.trim()) return error(labels.invalidOption.replace('%1$s', optionNumber).replace('%2$s', labels.emptyOptionLabel));
					if (!option.value?.trim()) return error(labels.invalidOption.replace('%1$s', optionNumber).replace('%2$s', labels.emptyOptionValue));
					const value = option.value.trim();
					if (values.has(value)) return error(labels.invalidOption.replace('%1$s', optionNumber).replace('%2$s', labels.duplicateOption.replace('%s', value)));
					values.add(value);
					if (Object.values(option.when || {}).some(allowed => !allowed.length)) return error(labels.invalidOption.replace('%1$s', optionNumber).replace('%2$s', labels.emptyCondition));
				}
				const defaults = Array.isArray(field.default) ? field.default : [field.default];
				if (defaults.some(value => value && !values.has(value))) return error(labels.invalidDefault);
			}
			const v = field.validation || {};
			for (const limit of ['min', 'max', 'minlength', 'maxlength']) {
				if (v[limit] === null || v[limit] === undefined) continue;
				const valid = (limit.includes('length') || field.type === 'number') ? Number.isFinite(v[limit]) && (!limit.includes('length') || (Number.isInteger(v[limit]) && v[limit] >= 0)) : /^\d{4}-\d{2}-\d{2}$|^\d{2}:\d{2}(?::\d{2})?$/.test(v[limit]);
				if (!valid) return error(labels.invalidLimit.replace('%s', limit));
			}
			for (const [min, max] of [['min', 'max'], ['minlength', 'maxlength']]) {
				if (v[min] !== null && v[min] !== undefined && v[max] !== null && v[max] !== undefined && v[min] > v[max]) return error(labels.reversedLimit);
			}
			return false;
		}
	};
	const invalidField = () => {
		const keys = new Set(); const roles = new Set();
		for (const field of fields) { const problem = problemFor(field, keys, roles); if (problem) return problem; }
		return undefined;
	};
	// Revisión en vivo: errores (bloquean el guardado) y avisos, junto al control y en el panel lateral.
	const R = labels.review || {};
	const CJK = /[぀-ヿ㐀-鿿가-힯豈-﫿]/;
	const reviewBox = document.getElementById('tbreg-review');
	function collectIssues() {
		const issues = [];
		const add = (level, message, target = {}) => issues.push({ level, message, ...target });
		const setting = name => form.elements.namedItem('tbreg_settings[' + name + ']');
		const value = name => String(setting(name)?.value ?? '').trim();
		const checked = name => Boolean(setting(name)?.checked);
		const status = form.elements.namedItem('tbreg_status')?.value;
		const published = status === 'published';
		const active = fields.filter(field => !field.archived);
		const inputs = active.filter(field => field.type !== 'heading');
		const hasRole = role => active.some(field => field.role === role);
		const pdfOn = checked('pdf_enabled');
		const pdfTemplate = form.elements.namedItem('tbreg_settings[pdf][template]')?.value;
		// Nombre del formulario.
		const title = document.getElementById('tbreg-title');
		if (title && !title.value.trim()) add('error', R.titleEmpty, { control: title, native: true });
		// Campos.
		const keys = new Set(); const roles = new Set();
		fields.forEach(field => { const problem = problemFor(field, keys, roles); if (problem) add('error', problem.message, { field: field.key }); });
		if (!inputs.length) add(published ? 'error' : 'warning', published ? R.noFieldsPublished : R.noFields, { control: document.getElementById('tbreg-add-field'), tab: 'fields' });
		const seen = new Map();
		inputs.forEach(field => {
			const label = (field.label || '').trim().toLowerCase();
			if (label && seen.has(label)) add('warning', R.duplicateLabel.replace('%s', field.label.trim()), { field: field.key });
			else if (label) seen.set(label, field.key);
			if (pdfOn && [field.label, ...(field.options || []).map(option => option.label)].some(text => CJK.test(text || ''))) add('warning', R.cjk.replace('%s', field.label), { field: field.key });
		});
		active.forEach((field, index) => {
			const next = active[index + 1];
			if (field.type === 'heading' && (!next || next.type === 'heading')) add('warning', R.emptyHeading.replace('%s', field.label || ''), { field: field.key });
		});
		if (published && !hasRole('email')) add('warning', R.noEmail, { tab: 'fields', control: document.getElementById('tbreg-add-field') });
		// Cupos y fechas.
		const capacity = setting('capacity');
		if (capacity && value('capacity') !== '' && !/^\d+$/.test(value('capacity'))) add('error', R.capacity, { control: capacity });
		const entries = Number(document.getElementById('tbreg-capacity-progress')?.dataset.count || 0);
		if (published && /^\d+$/.test(value('capacity')) && Number(value('capacity')) > 0 && entries >= Number(value('capacity')) && !checked('waitlist')) add('warning', R.capacityFull, { control: capacity });
		const opens = value('opens_at'); const closes = value('closes_at');
		if (opens && closes && opens > closes) add('error', R.datesReversed, { control: setting('closes_at') });
		else if (published && closes && new Date(closes) < new Date()) add('warning', R.closedPast, { control: setting('closes_at') });
		const starts = value('event][starts_at'); const ends = value('event][ends_at');
		if (starts && ends && starts > ends) add('error', R.eventReversed, { control: setting('event][ends_at') });
		// Después de inscribirse.
		const mode = form.querySelector('[name="tbreg_after_submit"]:checked')?.value;
		if (mode === 'redirect' && !/^https?:\/\/[^\s/]+\.[^\s]+/i.test(value('redirect_url'))) add('error', R.redirectUrl, { control: setting('redirect_url') });
		if (mode !== 'redirect' && setting('success_message') && !value('success_message')) add('warning', R.successEmpty, { control: setting('success_message') });
		const duplicates = value('prevent_duplicates');
		if (duplicates === 'email' && !hasRole('email')) add('error', R.duplicatesEmail, { control: setting('prevent_duplicates') });
		if (duplicates === 'document' && !hasRole('document')) add('error', R.duplicatesDoc, { control: setting('prevent_duplicates') });
		// Comprobante PDF.
		if (pdfOn) {
			if (!inputs.length) add('warning', R.pdfNoFields, { control: setting('pdf_enabled') });
			if (value('pdf][page_background') === 'custom' && !Number(value('pdf][page_background_id'))) add('error', R.backgroundMissing, { control: form.querySelector('.tbreg-pdf-background') || setting('pdf][page_background') });
			if (pdfTemplate === 'enrollment' && checked('pdf][watermark') && !Number(value('pdf][logo_id'))) add('warning', R.watermarkNoLogo, { control: setting('pdf][watermark') });
			for (const [name, min, max] of [['top_margin', 0, 200], ['bottom_margin', 0, 200], ['field_padding', 8, 60]]) {
				const raw = value('pdf][' + name);
				if (setting('pdf][' + name) && (!/^\d+$/.test(raw) || Number(raw) < min || Number(raw) > max)) add('error', R.pdfNumber, { control: setting('pdf][' + name) });
			}
			if (pdfTemplate === 'enrollment') for (const name of ['title', 'subtitle']) if (CJK.test(value('pdf][' + name))) add('warning', R.cjk.replace('%s', value('pdf][' + name).split('\n')[0]), { control: setting('pdf][' + name) });
		}
		// Correos.
		if (checked('notify_admin][enabled')) {
			const recipients = value('notify_admin][to');
			if (!recipients) add('warning', R.recipientsEmpty, { control: setting('notify_admin][to') });
			else if (recipients.split(',').some(item => !/^[^\s@,]+@[^\s@,]+\.[^\s@,]+$/.test(item.trim()))) add('error', R.recipientsInvalid, { control: setting('notify_admin][to') });
			if (!value('notify_admin][subject')) add('warning', R.subjectEmpty, { control: setting('notify_admin][subject') });
		}
		if (checked('confirm_attendee][enabled')) {
			if (!hasRole('email')) add('warning', R.attendeeNoEmail, { control: setting('confirm_attendee][enabled') });
			if (!value('confirm_attendee][subject')) add('warning', R.subjectEmpty, { control: setting('confirm_attendee][subject') });
		}
		issues.forEach(issue => {
			if (!issue.tab && issue.field) issue.tab = 'fields';
			if (!issue.tab && issue.control) issue.tab = issue.control.closest('[role="tabpanel"]')?.id.replace('tbreg-panel-', '') || '';
		});
		return issues.sort((a, b) => (a.level === b.level ? 0 : a.level === 'error' ? -1 : 1));
	}
	const goToIssue = issue => {
		if (issue.field) { activateTab('fields'); render(issue.field); return; }
		if (issue.tab) activateTab(issue.tab);
		const control = issue.control; if (!control) return;
		for (let node = control.closest('details'); node; node = node.parentElement?.closest('details')) node.open = true;
		control.scrollIntoView({ block: 'center' });
		const focusable = control.matches('input, select, textarea, button') ? control : control.querySelector('input:not([type="hidden"]), select, textarea, button');
		if (focusable) focusable.focus();
	};
	let reviewSerial = 0;
	function runChecks() {
		const issues = collectIssues();
		// Limpia las marcas anteriores.
		form.querySelectorAll('.tbreg-issue, .tbreg-issue-chip, .tbreg-field-issues').forEach(node => node.remove());
		form.querySelectorAll('[data-tbreg-flagged]').forEach(node => {
			node.removeAttribute('aria-invalid'); node.removeAttribute('data-tbreg-flagged');
			if (node.dataset.tbregDescribedby) node.setAttribute('aria-describedby', node.dataset.tbregDescribedby); else node.removeAttribute('aria-describedby');
			delete node.dataset.tbregDescribedby;
		});
		list.querySelectorAll('.tbreg-field[data-issue]').forEach(node => node.removeAttribute('data-issue'));
		// Mensaje junto a cada control de configuración.
		issues.filter(issue => issue.control && !issue.field).forEach(issue => {
			const host = issue.control.closest('.tbreg-control') || issue.control;
			const note = el('p', issue.message, 'tbreg-issue'); note.dataset.level = issue.level; note.id = 'tbreg-issue-' + (++reviewSerial);
			host.after(note);
			const input = issue.control.matches('input, select, textarea') ? issue.control : null;
			if (input && !input.dataset.tbregFlagged) {
				input.dataset.tbregFlagged = '1';
				if (input.hasAttribute('aria-describedby')) input.dataset.tbregDescribedby = input.getAttribute('aria-describedby');
				if (issue.level === 'error') input.setAttribute('aria-invalid', 'true');
			}
			if (input) input.setAttribute('aria-describedby', ((input.getAttribute('aria-describedby') || '') + ' ' + note.id).trim());
		});
		// Marca y detalle en las tarjetas de los campos.
		const byField = new Map();
		issues.filter(issue => issue.field).forEach(issue => { if (!byField.has(issue.field)) byField.set(issue.field, []); byField.get(issue.field).push(issue); });
		byField.forEach((found, key) => {
			const item = [...list.children].find(node => node.dataset.key === key); if (!item) return;
			const level = found.some(issue => issue.level === 'error') ? 'error' : 'warning';
			item.dataset.issue = level;
			const chip = el('span', level === 'error' ? R.error : R.warning, 'tbreg-issue-chip'); chip.dataset.level = level;
			item.querySelector('.tbreg-summary-chips')?.prepend(chip);
			const box = el('div', undefined, 'tbreg-field-issues');
			found.forEach(issue => { const line = el('p', issue.message, 'tbreg-issue'); line.dataset.level = issue.level; box.append(line); });
			item.querySelector('.tbreg-field-body')?.prepend(box);
		});
		// Contador en cada pestaña.
		form.querySelectorAll('.tbreg-tabs [role="tab"]').forEach(tab => {
			const found = issues.filter(issue => issue.tab === tab.dataset.tab); const badge = tab.querySelector('.tbreg-tab-issues'); if (!badge) return;
			badge.hidden = !found.length; badge.textContent = found.length ? String(found.length) : '';
			badge.dataset.level = found.some(issue => issue.level === 'error') ? 'error' : 'warning';
		});
		// Resumen lateral.
		if (!reviewBox) return issues;
		const errors = issues.filter(issue => issue.level === 'error').length; const warnings = issues.length - errors;
		reviewBox.hidden = false; reviewBox.dataset.level = errors ? 'error' : warnings ? 'warning' : 'ok';
		const warningText = warnings === 1 ? R.warningOne : R.warningMany.replace('%s', warnings);
		const text = errors ? R.summary.replace('%1$s', errors).replace('%2$s', warningText) : warnings ? R.onlyWarnings.replace('%s', warningText) : R.allGood;
		const statusNode = document.getElementById('tbreg-review-status'); if (statusNode.textContent !== text) statusNode.textContent = text;
		const reviewList = document.getElementById('tbreg-review-list'); reviewList.replaceChildren();
		issues.slice(0, 8).forEach(issue => {
			const item = el('li'); const link = button(issue.message, () => goToIssue(issue), 'tbreg-review-item'); link.dataset.level = issue.level; item.append(link); reviewList.append(item);
		});
		if (issues.length > 8) reviewList.append(el('li', R.more.replace('%s', issues.length - 8), 'tbreg-review-more'));
		return issues;
	}
	// Aviso flotante breve tras guardar.
	const toast = (text, level = 'success') => {
		let node = document.getElementById('tbreg-toast');
		if (!node) { node = el('div', undefined, 'tbreg-toast'); node.id = 'tbreg-toast'; node.setAttribute('role', 'status'); node.setAttribute('aria-live', 'polite'); document.body.append(node); }
		node.textContent = text; node.dataset.level = level; node.hidden = false;
		clearTimeout(toast.timer); toast.timer = setTimeout(() => { node.hidden = true; }, level === 'success' ? 3000 : 7000);
	};
	// Representación estable para comparar campos sin depender del orden de claves ni de marcas internas.
	const canonical = value => JSON.stringify(value, (key, item) => (key === 'auto' ? undefined : item && typeof item === 'object' && !Array.isArray(item) ? Object.fromEntries(Object.keys(item).sort().map(name => [name, item[name]])) : item));
	let editVersion = 0;
	form.addEventListener('input', () => { if (submitting) editVersion++; }, true);
	form.addEventListener('change', () => { if (submitting) editVersion++; }, true);
	async function saveInBackground() {
		if (window.tinymce && window.tinymce.triggerSave) window.tinymce.triggerSave();
		const body = new FormData(form);
		const startedAt = editVersion;
		submitting = true; showSaveStatus(labels.saving);
		saveButtons.forEach(node => { node.disabled = true; });
		let result = null;
		try {
			const response = await window.fetch(config.ajaxUrl, { method: 'POST', body, credentials: 'same-origin' });
			result = await response.json().catch(() => null);
		} catch (failure) {
			result = undefined;
		}
		submitting = false;
		saveButtons.forEach(node => { node.disabled = false; });
		const error = document.getElementById('tbreg-builder-error');
		if (!result || !result.success) {
			const message = result && result.data && result.data.message ? labels.saveFailed + ' ' + result.data.message : labels.saveOffline;
			changed = true; showSaveStatus(labels.changed);
			error.hidden = false; error.querySelector('p').textContent = message;
			error.scrollIntoView({ block: 'nearest' }); toast(message, 'error');
			return;
		}
		const data = result.data;
		const wasNew = form.elements.namedItem('tbreg_id').value === '0';
		form.elements.namedItem('tbreg_id').value = String(data.id);
		form.elements.namedItem('tbreg_revision').value = data.revision;
		used.clear(); (data.used || []).forEach(key => used.add(key));
		const badge = document.getElementById('tbreg-form-status');
		if (badge) { badge.textContent = data.statusLabel; badge.dataset.status = data.status; }
		const slugInput = document.getElementById('tbreg-slug'); const slugSummary = document.getElementById('tbreg-slug-summary');
		if (slugInput && data.slug) { slugInput.value = data.slug; if (slugSummary) slugSummary.textContent = data.slug; }
		if (wasNew) {
			if (window.history && window.history.replaceState) window.history.replaceState(null, '', data.editUrl);
			const pending = [...form.querySelectorAll('.tbreg-embed-info > p')][0];
			if (pending) pending.textContent = labels.created.replace('%s', '[toolsbox_registro id="' + data.id + '"]');
		}
		error.hidden = true;
		if (editVersion === startedAt) {
			// El servidor puede completar valores (por ejemplo, de opciones nuevas): se adoptan solo si cambiaron.
			if (canonical(data.fields) !== canonical(fields)) {
				const activeKey = document.activeElement?.closest('.tbreg-field')?.dataset.key;
				fields = data.fields; render(activeKey, undefined, Boolean(activeKey));
			}
			changed = false; showSaveStatus(labels.savedNow);
		} else {
			changed = true; showSaveStatus(labels.changed);
		}
		runChecks();
		toast(data.message);
	}
	form.addEventListener('submit', event => {
		if (submitting) { event.preventDefault(); return; }
		sync(false);
		const invalid = invalidField();
		const error = document.getElementById('tbreg-builder-error');
		if (invalid) {
			event.preventDefault(); error.hidden = false; error.querySelector('p').textContent = invalid.message || labels.invalid;
			activateTab('fields'); render(invalid.field.key); error.scrollIntoView({ block: 'nearest' }); return;
		}
		// El nombre vacío lo detiene ya la validación nativa (required) del navegador.
		const blocking = runChecks().filter(issue => issue.level === 'error' && !issue.native);
		if (blocking.length) {
			event.preventDefault(); error.hidden = false; error.querySelector('p').textContent = R.blocked.replace('%s', blocking.length);
			goToIssue(blocking[0]); return;
		}
		error.hidden = true;
		// Con fetch se guarda en segundo plano: la página no se recarga y se conservan pestaña, scroll y tarjetas abiertas.
		if (window.fetch && config.ajaxUrl) {
			event.preventDefault();
			saveInBackground();
			return;
		}
		// Espera a otros validadores antes de quitar la protección al salir.
		queueMicrotask(() => {
			if (event.defaultPrevented) return;
			changed = false; submitting = true; showSaveStatus(labels.saving);
			saveButtons.forEach(button => { button.disabled = true; });
		});
	});
	fields.forEach(normalize);
	checksReady = true;
	render();
	showSaveStatus(savedStatus);
	updatePublishSummary();
}());
