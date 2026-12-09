/**
 * GEODE analytics loader (1.3.0). Adds Matomo, Google Analytics 4, Google Tag Manager and Google Ads in the visitor's
 * browser, each only when allowed. Configuration: window.geodeTracking (inline script before this file, built by
 * includes/Modules/Connections/Tracking.php). No dependencies, deferred: it runs after the page was parsed, when the
 * WP Consent API (wp-consent-api.js in the footer) and consent plugins are ready.
 *
 * Consent per service (service.consent):
 * - "load": load without asking (no consent needed, or the site switched "Only after consent" off).
 * - "api": ask the WP Consent API: wp_has_consent(category), events wp_consent_type_defined (consent plugins that set
 *   the consent type in JavaScript, window.waitfor_consent_hook), wp_listen_for_consent_change (later consent) and
 *   wp_consent_api_status_change_service; a service the visitor denied on its own (wp_is_service_denied) never loads.
 *   Without a consent type there is no consent plugin and wp_has_consent() would answer true for everything: then
 *   service.fallback decides ("load" or "block").
 *   Services that need no consent (service.required false, Matomo without cookies) load unless the visitor refused their
 *   category explicitly (cookie value "deny").
 * Google Consent Mode v2 (config.consentMode): default before any Google tag, update from the WP Consent API.
 */
(function (window, document) {
	'use strict';

	var config = window.geodeTracking;
	if (!config || !config.services || !config.services.length) { return; }
	var services = config.services;
	var consentMode = config.consentMode || null;
	var loaded = {};
	var gtagLoaded = false;
	var google = services.some(function (service) { return service.id !== 'matomo'; });

	if (google) {
		window.dataLayer = window.dataLayer || [];
		// gtag() must push the arguments object itself, as in Google's snippet.
		window.gtag = window.gtag || function () { window.dataLayer.push(arguments); };
	}
	if (google && consentMode) {
		window.gtag('consent', 'default', consentMode.defaults);
		if (consentMode.redaction) { window.gtag('set', 'ads_data_redaction', true); }
	}

	function addScript(src) {
		var script = document.createElement('script');
		script.async = true;
		script.src = src;
		document.head.appendChild(script);
	}

	function readCookie(name) {
		var parts = document.cookie ? document.cookie.split(';') : [];
		for (var i = 0; i < parts.length; i++) {
			var part = parts[i].replace(/^\s+/, '');
			if (part.indexOf(name + '=') === 0) { return part.substring(name.length + 1); }
		}
		return '';
	}

	/* WP Consent API */
	function api() { return typeof window.wp_has_consent === 'function'; }
	function waiting() { return api() && !!window.waitfor_consent_hook && typeof window.wp_consent_type === 'undefined'; }
	function usable() { return api() && !!(window.wp_consent_type || window.wp_fallback_consent_type); }
	function refused(category) {
		var prefix = (window.consent_api && window.consent_api.cookie_prefix) || 'wp_consent';
		return readCookie(prefix + '_' + category) === 'deny';
	}
	function serviceDenied(name) {
		return typeof window.wp_is_service_denied === 'function' && !!window.wp_is_service_denied(name);
	}

	function allowed(service) {
		if (service.consent === 'load') { return true; }
		if (serviceDenied(service.service)) { return false; }
		if (!service.required) { return !refused(service.category); }
		if (waiting()) { return false; }
		if (!usable()) { return service.fallback === 'load'; }
		return !!window.wp_has_consent(service.category);
	}

	/*
	 * Google Consent Mode: categories of the WP Consent API => consent types (consentMode.map). changed: the detail of
	 * wp_listen_for_consent_change (category => "allow"|"deny"), both directions are sent. Without it (page load, consent
	 * type defined) only granted categories are sent, the rest stays at the default (as Site Kit by Google does).
	 */
	function syncConsent(changed) {
		if (!google || !consentMode || !usable()) { return; }
		var update = {};
		var any = false;
		Object.keys(consentMode.map).forEach(function (category) {
			if (changed && !Object.prototype.hasOwnProperty.call(changed, category)) { return; }
			var granted = changed ? changed[category] === 'allow' : !!window.wp_has_consent(category);
			if (!changed && !granted) { return; }
			consentMode.map[category].forEach(function (type) {
				update[type] = granted ? 'granted' : 'denied';
				any = true;
			});
		});
		if (any) { window.gtag('consent', 'update', update); }
	}

	function load(service) {
		loaded[service.id] = true;
		if (service.id === 'matomo') {
			var paq = window._paq = window._paq || [];
			if (!service.cookies) { paq.push(['disableCookies']); }
			(service.commands || []).forEach(function (command) { paq.push(command); });
			paq.push(['trackPageView']);
			paq.push(['enableLinkTracking']);
			paq.push(['setTrackerUrl', service.tracker]);
			paq.push(['setSiteId', service.site]);
			addScript(service.src);
		} else if (service.id === 'gtm') {
			window.dataLayer.push({ 'gtm.start': new Date().getTime(), event: 'gtm.js' });
			addScript(service.src);
		} else {
			// Google Analytics 4 and Google Ads share one gtag.js: the first loads it, every one adds its config.
			if (!gtagLoaded) {
				gtagLoaded = true;
				window.gtag('js', new Date());
				addScript(config.gtag + '?id=' + encodeURIComponent(service.tag));
			}
			if (service.config && Object.keys(service.config).length) {
				window.gtag('config', service.tag, service.config);
			} else {
				window.gtag('config', service.tag);
			}
		}
	}

	function run() {
		services.forEach(function (service) {
			if (!loaded[service.id] && allowed(service)) { load(service); }
		});
	}

	document.addEventListener('wp_listen_for_consent_change', function (event) {
		var changed = (event && event.detail) || {};
		syncConsent(changed);
		services.forEach(function (service) {
			// Matomo with cookies: consent withdrawn after loading, so Matomo deletes its cookies and continues without them.
			if (service.id === 'matomo' && loaded.matomo && service.cookies && changed[service.category] === 'deny') {
				window._paq.push(['disableCookies']);
			}
		});
		run();
	});
	document.addEventListener('wp_consent_type_defined', function () {
		syncConsent(null);
		run();
	});
	document.addEventListener('wp_consent_api_status_change_service', run);

	if (!waiting()) { syncConsent(null); }
	run();
})(window, document);
