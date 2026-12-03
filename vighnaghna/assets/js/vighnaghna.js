/**
 * Vighnaghna - Frontend Anti-Spam & Automated Form Protection
 *
 * Built by Amal S Kumar (https://amalskumar.dev)
 * Zero-dependency client script for behavior telemetry, dynamic token refresh on cached pages,
 * and universal form builder protection.
 *
 * @version 1.0.6
 */
(function() {
	'use strict';

	// Prevent duplicate initialization.
	if (window.__vighnaghnaInitialized || window.__botFenceInitialized) {
		return;
	}
	window.__vighnaghnaInitialized = true;
	window.__botFenceInitialized = true;
	window.__klAntiSpamInitialized = true;

	var config = window.vighnaghnaSettings || window.botfenceSettings || window.klAntiSpamSettings || {
		restUrl: '/wp-json/vighnaghna/v1/',
		ajaxUrl: '/wp-admin/admin-ajax.php',
		nonce: '',
		tokenLifetime: 600,
		minTime: 2.5
	};

	var pageLoadTime = Date.now();
	var firstInteractionTime = null;
	var mouseMoves = 0;
	var keystrokes = 0;
	var touchEvents = 0;
	var focusEvents = 0;
	var pasteCount = 0;
	var autofillDetected = false;
	var lastMouseMove = 0;

	// Telemetry event listeners.
	function recordFirstInteraction() {
		if (firstInteractionTime === null) {
			firstInteractionTime = Date.now();
		}
	}

	window.addEventListener('mousemove', function() {
		recordFirstInteraction();
		var now = Date.now();
		// Throttle mouse moves to at most once every 50ms.
		if (now - lastMouseMove > 50) {
			mouseMoves++;
			lastMouseMove = now;
		}
	}, { passive: true });

	window.addEventListener('keydown', function() {
		recordFirstInteraction();
		keystrokes++;
	}, { passive: true });

	window.addEventListener('touchstart', function() {
		recordFirstInteraction();
		touchEvents++;
	}, { passive: true });

	window.addEventListener('focusin', function() {
		recordFirstInteraction();
		focusEvents++;
	}, { passive: true });

	window.addEventListener('paste', function() {
		recordFirstInteraction();
		pasteCount++;
	}, { passive: true });

	window.addEventListener('change', function(e) {
		recordFirstInteraction();
		if (e.target && e.target.matches) {
			try {
				if (e.target.matches(':autofill, :-webkit-autofill')) autofillDetected = true;
			} catch (err) {
				// Some browsers do not implement autofill selectors.
			}
		}
	}, { passive: true });

	/**
	 * Encodes object to base64 string safely.
	 */
	function safeBtoa(str) {
		try {
			return window.btoa(unescape(encodeURIComponent(str)));
		} catch (e) {
			return '';
		}
	}

	/**
	 * Builds telemetry payload.
	 */
	function collectTelemetry(e) {
		var now = Date.now();
		var start = firstInteractionTime !== null ? firstInteractionTime : pageLoadTime;
		var elapsed = Math.max(0.01, (now - start) / 1000);

		var data = {
			elapsed_time: parseFloat(elapsed.toFixed(3)),
			duration_ms: Math.max(1, Math.round(now - start)),
			mouse_moves: mouseMoves,
			keystrokes: keystrokes,
			touches: touchEvents,
			focus_count: focusEvents,
			paste_count: pasteCount,
			autofill: autofillDetected,
			is_trusted: e && typeof e.isTrusted !== 'undefined' ? !!e.isTrusted : true,
			webdriver: !!(navigator.webdriver || window._phantom || window.__nightmare),
			screen_dim: [window.screen ? window.screen.width : 0, window.screen ? window.screen.height : 0]
		};

		return safeBtoa(JSON.stringify(data));
	}

	/**
	 * Injects or updates anti-spam fields in a given form.
	 */
	function prepareForm(form) {
		if (!form || form.nodeName !== 'FORM') return;

		// Ensure primary Vighnaghna token field exists.
		var tokenInput = form.querySelector('input.vighnaghna-token, input[name="vighnaghna_token"]');
		if (!tokenInput) {
			tokenInput = document.createElement('input');
			tokenInput.type = 'hidden';
			tokenInput.name = 'vighnaghna_token';
			tokenInput.className = 'vighnaghna-token botfence-token kl-anti-spam-token';
			form.appendChild(tokenInput);
		}

		// Ensure legacy token inputs exist for compatibility.
		var legacyToken = form.querySelector('input[name="botfence_token"]');
		if (!legacyToken) {
			legacyToken = document.createElement('input');
			legacyToken.type = 'hidden';
			legacyToken.name = 'botfence_token';
			legacyToken.className = 'botfence-token';
			form.appendChild(legacyToken);
		}
		var klToken = form.querySelector('input[name="kl_anti_spam_token"]');
		if (!klToken) {
			klToken = document.createElement('input');
			klToken.type = 'hidden';
			klToken.name = 'kl_anti_spam_token';
			klToken.className = 'kl-anti-spam-token';
			form.appendChild(klToken);
		}

		// Ensure primary telemetry field exists.
		var telemetryInput = form.querySelector('input.vighnaghna-telemetry, input[name="vighnaghna_telemetry"]');
		if (!telemetryInput) {
			telemetryInput = document.createElement('input');
			telemetryInput.type = 'hidden';
			telemetryInput.name = 'vighnaghna_telemetry';
			telemetryInput.className = 'vighnaghna-telemetry botfence-telemetry kl-anti-spam-telemetry';
			form.appendChild(telemetryInput);
		}

		// Ensure legacy telemetry inputs exist.
		var legacyTelemetry = form.querySelector('input[name="botfence_telemetry"]');
		if (!legacyTelemetry) {
			legacyTelemetry = document.createElement('input');
			legacyTelemetry.type = 'hidden';
			legacyTelemetry.name = 'botfence_telemetry';
			form.appendChild(legacyTelemetry);
		}
		var klTelemetry = form.querySelector('input[name="kl_anti_spam_telemetry"]');
		if (!klTelemetry) {
			klTelemetry = document.createElement('input');
			klTelemetry.type = 'hidden';
			klTelemetry.name = 'kl_anti_spam_telemetry';
			form.appendChild(klTelemetry);
		}
	}

	/**
	 * Attach submit listener to capture telemetry immediately prior to submission.
	 */
	function attachFormSubmitHandler(form) {
		if (!form || form.__vighnaghnaProtected) return;
		form.__vighnaghnaProtected = true;
		form.__botFenceProtected = true;
		form.__klProtected = true;
		prepareForm(form);
		refreshFormToken(form);

		form.addEventListener('submit', function(e) {
			var telemetryVal = collectTelemetry(e);
			var telemetryInputs = form.querySelectorAll(
				'input.vighnaghna-telemetry, input[name="vighnaghna_telemetry"], ' +
				'input.botfence-telemetry, input[name="botfence_telemetry"], ' +
				'input.kl-anti-spam-telemetry, input[name="kl_anti_spam_telemetry"]'
			);
			for (var i = 0; i < telemetryInputs.length; i++) {
				telemetryInputs[i].value = telemetryVal;
			}
		}, true);
	}

	/**
	 * Scans the DOM for all forms and protects them.
	 */
	function scanAndProtectForms() {
		var forms = document.querySelectorAll('form');
		for (var i = 0; i < forms.length; i++) {
			var f = forms[i];
			if (f.querySelector(tokenSelector)) {
				attachFormSubmitHandler(f);
			}
		}
	}

	/**
	 * Refreshes tokens for cached pages.
	 */
	function refreshTokensForCachedPage() {
		var forms = document.querySelectorAll('form');
		for (var i = 0; i < forms.length; i++) {
			if (forms[i].querySelector(tokenSelector)) refreshFormToken(forms[i]);
		}
	}

	var tokenSelector = 'input[name="vighnaghna_token"], input[name="botfence_token"], input[name="kl_anti_spam_token"]';

	var tokenStates = new WeakMap();
	var tokenMaturityMs = Math.max(1000, (Number(config.minTime) || 2.5) * 1000);

	function refreshFormToken(form, afterSubmission) {
		var tokenInputs = form.querySelectorAll(tokenSelector);
		if (!tokenInputs.length) return;

		var state = tokenStates.get(form);
		if (!state) {
			state = { pending: false, renewAt: 0, timer: null };
			tokenStates.set(form, state);
		}
		if (state.pending) return;
		clearTimeout(state.timer);
		state.pending = true;

		var formId = tokenInputs[0].getAttribute('data-form-id') || 'cached_page';
		var requestUrl = new URL(config.restTokenUrl || config.restUrl + 'token', document.baseURI);
		requestUrl.searchParams.set('form_id', formId);

		function scheduleRenewal(delay) {
			state.pending = false;
			state.renewAt = Date.now() + delay;
			state.timer = setTimeout(function() {
				if (form.isConnected && !document.hidden) refreshFormToken(form);
			}, delay);
		}

		function applyToken(data) {
			if (!data || typeof data.token !== 'string' || !data.token) return false;
			var lifetimeMs = ((data.expires_at - data.timestamp) || Number(config.tokenLifetime) || 600) * 1000;
			var renewalDelay = lifetimeMs - Math.min(lifetimeMs / 2, tokenMaturityMs + 10000);

			function replaceToken() {
				// Form builders can replace the inputs without replacing the whole form.
				var currentInputs = form.querySelectorAll(tokenSelector);
				for (var i = 0; i < currentInputs.length; i++) {
					currentInputs[i].value = data.token;
				}
				scheduleRenewal(renewalDelay);
			}

			// Give a scheduled replacement time to satisfy server-side timing checks.
			if (state.renewAt && !afterSubmission) {
				var maturityDelay = Math.min(tokenMaturityMs, lifetimeMs / 4);
				renewalDelay -= maturityDelay;
				setTimeout(replaceToken, maturityDelay);
			} else {
				replaceToken();
			}
			return true;
		}

		function requestToken(method, url, body, readToken, onFailure) {
			var xhr = new XMLHttpRequest();
			xhr.open(method, url, true);
			xhr.timeout = 5000;
			if (body) xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
			xhr.onload = function() {
				if (xhr.status >= 200 && xhr.status < 300) {
					try {
						if (applyToken(readToken(JSON.parse(xhr.responseText)))) return;
					} catch (err) {
						// Try the fallback if a cache or proxy returned an unexpected payload.
					}
				}
				onFailure();
			};
			xhr.onerror = xhr.ontimeout = onFailure;
			xhr.send(body);
		}

		function retryLater() {
			scheduleRenewal(30000);
		}

		requestToken('GET', requestUrl, null, function(response) { return response; }, function() {
			if (!config.ajaxUrl) {
				retryLater();
				return;
			}
			var body = 'action=vighnaghna_refresh_token&form_id=' + encodeURIComponent(formId);
			requestToken('POST', config.ajaxUrl, body, function(response) {
				return response && response.success ? response.data : null;
			}, retryLater);
		});
	}

	// CF7 keeps the same form on the page after an AJAX response.
	document.addEventListener('wpcf7submit', function(e) {
		var form = e.target.nodeName === 'FORM' ? e.target : e.target.querySelector('form');
		if (form && form.__vighnaghnaProtected) refreshFormToken(form, true);
	});

	document.addEventListener('visibilitychange', function() {
		if (document.hidden) return;
		var forms = document.querySelectorAll('form');
		for (var i = 0; i < forms.length; i++) {
			var state = tokenStates.get(forms[i]);
			if (state && Date.now() >= state.renewAt) refreshFormToken(forms[i]);
		}
	});

	window.addEventListener('pageshow', function(e) {
		if (e.persisted) refreshTokensForCachedPage();
	});

	// Initialize on DOMContentLoaded.
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', function() {
			scanAndProtectForms();
		});
	} else {
		scanAndProtectForms();
	}

	// Also observe dynamically inserted forms.
	if (window.MutationObserver) {
		var observer = new MutationObserver(function(mutations) {
			for (var m = 0; m < mutations.length; m++) {
				var added = mutations[m].addedNodes;
				for (var n = 0; n < added.length; n++) {
					var node = added[n];
					if (node.nodeType === 1) {
						if (node.nodeName === 'FORM' && node.querySelector(tokenSelector)) {
							attachFormSubmitHandler(node);
						} else if (node.closest && node.closest('form') && node.closest('form').querySelector(tokenSelector)) {
							attachFormSubmitHandler(node.closest('form'));
						} else if (node.querySelectorAll) {
							var nested = node.querySelectorAll('form');
							for (var k = 0; k < nested.length; k++) {
								if (nested[k].querySelector(tokenSelector)) attachFormSubmitHandler(nested[k]);
							}
						}
					}
				}
			}
		});

		observer.observe(document.body || document.documentElement, {
			childList: true,
			subtree: true
		});
	}

	// Expose public API.
	window.Vighnaghna = {
		refresh: refreshTokensForCachedPage,
		protectForm: attachFormSubmitHandler,
		getTelemetry: collectTelemetry
	};
	window.BotFence = window.Vighnaghna;
	window.KLAntiSpam = window.Vighnaghna;
})();
