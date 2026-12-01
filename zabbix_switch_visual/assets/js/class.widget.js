class CWidgetSwitchVisual extends CWidget {

	onActivate() {
		this._body.addEventListener('click', (e) => {
			const port = e.target.closest('[data-href]');
			if (port) {
				window.open(port.dataset.href, '_blank', 'noopener');
			}
		});
		this._initDragSort();
	}

	/**
	 * Drag-and-drop reordering of chassis cards. The new order is POSTed to
	 * the widget.switchvisual.saveorder action (data/order_<uid>.json); the
	 * view applies it server-side on every render, so all browsers show the
	 * same sequence. The order key is the stable hostid the view writes into
	 * data-hostid on each .sw-chassis. Widget content is injected
	 * asynchronously, so we poll until the chassis cards actually exist
	 * before wiring the drag handlers.
	 */
	_initDragSort(attempt) {
		const outer = this._body.querySelector('.sw-outer');
		if (!outer || outer.querySelectorAll('.sw-chassis').length < 2) {
			if ((attempt || 0) < 60) {
				setTimeout(() => this._initDragSort((attempt || 0) + 1), 800);
			}
			return;
		}

		this._bindDrag(outer);

		// Zabbix reloads the widget body on its refresh interval (default 1 min),
		// which replaces the DOM. Watch the widget body and rebind after every
		// content refresh (the server re-applies the saved order on render).
		if (!this._dragObserver) {
			this._dragObserver = new MutationObserver(() => {
				clearTimeout(this._dragTimer);
				this._dragTimer = setTimeout(() => {
					const o = this._body.querySelector('.sw-outer');
					if (o) this._bindDrag(o);
				}, 250);
			});
			this._dragObserver.observe(this._body, {childList: true, subtree: true});
		}
	}

	/**
	 * Bind drag handlers on a (fresh) outer.
	 * Rebinding is skipped when the same outer is already wired.
	 * Cards flow inline (left → right, wrapping) — insertion point is decided
	 * by the horizontal midpoint of the hovered card.
	 */
	_bindDrag(outer) {
		const uid = outer.dataset.uid || 'w';
		const chassis = () => Array.from(outer.querySelectorAll('.sw-chassis'));
		const nameOf = (el) => ((el.querySelector('.sw-hdr-name') || {}).textContent || '').trim();
		// Order key: hostid when the view emitted it (rename-proof, safe with
		// duplicate names); falls back to the header name for old markup.
		const keyOf = (el) => {
			const hid = el.dataset.hostid || '';
			return hid !== '' ? hid : nameOf(el);
		};

		if (outer.dataset.dragBound === '1') return;
		outer.dataset.dragBound = '1';

		// Performance: dragover fires per pixel — we coalesce DOM moves to one
		// per animation frame and POST the order once at the end (dragend; the
		// drop handler only preventDefaults, so the order is never sent twice).
		let dragEl = null;
		let moveRaf = null;
		const saveOrder = () => {
			try {
				const cur = JSON.stringify(chassis().map(keyOf));
				// Routed through Zabbix's own action system (zabbix.php) so the
				// login session is enforced server-side; a plain module file
				// would be callable by any anonymous visitor.
				fetch('zabbix.php?action=widget.switchvisual.saveorder', {
					method: 'POST',
					headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
					body: 'uid=' + encodeURIComponent(uid) + '&order=' + encodeURIComponent(cur)
				}).then((r) => {
					if (!r.ok) {
						console.warn('switch_visual: order save rejected (HTTP ' + r.status + ')');
						return null;
					}
					return r.text();
				}).then((text) => {
					if (text === null) return;
					// The action answers {"success":...,"error":"..."}; Zabbix wraps
					// it in the page layout, so pull the payload out of the HTML.
					// Parse each candidate instead of regexing the string: an error
					// message with escaped quotes (\") would break a naive [^"]* match.
					let res = null;
					const candidates = text.match(/\{[^{}]*"success"[^{}]*\}/g) || [];
					for (const c of candidates) {
						try {
							const o = JSON.parse(c);
							if (o && typeof o.success === 'boolean') { res = o; break; }
						} catch (_) {}
					}
					if (!res) return;
					if (!res.success) {
						const err = res && res.error ? res.error : 'unknown';
						console.warn('switch_visual: 拖拽顺序保存失败 (' + err + ')'
							+ ' — 检查模块 data/ 目录属主是否为 www-data: chown -R www-data:www-data <module>/data');
					}
					else {
						outer.dataset.orderSaved = String(Date.now());
					}
				}).catch(() => {});
			} catch (e) {}
		};

		let startOrder = null;
		chassis().forEach((el) => {
			const hdr = el.querySelector('.sw-hdr');
			if (!hdr) return;
			// 拖拽把手 = 标题栏（.sw-hdr{cursor:grab} 的原设计）：整卡 draggable
			// 会吃掉文本选择，端口点击也会被拖拽劫持
			hdr.style.cursor = 'grab';
			hdr.title = '拖拽调整设备顺序';
			hdr.setAttribute('draggable', 'true');

			hdr.addEventListener('dragstart', (e) => {
				dragEl = el;
				startOrder = JSON.stringify(chassis().map(keyOf));
				e.dataTransfer.effectAllowed = 'move';
				try { e.dataTransfer.setData('text/plain', nameOf(el)); } catch (_) {}
				el.style.opacity = '0.55';
			});
			hdr.addEventListener('dragend', () => {
				if (moveRaf) {
					cancelAnimationFrame(moveRaf);
					moveRaf = null;
				}
				el.style.opacity = '';
				dragEl = null;
				// 点击/ESC 取消也会触发 dragend —— 顺序没变就不发 POST
				if (JSON.stringify(chassis().map(keyOf)) !== startOrder) {
					saveOrder();
				}
			});
			el.addEventListener('dragover', (e) => {
				if (!dragEl || dragEl === el) return;
				e.preventDefault();
				e.dataTransfer.dropEffect = 'move';
				const target = el;
				const x = e.clientX;
				if (moveRaf) return; // one DOM move per frame is enough
				moveRaf = requestAnimationFrame(() => {
					moveRaf = null;
					const rect = target.getBoundingClientRect();
					const after = x > rect.left + rect.width / 2;
					if (after) {
						if (dragEl.nextElementSibling !== target) {
							outer.insertBefore(dragEl, target.nextElementSibling);
						}
					} else {
						if (dragEl.previousElementSibling !== target) {
							outer.insertBefore(dragEl, target);
						}
					}
				});
			});
			el.addEventListener('drop', (e) => {
				e.preventDefault();
				// dragend fires right after a successful drop and saves the order —
				// saving here as well would POST the same order twice
			});
		});

		// Accept drops on empty space around/below the cards — otherwise a drop
		// outside a card does nothing and the card snaps back mid-air
		outer.addEventListener('dragover', (e) => {
			if (dragEl) e.preventDefault();
		});
	}
}
