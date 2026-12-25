/**
 * ClickTrail Consent Bridge
 *
 * Abstracts consent state from multiple sources:
 *   - ClickTrail plugin consent cookie/banner
 *   - Cookiebot
 *   - OneTrust
 *   - Complianz
 *   - Google Consent Mode (dataLayer)
 *   - Custom implementations via window.ClickTrailConsent.grant/deny
 *
 * Dispatches:
 *   - document event: ct:consentResolved
 */
(function (window, document) {
    'use strict';

    var CONFIG = window.ctConsentBridgeConfig || {
        enabled: true,
        cookieName: 'ct_consent',
        serverCookieName: 'ct_consent_state',
        cmpSource: 'auto',
        gtmConsentKey: 'analytics_storage',
        timeout: 3000,
        mode: 'strict',
        fallbackGranted: false,
        debug: false
    };

    window.ctDebug = !!window.ctDebug || !!CONFIG.debug;

    var resolved = false;
    var consentState = { marketing: false, analytics: false };
    var resolvedBy = 'unknown';
    var isDefaultState = false;
    var authoritativeAt = 0;
    var authoritativeSource = '';
    var CONSENT_STORAGE_VERSION = 1;
    var CONSENT_STORAGE_KEY = String(CONFIG.storageKey || 'ct_consent_v1');

    // States nobody chose. They stand in until a visitor or CMP decision arrives and never outrank one.
    var DEFAULT_SOURCES = ['mode-default-granted', 'timeout-fallback-granted', 'timeout-fallback-denied', 'gcm-default-denied'];

    // Grants with these stored sources can be defaults too: 1.8.13 to 1.10.0 stored no source (later rewritten as
    // `server-cookie`), and releases before 2.0.0 stored a gtag default command as `gcm-datalayer`.
    // Both lists match Consent::DEFAULT_SOURCES and Consent::UNVERIFIED_SOURCES in PHP.
    var UNVERIFIED_SOURCES = ['', 'server-cookie', 'gcm-datalayer'];

    // Another tab's decision arrives as `storage:<source>`, and older versions stored that prefix.
    function baseSource(source) {
        return String(source || '').replace(/^(?:storage:)+/, '');
    }

    function isDecision(state, source) {
        var base = baseSource(source);
        if (DEFAULT_SOURCES.indexOf(base) !== -1) return false;
        return !(state.marketing && UNVERIFIED_SOURCES.indexOf(base) !== -1);
    }

    // The plugin cookie is a compatibility fallback. Once a CMP, the native
    // banner, or another tab has made a decision, this envelope is the
    // browser-side authority and prevents an old plugin cookie from reviving
    // consent after withdrawal.
    function getCanonicalStorageKey() {
        return CONSENT_STORAGE_KEY || 'ct_consent_v1';
    }

    function parseCanonical(rawValue) {
        if (!rawValue) return null;
        try {
            var parsed = typeof rawValue === 'string' ? JSON.parse(rawValue) : rawValue;
            if (!parsed || typeof parsed !== 'object' || parsed.v !== CONSENT_STORAGE_VERSION) {
                return null;
            }
            var updatedAt = Number(parsed.updatedAt || 0);
            if (!Number.isFinite(updatedAt) || updatedAt <= 0) return null;
            var state = parsed.state || parsed.consent;
            if (!state || typeof state !== 'object') return null;
            return {
                state: normalizeConsent(state),
                source: String(parsed.source || ''),
                updatedAt: updatedAt
            };
        } catch (e) {
            return null;
        }
    }

    function readStored() {
        try {
            return parseCanonical(window.localStorage && window.localStorage.getItem(getCanonicalStorageKey()));
        } catch (e) {
            // localStorage may be blocked; the server cookie remains a fallback.
            return null;
        }
    }

    function readServerCookie() {
        var raw = readCookie(CONFIG.serverCookieName || 'ct_consent_state');
        var state = parseConsentToken(raw);
        if (state === null) return null;

        var source = 'server-cookie';
        var updatedAt = 1;
        try {
            var parsed = JSON.parse(raw);
            if (parsed && typeof parsed === 'object') {
                var parsedAt = Number(parsed.updatedAt || 0);
                if (Number.isFinite(parsedAt) && parsedAt > 0) updatedAt = parsedAt;
                if (parsed.source) source = String(parsed.source);
            }
        } catch (e) {
            // Legacy server cookies have no timestamp and use the safe sentinel.
        }
        return { state: state, source: source, updatedAt: updatedAt };
    }

    // The newest stored decision, or null. The cookie can be newer than this origin's localStorage when
    // another subdomain shares its scope.
    function readDecision() {
        return [readStored(), readServerCookie()].reduce(function (best, entry) {
            if (!entry || !isDecision(entry.state, entry.source)) return best;
            return !best || entry.updatedAt > best.updatedAt ? entry : best;
        }, null);
    }

    // A stored state nobody chose, or null. A default grant is worth nothing once consent is required.
    function readStoredDefault() {
        return [readStored(), readServerCookie()].reduce(function (best, entry) {
            if (!entry || isDecision(entry.state, entry.source)) return best;
            if (entry.state.marketing && !CONFIG.fallbackGranted) return best;
            return !best || (best.state.marketing && !entry.state.marketing) ? entry : best;
        }, null);
    }

    function persistCanonical(state, source, updatedAt) {
        var envelope = JSON.stringify({
            v: CONSENT_STORAGE_VERSION,
            updatedAt: updatedAt,
            source: String(source || 'canonical'),
            state: normalizeConsent(state)
        });
        try {
            if (window.localStorage) {
                window.localStorage.setItem(getCanonicalStorageKey(), envelope);
            }
        } catch (e) {
            // The server cookie below still protects reloads when storage is blocked.
        }
        return envelope;
    }

    var domainProbe = null;

    function coversHost(domain) {
        var host = String((window.location && window.location.hostname) || '').toLowerCase();
        return !!domain && (host === domain || host.slice(-(domain.length + 1)) === '.' + domain);
    }

    function secureFlag() {
        return window.location && window.location.protocol === 'https:' ? '; Secure' : '';
    }

    // Browsers refuse `domain=` on a public suffix and the suffix table is incomplete: prove the domain
    // is accepted with a throwaway cookie before a real cookie relies on it.
    function probeDomain(domain) {
        try {
            document.cookie = 'ct_scope_probe=1; domain=' + domain + '; path=/; SameSite=Lax' + secureFlag();
            var accepted = /(^|;\s*)ct_scope_probe=1(;|$)/.test(document.cookie);
            document.cookie = 'ct_scope_probe=; expires=Thu, 01 Jan 1970 00:00:00 GMT; Max-Age=0; domain=' + domain + '; path=/; SameSite=Lax' + secureFlag();
            return accepted;
        } catch (e) {
            try {
                document.cookie = 'ct_scope_probe=; expires=Thu, 01 Jan 1970 00:00:00 GMT; Max-Age=0; domain=' + domain + '; path=/; SameSite=Lax' + secureFlag();
            } catch (ignore) {
                // Nothing more to clean up.
            }
            return false;
        }
    }

    function cookieDomainAttr() {
        var domain = String(CONFIG.cookieDomain || '').toLowerCase();
        if (!coversHost(domain)) return '';
        if (domainProbe === null) domainProbe = probeDomain(domain);
        return domainProbe ? '; domain=' + domain : '';
    }

    // Lets clicutcl-attribution.js expire this cookie if the scope changes later.
    function rememberCookieScope(domain) {
        try {
            window.localStorage.setItem('ct_cookie_scope', domain);
        } catch (e) {
            // Best effort.
        }
    }

    // Every scope this origin may hold a copy in: host-only, the configured domain and the last domain it wrote
    // (marker). No probe: expiring a domain cookie that cannot exist is harmless, so removal never writes a probe.
    var markerAtLoad = (function () {
        try {
            return window.localStorage.getItem('ct_cookie_scope');
        } catch (e) {
            return null;
        }
    })();

    function allAttrs() {
        var attrs = [''];
        function add(domain) {
            domain = String(domain || '').toLowerCase();
            if (coversHost(domain) && attrs.indexOf('; domain=' + domain) === -1) attrs.push('; domain=' + domain);
        }
        add(CONFIG.cookieDomain);
        add(markerAtLoad); // the domain a previous config used, even after a write overwrote the marker
        try {
            add(window.localStorage.getItem('ct_cookie_scope'));
        } catch (e) {
            // Marker unreadable: the configured domain still covers the common case.
        }
        return attrs;
    }

    function expireVariant(name, attr) {
        document.cookie = name + '=; expires=Thu, 01 Jan 1970 00:00:00 GMT; Max-Age=0' + attr + '; path=/; SameSite=Lax' + secureFlag();
    }

    // Expires every copy (every scope) so a withdrawal reaches all of them.
    function expireCookieEverywhere(name) {
        allAttrs().forEach(function (attr) { expireVariant(name, attr); });
    }

    // The settings allow the banner cookie to carry the server cookie's name. Then there is one cookie, and the
    // bridge owns it.
    var SHARED_COOKIE = String(CONFIG.cookieName || 'ct_consent') === String(CONFIG.serverCookieName || 'ct_consent_state');

    function clearPluginCookie() {
        if (SHARED_COOKIE) return;
        expireCookieEverywhere(String(CONFIG.cookieName || 'ct_consent'));
    }

    function normalizeConsent(value) {
        if (typeof value === 'boolean') {
            return { marketing: value, analytics: value };
        }
        return {
            marketing: !!(value && value.marketing),
            analytics: !!(value && value.analytics)
        };
    }

    function dispatchLegacyEvents() {
        var detail = {
            marketing: consentState.marketing,
            analytics: consentState.analytics,
            source: resolvedBy
        };

        window.dispatchEvent(new CustomEvent('ct_consent_updated', {
            detail: detail
        }));

        if (consentState.marketing) {
            window.dispatchEvent(new CustomEvent('consent_granted', {
                detail: detail
            }));
        }
    }

    function debugLog() {
        if (!window.ctDebug) return;
        try {
            var args = Array.prototype.slice.call(arguments);
            args.unshift('[ClickTrail]');
            window.console.log.apply(window.console, args);
        } catch (e) {
            // no-op
        }
    }

    function dispatchResolved() {
        document.dispatchEvent(new CustomEvent('ct:consentResolved', {
            detail: {
                granted: consentState.marketing,
                marketing: consentState.marketing,
                analytics: consentState.analytics,
                resolvedBy: resolvedBy
            },
            bubbles: false
        }));
        dispatchLegacyEvents();
        debugLog('Consent resolved:', consentState, 'via', resolvedBy);
    }

    function writeServerCookie(updatedAt) {
        var name = String(CONFIG.serverCookieName || 'ct_consent_state');
        var value = encodeURIComponent(JSON.stringify({
            marketing: !!consentState.marketing,
            analytics: !!consentState.analytics,
            updatedAt: updatedAt > 0 ? updatedAt : Date.now(),
            source: baseSource(authoritativeSource || resolvedBy)
        }));
        var expires = new Date(Date.now() + (365 * 24 * 60 * 60 * 1000)).toUTCString();
        var secure = window.location && window.location.protocol === 'https:' ? '; Secure' : '';
        var domainAttr = cookieDomainAttr();
        var scopes = allAttrs(); // before the marker below is overwritten
        document.cookie = name + '=' + value + '; expires=' + expires + domainAttr + '; path=/; SameSite=Lax' + secure;
        if (domainAttr) rememberCookieScope(domainAttr.slice('; domain='.length));
        // A stale copy in the other scope would shadow this decision in document.cookie and in PHP $_COOKIE.
        scopes.forEach(function (attr) { if (attr !== domainAttr) expireVariant(name, attr); });
    }

    function configuredSource() {
        return String(CONFIG.cmpSource || 'auto').toLowerCase();
    }

    // Sources that report a CMP's state, which they also repeat on every page load.
    var CMP_SOURCES = [
        'cookiebot', 'onetrust', 'complianz', 'complianz-sync', 'cookieyes', 'wp-consent-api',
        'gcm-datalayer-update', 'gcm-datalayer-push', 'gcm-event'
    ];

    // Another source than the banner refused while this page was open, here or in another tab. `manual` is the
    // site's own deny() link: a visitor act, not a state a CMP repeats.
    var refusedOnThisPage = false;

    // The configured source decides. In `auto` neither the banner nor a detected CMP is configured. A banner grant
    // then yields to a refusal reported on this page, but not to one only found in storage: that can come from a
    // CMP the site removed or from the banner of an older version, and nothing else could ever lift it. A CMP
    // grant yields to a banner refusal.
    function undoesRefusal(state, source) {
        if (!state.marketing || !resolved || consentState.marketing) return false;
        var base = baseSource(authoritativeSource);
        if (source === 'plugin-banner') {
            if (configuredSource() === 'auto') return refusedOnThisPage;
            return authoritativeAt > 0 && base !== 'plugin-banner' && configuredSource() !== 'plugin';
        }
        return configuredSource() === 'auto' &&
            CMP_SOURCES.indexOf(source) !== -1 &&
            (resolvedBy === 'plugin-cookie' || base === 'plugin-banner');
    }

    // Removing the banner cookie brings the banner back. Where consent is not required, a visitor who rejected on
    // the configured banner is not asked again.
    function keepsBannerAway(source) {
        if (baseSource(source) !== 'plugin-banner' || configuredSource() !== 'plugin' || !CONFIG.fallbackGranted) return false;
        var answer = readPluginCookie();
        return answer !== null && !answer.marketing;
    }

    function restoreDecision(entry) {
        authoritativeAt = entry.updatedAt;
        authoritativeSource = entry.source;
        // Without the prefix: `storage:` means another tab is reporting now.
        resolve(entry.state, baseSource(entry.source), true, false, entry.updatedAt);
    }

    // Applies a state nobody chose, only where nothing better exists. A stored one is restored as it was.
    function resolveDefault(state, source, updatedAt) {
        var normalized = normalizeConsent(state);
        if (authoritativeAt > 0 || (resolved && !(isDefaultState && consentState.marketing && !normalized.marketing))) return;

        // Another tab may have decided since this page loaded.
        var decision = readDecision();
        if (decision) {
            restoreDecision(decision);
            return;
        }
        var cookieState = readPluginCookie();
        if (cookieState !== null) {
            resolve(cookieState, 'plugin-cookie');
            return;
        }

        resolved = true;
        isDefaultState = true;
        consentState = normalized;
        resolvedBy = source;
        if (CONFIG.enabled !== false) writeServerCookie(updatedAt);
        dispatchResolved();
    }

    function resolve(nextConsent, source, force, persistDecision, decisionAt) {
        var nextSource = String(source || 'unknown');
        var normalized = normalizeConsent(nextConsent);
        var nextAt = Number(decisionAt || Date.now());

        // Plugin cookies are only a legacy fallback. They must never overwrite
        // a decision already made by a CMP or another tab.
        if (nextSource === 'plugin-cookie' && (authoritativeAt > 0 || (SHARED_COOKIE && normalized.marketing))) {
            return;
        }
        if (undoesRefusal(normalized, nextSource)) {
            // PHP reads the banner cookie first, so a grant that was not accepted may not stay in it.
            if (nextSource === 'plugin-banner') {
                if (SHARED_COOKIE) writeServerCookie(authoritativeAt);
                else clearPluginCookie();
            }
            return;
        }
        var fromOtherTab = nextSource.indexOf('storage:') === 0;
        if (fromOtherTab && nextAt < authoritativeAt) {
            return;
        }
        if (
            !normalized.marketing &&
            (fromOtherTab || persistDecision !== false) &&
            ['plugin-banner', 'plugin-cookie', 'manual'].indexOf(baseSource(nextSource)) === -1
        ) {
            refusedOnThisPage = true;
        }
        // Without `force` a source only fills in for a default or the plugin cookie.
        if (resolved && !force && authoritativeAt > 0) {
            return;
        }
        // PHP reads the banner cookie first, and the next page would restore it: an old refusal there would hide
        // this decision.
        if (normalized.marketing && persistDecision !== false && nextSource !== 'plugin-banner' && nextSource !== 'plugin-cookie') {
            var bannerAnswer = readPluginCookie();
            if (bannerAnswer !== null && !bannerAnswer.marketing) clearPluginCookie();
        }
        if (
            resolved &&
            consentState.marketing === normalized.marketing &&
            consentState.analytics === normalized.analytics &&
            resolvedBy === nextSource
        ) {
            return;
        }

        var isPluginFallback = nextSource === 'plugin-cookie';
        var shouldPersist = CONFIG.enabled !== false && persistDecision !== false && !isPluginFallback && !fromOtherTab;
        resolved = true;
        isDefaultState = false;
        consentState = normalized;
        resolvedBy = nextSource;
        if (consentState.marketing) refusedOnThisPage = false;
        if (shouldPersist) {
            authoritativeAt = nextAt;
            authoritativeSource = nextSource;
            persistCanonical(consentState, nextSource, authoritativeAt);
        } else if (fromOtherTab) {
            authoritativeAt = Math.max(authoritativeAt, nextAt);
            authoritativeSource = nextSource;
        }
        if (CONFIG.enabled !== false && !isPluginFallback) {
            writeServerCookie(authoritativeAt);
            if (!consentState.marketing && !keepsBannerAway(nextSource)) {
                clearPluginCookie();
            }
        }
        dispatchResolved();
    }

    function parseConsentToken(rawValue) {
        var value = String(rawValue || '').trim();
        if (!value) return null;

        var lowered = value.toLowerCase();
        if (lowered === 'granted' || lowered === '1' || lowered === 'true' || lowered === 'yes') {
            return normalizeConsent(true);
        }
        if (lowered === 'denied' || lowered === '0' || lowered === 'false' || lowered === 'no') {
            return normalizeConsent(false);
        }

        // Backward compatibility: ct_consent stored as JSON object.
        try {
            var parsed = JSON.parse(value);
            if (typeof parsed === 'boolean') return normalizeConsent(parsed);
            if (parsed && typeof parsed === 'object') {
                return normalizeConsent(parsed);
            }
        } catch (e) {
            // no-op
        }

        return null;
    }

    function readCookie(name) {
        var nameEq = String(name) + '=';
        var parts = String(document.cookie || '').split(';');
        for (var i = 0; i < parts.length; i++) {
            var part = parts[i].trim();
            if (part.indexOf(nameEq) === 0) {
                var raw = part.substring(nameEq.length);
                try {
                    return decodeURIComponent(raw);
                } catch (e) {
                    return raw;
                }
            }
        }
        return '';
    }

    function readPluginCookie() {
        if (SHARED_COOKIE) {
            // Only the banner writes this cookie without a source, and a grant there may be an old default.
            var shared = readServerCookie();
            return shared && shared.source === 'server-cookie' && !shared.state.marketing ? shared.state : null;
        }
        var raw = readCookie(CONFIG.cookieName || 'ct_consent');
        if (!raw) return null;
        return parseConsentToken(raw);
    }

    function bindStorageListener() {
        if (!window.addEventListener) return;
        window.addEventListener('storage', function (event) {
            if (!event || event.key !== getCanonicalStorageKey() || !event.newValue) return;
            var canonical = parseCanonical(event.newValue);
            if (!canonical) return;
            // Only decisions cross tabs. Every tab works out its own default.
            if (!isDecision(canonical.state, canonical.source)) return;
            resolve(canonical.state, 'storage:' + baseSource(canonical.source), true, false, canonical.updatedAt);
        });
    }

    // Cookiebot, OneTrust and Complianz are connected when they are on the page, or when the site chose them
    // (`configured`): a chosen CMP may load after this script.
    function tryCookiebot(configured) {
        if (typeof window.Cookiebot === 'undefined' && !configured) {
            return false;
        }

        function readState() {
            var cb = window.Cookiebot;
            if (cb && cb.consent) {
                resolve({
                    analytics: !!cb.consent.statistics,
                    marketing: !!cb.consent.marketing
                }, 'cookiebot', true);
            } else {
                resolve(false, 'cookiebot');
            }
        }

        if (window.Cookiebot && window.Cookiebot.hasResponse) {
            readState();
        }

        // Stay subscribed: visitors can change or withdraw consent in-page
        // (Cookiebot renew dialog). resolve() ignores unchanged decisions.
        ['CookiebotOnConsentReady', 'CookiebotOnAccept', 'CookiebotOnDecline'].forEach(function (type) {
            window.addEventListener(type, readState);
        });

        return true;
    }

    // OneTrust groups can be active before the visitor clicks. That is the site's OneTrust policy and it counts.
    function tryOneTrust(configured) {
        if (typeof window.OneTrust === 'undefined' && typeof window.OptanonWrapper === 'undefined' && !configured) {
            return false;
        }

        function readState() {
            var groups = String(window.OnetrustActiveGroups || '');
            resolve({
                analytics: groups.indexOf('C0002') !== -1,
                marketing: groups.indexOf('C0004') !== -1
            }, 'onetrust', true);
        }

        var originalWrapper = window.OptanonWrapper;
        window.OptanonWrapper = function () {
            if (typeof originalWrapper === 'function') {
                originalWrapper();
            }
            readState();
        };

        if (window.OnetrustActiveGroups) {
            readState();
        }

        return true;
    }

    function tryComplianz(configured) {
        if (typeof window.complianz === 'undefined' && !configured) {
            return false;
        }

        // Complianz 6+ sends accepted categories as event.detail.categories and
        // exposes cmplz_has_consent(); the flat detail shape is a legacy fallback.
        function readState(e) {
            var detail = (e && e.detail) || {};
            if (typeof window.cmplz_has_consent === 'function') {
                resolve({
                    analytics: !!window.cmplz_has_consent('statistics'),
                    marketing: !!window.cmplz_has_consent('marketing')
                }, 'complianz', true);
                return;
            }
            if (Array.isArray(detail.categories)) {
                resolve({
                    analytics: detail.categories.indexOf('statistics') !== -1,
                    marketing: detail.categories.indexOf('marketing') !== -1
                }, 'complianz', true);
                return;
            }
            resolve({ analytics: !!detail.statistics, marketing: !!detail.marketing }, 'complianz', true);
        }

        document.addEventListener('cmplz_fire_categories', readState);
        document.addEventListener('cmplz_status_change', readState);

        if (window.complianz && window.complianz.consent_data) {
            resolve({
                analytics: !!window.complianz.consent_data.statistics,
                marketing: !!window.complianz.consent_data.marketing
            }, 'complianz-sync', true);
        }

        return true;
    }

    // CookieYes (cookie-law-info 3.x). getCkyConsent() returns { categories: { advertisement,
    // analytics, ... }, isUserActionCompleted }. CookieYes also fires cookieyes_consent_update
    // on page load with the law's default state, before the visitor acts, so state counts only
    // once isUserActionCompleted is true (like Cookiebot.hasResponse). The listener is bound
    // even when CookieYes has not loaded yet: its script may run after this one.
    function tryCookieYes() {
        function readState() {
            if (typeof window.getCkyConsent !== 'function') return;
            var consent;
            try {
                consent = window.getCkyConsent();
            } catch (e) {
                return;
            }
            if (!consent || !consent.isUserActionCompleted) return;
            var categories = consent.categories || {};
            resolve({
                analytics: !!categories.analytics,
                marketing: !!categories.advertisement
            }, 'cookieyes', true);
        }

        document.addEventListener('cookieyes_consent_update', readState);
        readState();

        return typeof window.getCkyConsent === 'function';
    }

    // WP Consent API (wp-consent-api 2.x). Category consent lives in `<prefix>_<category>`
    // cookies set to `allow` or `deny`; wp_set_consent() writes the cookie, then fires
    // wp_listen_for_consent_change. wp_has_consent() is not used: it returns true when no
    // consent type is set or in opt-out mode before any choice, which is not a decision.
    // ClickTrail registers its storage as the `ClickTrail` service (Wp_Consent_Api_Cookies::SERVICE).
    // An explicit service decision in `<prefix>_consented_services` ({"ClickTrail": true|false},
    // written by wp_set_service_consent(), which then fires wp_consent_api_status_change_service)
    // sets both signals and wins over the categories in both directions, as the API's own
    // wp_has_service_consent() does. That function is not called because without an explicit value
    // it falls back to wp_has_consent(); the category cookies are read directly instead.
    var WP_CONSENT_SERVICE = 'ClickTrail';

    function tryWpConsentApi() {
        function prefix() {
            var api = window.consent_api;
            return String((api && api.cookie_prefix) || 'wp_consent');
        }

        // Explicit service value, or null. PHP's setcookie() URL-encodes the JSON and readCookie()
        // decodes it, so PHP- and JS-set cookies parse alike; malformed JSON is no decision.
        function serviceDecision() {
            var raw = readCookie(prefix() + '_consented_services');
            if (!raw) return null;
            try {
                var services = JSON.parse(raw);
                if (services && typeof services === 'object' && Object.prototype.hasOwnProperty.call(services, WP_CONSENT_SERVICE)) {
                    var value = services[WP_CONSENT_SERVICE];
                    return typeof value === 'boolean' ? value : null;
                }
            } catch (e) {
                // no-op
            }
            return null;
        }

        function resolveService(granted) {
            resolve({ analytics: granted, marketing: granted }, 'wp-consent-api', true);
        }

        function readState() {
            var service = serviceDecision();
            if (service !== null) {
                resolveService(service);
                return;
            }

            var marketing = readCookie(prefix() + '_marketing');
            if (marketing !== 'allow' && marketing !== 'deny') return;
            resolve({
                analytics: readCookie(prefix() + '_statistics') === 'allow',
                marketing: marketing === 'allow'
            }, 'wp-consent-api', true);
        }

        function onServiceChange(event) {
            var detail = event && event.detail;
            if (!detail || detail.service !== WP_CONSENT_SERVICE) return;
            if (typeof detail.value === 'boolean') {
                resolveService(detail.value);
                return;
            }
            readState();
        }

        document.addEventListener('wp_listen_for_consent_change', readState);
        document.addEventListener('wp_consent_api_status_change_service', onServiceChange);
        readState();

        return typeof window.wp_has_consent === 'function' || typeof window.consent_api !== 'undefined';
    }

    // Consent values of a dataLayer entry: gtag('consent', <command>, {...}) or an event-shaped push.
    function readGcmEntry(entry) {
        if (!entry || typeof entry !== 'object') return null;
        if (entry[0] === 'consent' || entry.event === 'consent') {
            if (!entry[2] || typeof entry[2] !== 'object') return null;
            return { isDefault: entry[1] === 'default', values: entry[2] };
        }
        return entry.event === 'consent_update' ? { isDefault: false, values: entry } : null;
    }

    function tryGoogleConsentMode() {
        window.dataLayer = window.dataLayer || [];
        var dl = window.dataLayer;
        var targetKey = String(CONFIG.gtmConsentKey || 'analytics_storage');

        // `update` commands are the CMP's decision; a later one replaces the keys it names. A `default` command is
        // the state before anyone chose. The browser does not know the visitor's region, so `region` is not used.
        function readState(entries) {
            var updated = {};
            var firstDefault = null;
            var deniedByDefault = false;
            for (var i = 0; i < entries.length; i++) {
                var command = readGcmEntry(entries[i]);
                if (!command) continue;
                var named = [targetKey, 'ad_storage'].filter(function (key) {
                    return typeof command.values[key] !== 'undefined';
                });
                if (!named.length) continue;
                if (!command.isDefault) {
                    named.forEach(function (key) { updated[key] = command.values[key] === 'granted'; });
                    continue;
                }
                firstDefault = firstDefault || {
                    analytics: command.values[targetKey] === 'granted',
                    marketing: command.values.ad_storage === 'granted'
                };
                deniedByDefault = deniedByDefault || named.some(function (key) { return command.values[key] !== 'granted'; });
            }
            return {
                decision: Object.keys(updated).length ? { analytics: updated[targetKey] === true, marketing: updated.ad_storage === true } : null,
                firstDefault: firstDefault,
                deniedByDefault: deniedByDefault
            };
        }

        var initial = readState(dl);
        if (initial.decision) {
            // Pages repeat this command on load, so a grant may not undo another source's stored refusal.
            var force = configuredSource() === 'gtm' || !initial.decision.marketing || baseSource(authoritativeSource).indexOf('gcm-') === 0;
            resolve(initial.decision, 'gcm-datalayer-update', force);
        } else if (CONFIG.fallbackGranted && initial.firstDefault) {
            // Consent is not required here: the first default is the site's own answer for a visitor who has not
            // chosen. A later one for some regions does not deny everyone.
            resolveDefault(initial.firstDefault, initial.firstDefault.marketing ? 'mode-default-granted' : 'gcm-default-denied');
        } else if (initial.deniedByDefault) {
            // Consent is required: any denied default is a refusal, and a granted one is nothing.
            resolveDefault(false, 'gcm-default-denied');
        }

        // Optional bridge from external code (for custom integrations).
        document.addEventListener('ct:gtmConsentUpdate', function (e) {
            var detail = e && e.detail ? e.detail : {};
            // The ClickTrail banner reports its answer through update(), with its own rank.
            if (detail.ct_source === 'clicktrail-banner') return;
            if (typeof detail[targetKey] !== 'undefined' || typeof detail.ad_storage !== 'undefined') {
                resolve({
                    analytics: detail[targetKey] === 'granted',
                    marketing: detail.ad_storage === 'granted'
                }, 'gcm-event', true);
            }
        });

        // Official GTM hook pattern: dataLayer function callbacks.
        dl.push(function () {
            var self = this;
            if (!self) return;

            var state = readState([self]);
            if (state.decision) {
                resolve(state.decision, 'gcm-datalayer-push', true);
            }
        });
    }

    function startTimeoutFallback() {
        var timeout = Number(CONFIG.timeout);
        if (!Number.isFinite(timeout) || timeout <= 0) {
            timeout = 3000;
        }
        var fallbackGranted = !!CONFIG.fallbackGranted;

        window.setTimeout(function () {
            if (!resolved) {
                resolveDefault(fallbackGranted, fallbackGranted ? 'timeout-fallback-granted' : 'timeout-fallback-denied');
            }
        }, timeout);
    }

    function autoDetect() {
        if (CONFIG.enabled === false) {
            resolve(true, 'mode-disabled');
            return;
        }

        var source = configuredSource();
        var decision = readDecision();
        var cookieState = readPluginCookie();
        var storedDefault = readStoredDefault();
        // Older versions could drop the banner's refusal, after a default denial or a grant, and leave it only in
        // the banner cookie. That cookie keeps the banner away.
        var bannerRefused = cookieState !== null && !cookieState.marketing && (source === 'auto' || source === 'plugin');
        var droppedRefusal = bannerRefused && decision && decision.state.marketing;
        var droppedAfterDefault = bannerRefused && !decision && storedDefault && !storedDefault.state.marketing;
        if (droppedAfterDefault || (droppedRefusal && source === 'auto')) {
            // Record it as if it had not been dropped, so that the banner is there to change it.
            resolve(cookieState, 'plugin-banner', true);
        } else if (decision && !droppedRefusal) {
            restoreDecision(decision);
        } else if (cookieState !== null) {
            // Stands in until the configured CMP reports its own decision.
            resolve(cookieState, 'plugin-cookie');
        } else if (storedDefault) {
            resolveDefault(storedDefault.state, storedDefault.source, storedDefault.updatedAt);
        }

        if (source === 'plugin') {
            if (CONFIG.fallbackGranted) {
                resolveDefault(true, 'mode-default-granted');
                return;
            }
            startTimeoutFallback();
            return;
        }
        if (source === 'custom') {
            if (CONFIG.fallbackGranted) {
                resolveDefault(true, 'mode-default-granted');
                return;
            }
            startTimeoutFallback();
            return;
        }
        if (source === 'cookiebot') {
            tryCookiebot(true);
            startTimeoutFallback();
            return;
        }
        if (source === 'onetrust') {
            tryOneTrust(true);
            startTimeoutFallback();
            return;
        }
        if (source === 'complianz') {
            tryComplianz(true);
            startTimeoutFallback();
            return;
        }
        if (source === 'gtm') {
            tryGoogleConsentMode();
            startTimeoutFallback();
            return;
        }
        if (source === 'cookieyes') {
            tryCookieYes();
            startTimeoutFallback();
            return;
        }
        if (source === 'wp_consent_api') {
            tryWpConsentApi();
            startTimeoutFallback();
            return;
        }

        // Auto detect mode.
        if (tryCookiebot()) {
            startTimeoutFallback();
            return;
        }
        if (tryOneTrust()) {
            startTimeoutFallback();
            return;
        }
        if (tryComplianz()) {
            startTimeoutFallback();
            return;
        }
        // CookieYes and WP Consent API may load after this script, so both listeners stay bound
        // unless CookieYes is already here (it also feeds WP Consent API, which would repeat it).
        if (!tryCookieYes()) {
            tryWpConsentApi();
        }
        tryGoogleConsentMode();
        startTimeoutFallback();
    }

    bindStorageListener();

    window.ClickTrailConsent = {
        isGranted: function () {
            return !!(resolved && consentState.marketing);
        },
        isResolved: function () {
            return !!resolved;
        },
        getState: function () {
            return {
                resolved: !!resolved,
                granted: !!consentState.marketing,
                marketing: !!consentState.marketing,
                analytics: !!consentState.analytics,
                source: resolvedBy
            };
        },
        update: function (preferences, source) {
            resolve(preferences, source || 'manual', true);
        },
        grant: function (source) {
            resolve(true, source || 'manual', true);
        },
        deny: function (source) {
            resolve(false, source || 'manual', true);
        }
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', autoDetect, { once: true });
    } else {
        autoDetect();
    }

})(window, document);
