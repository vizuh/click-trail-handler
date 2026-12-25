(function () {
    'use strict';

    const CONFIG = window.clicutcl_config || {
        cookieName: 'attribution',
        cookieDays: 90,
        consentCookieName: 'ct_consent',
        requireConsent: true
    };
    const DEBUG_ENABLED = !!CONFIG.debug;
    const STORAGE_ENVELOPE_VERSION = 1;
    const PENDING_SS_KEY = 'ct_pending_v1';
    const MAX_COOKIE_VALUE_BYTES = 3800;
    // Click IDs and the `fbc` built from one: a cut ID no longer matches the click, and Meta's pass
    // 128 characters. Same cap as Attribution_Provider::sanitize() in PHP.
    const CLICK_ID_MAX_LENGTH = 255;
    const TOKEN_MAX_LENGTH = 2048;
    const TOUCH_QUERY_FIELD_MAP = Object.freeze({
        utm_source: 'source',
        utm_medium: 'medium',
        utm_campaign: 'campaign',
        utm_term: 'term',
        utm_content: 'content',
        utm_id: 'utm_id',
        utm_source_platform: 'utm_source_platform',
        utm_creative_format: 'utm_creative_format',
        utm_marketing_tactic: 'utm_marketing_tactic'
    });
    const TOUCH_QUERY_KEYS = Object.keys(TOUCH_QUERY_FIELD_MAP);
    const TOUCH_FIELD_KEYS = Array.from(new Set(Object.values(TOUCH_QUERY_FIELD_MAP)));
    const CLICK_ID_KEYS = [
        'gclid', 'fbclid', 'msclkid', 'ttclid', 'wbraid', 'gbraid',
        'twclid', 'li_fat_id', 'sccid', 'epik',
        'rdt_cid', 'pin_cid', 'snap_cid', 'mc_cid', 'mc_eid', 'dclid',
        // Paid markers (#231): captured like click IDs, never selected (not in D3_CLICK_ID_KEYS).
        'gad_source', 'gad_campaignid', 'oppref'
    ];
    const CLICK_ID_SIGNAL_KEYS = CLICK_ID_KEYS.concat(['sc_click_id']);
    // D3 (clicktrail-js ruling): ad click IDs that enter the selection audit, in engine order.
    // Extras such as mc_eid (Mailchimp) or rdt_cid are captured but never selected.
    const D3_CLICK_ID_KEYS = ['gclid', 'wbraid', 'gbraid', 'fbclid', 'ttclid', 'msclkid', 'twclid', 'li_fat_id', 'sccid', 'epik'];
    const CLICK_ID_HISTORY_KEY = 'click_id_history';
    const CLICK_ID_HISTORY_LIMIT = 50;
    const BROWSER_IDENTIFIER_KEYS = [
        'fbc', 'fbp', 'ttp', 'li_gc', 'ga_client_id', 'ga_session_id', 'ga_session_number'
    ];
    // dataLayer push shape (clicktrail-js DATALAYER_VERSION 2.0.0). The Google tag (gtag.js / GA4)
    // reads these flat keys as its own fields: a GA4 Event tag mapping `session_id` replaces the
    // `_ga_<property>` session and splits sessions. They are pushed as `ct_<name>` instead. Kept
    // in step with RESERVED_GOOGLE_TAG_FIELDS in clicutcl-events.js.
    const RESERVED_GOOGLE_TAG_FIELDS = Object.freeze([
        'session_id', 'client_id', 'user_id', 'session_number',
        'engagement_time_msec', 'timestamp_micros', 'page_location', 'page_referrer'
    ]);
    const DATALAYER_RESERVED_PREFIX = 'ct_';
    const DATALAYER_PAGE_VIEW_EVENT = 'ct_page_view';
    const DATALAYER_VERSION = '2.0.0';
    const CLICK_ID_ALIASES = {
        gclid: ['gclid'],
        fbclid: ['fbclid'],
        msclkid: ['msclkid'],
        ttclid: ['ttclid'],
        wbraid: ['wbraid'],
        gbraid: ['gbraid'],
        twclid: ['twclid'],
        li_fat_id: ['li_fat_id'],
        sccid: ['sccid', 'sc_click_id'],
        epik: ['epik'],
        rdt_cid: ['rdt_cid'],
        pin_cid: ['pin_cid'],
        snap_cid: ['snap_cid'],
        mc_cid: ['mc_cid'],
        mc_eid: ['mc_eid'],
        dclid: ['dclid']
    };
    const ATTRIBUTION_KEY_ALIASES = {
        _fbc: 'fbc',
        _fbp: 'fbp',
        _ttp: 'ttp',
        sc_click_id: 'sccid',
        ft_sc_click_id: 'ft_sccid',
        lt_sc_click_id: 'lt_sccid',
        first_touch_timestamp: 'ft_touch_timestamp',
        last_touch_timestamp: 'lt_touch_timestamp',
        first_landing_page: 'ft_landing_page',
        last_landing_page: 'lt_landing_page'
    };
    const SEARCH_REFERRER_RULES = Object.freeze([
        { source: 'google', labels: ['google'] },
        { source: 'bing', domains: ['bing.com'] },
        { source: 'yahoo', labels: ['yahoo'] },
        { source: 'duckduckgo', domains: ['duckduckgo.com'] },
        { source: 'ecosia', domains: ['ecosia.org'] },
        { source: 'yandex', labels: ['yandex'] },
        { source: 'baidu', domains: ['baidu.com'] }
    ]);
    const SOCIAL_REFERRER_RULES = Object.freeze([
        { source: 'facebook', domains: ['facebook.com'] },
        { source: 'instagram', domains: ['instagram.com'] },
        { source: 'linkedin', domains: ['linkedin.com', 'lnkd.in'] },
        { source: 'twitter', domains: ['twitter.com', 't.co', 'x.com'] },
        { source: 'reddit', domains: ['reddit.com'] },
        { source: 'pinterest', domains: ['pinterest.com'] },
        { source: 'youtube', domains: ['youtube.com', 'youtu.be'] },
        { source: 'tiktok', domains: ['tiktok.com'] }
    ]);

    function sanitizeKey(key) {
        if (key === null || key === undefined) return '';
        const cleaned = String(key).toLowerCase().replace(/[^a-z0-9_]/g, '');
        return cleaned.slice(0, 64);
    }

    function canonicalizeAttributionKey(key) {
        const cleaned = sanitizeKey(key);
        if (!cleaned) return '';
        return ATTRIBUTION_KEY_ALIASES[cleaned] || cleaned;
    }

    function sanitizeValue(value, maxLen = 256) {
        if (value === null || value === undefined) return '';
        let s = String(value);
        s = s.replace(/[\u0000-\u001F\u007F]/g, ' ').trim();
        if (!s) return '';
        // Reject unsubstituted ad-platform dynamic parameter macros, e.g.
        // Facebook {{campaign.name}}, {{adset.name}}, {{ad.name}}, etc.
        // These appear literally in URLs when not served through the ad platform.
        if (/^\{\{.+\}\}$/.test(s)) return '';
        if (s.length > maxLen) s = s.slice(0, maxLen);
        return s;
    }

    // Sensitive query keys (#232): removed from every stored landing page and referrer.
    // Default mirrors Attribution_Provider::SENSITIVE_QUERY_KEYS; PHP localizes the filtered list.
    const DEFAULT_SENSITIVE_QUERY_KEYS = [
        'email', 'e-mail', 'mail', 'phone', 'tel', 'mobile', 'token', 'access_token', 'id_token',
        'auth', 'password', 'pass', 'pwd', 'secret', 'key', 'api_key', 'apikey', 'code', 'otp',
        'session', 'sessionid', 'sid', 'signature', 'sig', 'nonce', 'ssn', 'card', 'iban'
    ];
    const SENSITIVE_QUERY_KEYS = (Array.isArray(CONFIG.sensitiveQueryKeys) ? CONFIG.sensitiveQueryKeys : DEFAULT_SENSITIVE_QUERY_KEYS)
        .map((word) => String(word || '').trim().toLowerCase())
        .filter(Boolean);

    const URL_VALUE_KEYS = ['ft_landing_page', 'lt_landing_page', 'ft_referrer', 'lt_referrer'];

    function isSensitiveQueryKey(rawKey) {
        let key = String(rawKey || '');
        try {
            key = decodeURIComponent(key.replace(/\+/g, ' '));
        } catch (e) {}
        key = key.trim().toLowerCase();
        if (!key || key.indexOf('utm_') === 0 || CLICK_ID_SIGNAL_KEYS.indexOf(key) !== -1) return false;
        return SENSITIVE_QUERY_KEYS.some((word) => key === word || key.endsWith('_' + word));
    }

    // Drops sensitive parameters and the fragment. Kept parameters keep their order and raw encoding.
    function redactSensitiveQuery(rawUrl) {
        let url = String(rawUrl === null || rawUrl === undefined ? '' : rawUrl);
        const hashAt = url.indexOf('#');
        if (hashAt !== -1) url = url.slice(0, hashAt);
        const queryAt = url.indexOf('?');
        if (queryAt === -1) return url;
        const kept = url.slice(queryAt + 1).split('&').filter((pair) => !isSensitiveQueryKey(pair.split('=')[0]));
        return url.slice(0, queryAt) + (kept.length ? '?' + kept.join('&') : '');
    }

    // Diagnostics are names and counts only, never cookie values. Each code is reported once
    // per page load as a `ct:diagnostic` document event (and in the console when debugging).
    const reportedDiagnostics = {};
    function reportDiagnostic(code, level, message, context) {
        if (reportedDiagnostics[code]) return;
        reportedDiagnostics[code] = true;
        if (DEBUG_ENABLED) {
            console.warn('[ClickTrail] ' + code + ': ' + message, context || {});
        }
        try {
            document.dispatchEvent(new CustomEvent('ct:diagnostic', {
                detail: { code: code, level: level, message: message, context: context || {} }
            }));
        } catch (e) { }
    }

    // Build one dataLayer push from an event object: Google tag field names are renamed to
    // `ct_<name>` (the renamed value wins over a same-named caller key), the canonical page_view
    // is pushed as `ct_page_view`, and the push is stamped with the shape version.
    function toDataLayerPush(event) {
        const push = Object.assign({}, event);
        RESERVED_GOOGLE_TAG_FIELDS.forEach((key) => {
            if (!Object.prototype.hasOwnProperty.call(push, key)) return;
            push[DATALAYER_RESERVED_PREFIX + key] = push[key];
            delete push[key];
        });
        if (push.event === 'page_view') push.event = DATALAYER_PAGE_VIEW_EVENT;
        push.datalayer_version = DATALAYER_VERSION;
        return push;
    }

    function escapeRegExp(value) {
        return String(value || '').replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    }

    function sanitizeAttributionData(input) {
        if (!input || typeof input !== 'object') return {};
        const out = {};
        Object.keys(input).forEach((rawKey) => {
            const rawSanitizedKey = sanitizeKey(rawKey);
            const key = canonicalizeAttributionKey(rawKey);
            if (!key) return;

            if (key !== rawSanitizedKey && Object.prototype.hasOwnProperty.call(out, key)) {
                return;
            }

            const rawValue = input[rawKey];
            if (key === CLICK_ID_HISTORY_KEY) {
                const history = sanitizeClickIdHistory(rawValue);
                if (history.length) out[key] = JSON.stringify(history);
                return;
            }
            if (typeof rawValue === 'boolean') {
                out[key] = rawValue;
                return;
            }
            if (typeof rawValue === 'number' && Number.isFinite(rawValue)) {
                out[key] = rawValue;
                return;
            }
            if (typeof rawValue === 'string' || typeof rawValue === 'number') {
                // Values written by older versions may still carry a raw query string.
                const v = sanitizeValue(URL_VALUE_KEYS.indexOf(key) !== -1 ? redactSensitiveQuery(rawValue) : rawValue, 256);
                if (v !== '') out[key] = v;
            }
        });
        return out;
    }

    // I-1: detect admin QA mode by reading the `clicutcl_admin_qa` cookie set
    // server-side at WP `init` for logged-in admins. Cached at module scope on
    // first call so getData/saveData stay symmetric and cheap. Cookie value `1`
    // = QA mode on. The cookie's 1-hour TTL self-clears after admin logout.
    let _adminQaCache = null;
    function isAdminQaMode() {
        if (_adminQaCache !== null) return _adminQaCache;
        const match = document.cookie.match(/(?:^|;\s*)clicutcl_admin_qa=([^;]+)/);
        _adminQaCache = !!(match && match[1] === '1');
        return _adminQaCache;
    }

    function getConsentCookieName() {
        const configured = String(
            CONFIG.consentCookieName ||
            (window.ctConsentBridgeConfig && window.ctConsentBridgeConfig.cookieName) ||
            'ct_consent'
        ).toLowerCase().replace(/[^a-z0-9_-]/g, '');
        return configured || 'ct_consent';
    }

    function getRetentionMs() {
        const days = Number(CONFIG.cookieDays);
        if (!Number.isFinite(days) || days <= 0) return 0;
        return days * 24 * 60 * 60 * 1000;
    }

    function pickClickId(raw, key) {
        if (!raw || typeof raw !== 'object') return '';
        const aliases = CLICK_ID_ALIASES[key] || [key];

        // Last touch wins: the top-level copy mirrors the latest click, never freezes the first one.
        const prefixes = ['lt_', '', 'ft_'];
        for (let p = 0; p < prefixes.length; p++) {
            for (let i = 0; i < aliases.length; i++) {
                const value = raw[prefixes[p] + aliases[i]];
                if (value) return value;
            }
        }

        return '';
    }

    // Entries are {k, v, t}; malformed history is dropped, never fatal (D3).
    function sanitizeClickIdHistory(raw) {
        let parsed = raw;
        if (typeof raw === 'string') {
            try { parsed = JSON.parse(raw); } catch (e) { return []; }
        }
        if (!Array.isArray(parsed)) return [];
        return parsed
            .filter((e) => e && D3_CLICK_ID_KEYS.includes(e.k) && sanitizeValue(e.v, CLICK_ID_MAX_LENGTH))
            .map((e) => ({ k: e.k, v: sanitizeValue(e.v, CLICK_ID_MAX_LENGTH), t: sanitizeValue(e.t, 40) }))
            .slice(-CLICK_ID_HISTORY_LIMIT);
    }

    // D3 audit: append this touch's click IDs to history and select the newest valid one.
    function applyClickIdSelection(data, fields, timestamp) {
        const captured = D3_CLICK_ID_KEYS.filter((k) => fields[k]).map((k) => ({ k: k, v: String(fields[k]), t: timestamp }));
        const history = sanitizeClickIdHistory(data[CLICK_ID_HISTORY_KEY]).concat(captured).slice(-CLICK_ID_HISTORY_LIMIT);
        if (history.length) data[CLICK_ID_HISTORY_KEY] = JSON.stringify(history);

        const newest = history[history.length - 1];
        if (!newest) return;
        const previous = data.attribution_selected_click_id;
        if (!previous) {
            data.attribution_selected_click_id = newest.v;
            data.attribution_selected_click_id_reason = 'newest_valid';
        } else if (previous !== newest.v) {
            data.attribution_selected_click_id = newest.v;
            data.attribution_selected_click_id_reason = 'newest_valid_superseded_previous';
        } else if (captured.length) {
            data.attribution_selected_click_id_reason = 'newest_valid';
        }
    }

    // Key of the selected click ID; top-level IDs are per-platform newest, so the match is unique.
    function selectedClickIdKey(data) {
        const selected = data && data.attribution_selected_click_id;
        if (!selected) return '';
        return D3_CLICK_ID_KEYS.find((k) => data[k] === selected) || '';
    }

    // Consent state from the bridge, else the consent cookie; null when nothing is decided.
    function readConsent() {
        const bridge = window.ClickTrailConsent;
        if (
            bridge &&
            typeof bridge.isResolved === 'function' &&
            typeof bridge.isGranted === 'function' &&
            bridge.isResolved()
        ) {
            const state = typeof bridge.getState === 'function' ? bridge.getState() : null;
            const granted = !!bridge.isGranted();
            return {
                resolved: true,
                marketing: state && typeof state.marketing !== 'undefined' ? !!state.marketing : granted,
                analytics: state && typeof state.analytics !== 'undefined' ? !!state.analytics : granted
            };
        }

        try {
            const c = Store.getCookie(getConsentCookieName());
            if (!c) return null;

            // Tokens first: JSON.parse accepts `1` and `true`, which carry no `marketing` key.
            const lowered = String(c).trim().toLowerCase();
            if (lowered === 'granted' || lowered === '1' || lowered === 'true' || lowered === 'yes') {
                return { resolved: true, marketing: true, analytics: true };
            }
            if (lowered === 'denied' || lowered === '0' || lowered === 'false' || lowered === 'no') {
                return { resolved: true, marketing: false, analytics: false };
            }

            const parsed = JSON.parse(c);
            return {
                resolved: true,
                marketing: !!(parsed && parsed.marketing),
                analytics: !!(parsed && parsed.analytics)
            };
        } catch (e) {
            return null;
        }
    }

    // One rule for capture and page-time work (fields, links, WhatsApp): a resolved decision
    // wins; otherwise the requireConsent setting decides.
    function liveConsentAllows() {
        const consent = readConsent();
        if (consent && consent.resolved) return !!consent.marketing;
        return !(CONFIG.requireConsent === true || CONFIG.requireConsent === '1');
    }

    function withCanonicalClickIds(raw) {
        const out = Object.assign({}, raw || {});
        CLICK_ID_KEYS.forEach((key) => {
            const value = pickClickId(raw, key);
            if (value) out[key] = String(value);
        });
        return out;
    }

    function normalizeStoredAttribution(raw) {
        return sanitizeAttributionData(withCanonicalClickIds(raw || {}));
    }

    function getTouchStorageKey(queryKey, prefix) {
        const fieldKey = TOUCH_QUERY_FIELD_MAP[queryKey];
        if (!fieldKey) return '';
        return prefix + '_' + fieldKey;
    }

    function normalizeHostname(host) {
        return String(host || '')
            .trim()
            .toLowerCase()
            .replace(/\.+$/, '')
            .replace(/^www\./, '');
    }

    function parseUrlSafely(rawUrl, baseUrl) {
        try {
            return new URL(rawUrl, baseUrl || window.location.href);
        } catch (e) {
            return null;
        }
    }

    function areRelatedHosts(firstHost, secondHost) {
        const first = normalizeHostname(firstHost);
        const second = normalizeHostname(secondHost);

        if (!first || !second) return false;

        return first === second || first.endsWith('.' + second) || second.endsWith('.' + first);
    }

    function hostMatchesDomain(host, domain) {
        const normalizedHost = normalizeHostname(host);
        const normalizedDomain = normalizeHostname(domain);

        if (!normalizedHost || !normalizedDomain) return false;

        return normalizedHost === normalizedDomain || normalizedHost.endsWith('.' + normalizedDomain);
    }

    // Payment and hosted-checkout hosts (filter `clicutcl_ignored_referrer_hosts`).
    // A buyer returning from one of them is finishing a checkout, not arriving
    // from a new traffic source.
    const IGNORED_REFERRER_HOSTS = (Array.isArray(CONFIG.ignoredReferrerHosts) ? CONFIG.ignoredReferrerHosts : [])
        .map(normalizeHostname)
        .filter(Boolean);

    function isIgnoredReferrer(rawReferrer) {
        if (!rawReferrer || IGNORED_REFERRER_HOSTS.length === 0) return false;

        const referrerUrl = parseUrlSafely(rawReferrer, window.location.href);
        const referrerHost = referrerUrl ? normalizeHostname(referrerUrl.hostname) : '';

        return !!referrerHost && IGNORED_REFERRER_HOSTS.some((domain) => hostMatchesDomain(referrerHost, domain));
    }

    function hostMatchesLabel(host, label) {
        const normalizedHost = normalizeHostname(host);
        const normalizedLabel = sanitizeValue(label, 64).toLowerCase();

        if (!normalizedHost || !normalizedLabel) return false;

        return new RegExp('(^|\\.)' + escapeRegExp(normalizedLabel) + '\\.').test(normalizedHost);
    }

    function matchReferrerRule(host, rules) {
        const normalizedHost = normalizeHostname(host);

        if (!normalizedHost || !Array.isArray(rules)) {
            return null;
        }

        for (let i = 0; i < rules.length; i++) {
            const rule = rules[i];
            if (Array.isArray(rule.domains) && rule.domains.some((domain) => hostMatchesDomain(normalizedHost, domain))) {
                return rule;
            }
            if (Array.isArray(rule.labels) && rule.labels.some((label) => hostMatchesLabel(normalizedHost, label))) {
                return rule;
            }
        }

        return null;
    }

    function classifyReferrerHost(host) {
        const normalizedHost = normalizeHostname(host);
        if (!normalizedHost) return null;

        const searchRule = matchReferrerRule(normalizedHost, SEARCH_REFERRER_RULES);
        if (searchRule) {
            return {
                source: searchRule.source,
                medium: 'organic'
            };
        }

        const socialRule = matchReferrerRule(normalizedHost, SOCIAL_REFERRER_RULES);
        if (socialRule) {
            return {
                source: socialRule.source,
                medium: 'social'
            };
        }

        return {
            source: normalizedHost,
            medium: 'referral'
        };
    }

    // utm_medium values that mark a visit as PAID — keeps a visit classified as
    // paid even when the click ID was consent-stripped or never present. This
    // file is a reference mirror of the canonical Apointoo TS classifier
    // (apointoo-dashboard/src/shared/lib/channel-classify.ts `PAID_MEDIUMS`).
    var PAID_MEDIUMS = ['cpc', 'ppc', 'paid', 'paidsearch', 'paid_social'];

    // Map a paid visit's utm_source onto its ad-network label; coarse Paid
    // Social / Paid Search fallback so a paid visit never degrades to organic.
    // Mirror of the Apointoo TS `paidLabelFromSource()`.
    function paidLabelFromSource(source, medium) {
        if (['google', 'google ads', 'googleads', 'youtube', 'gdn'].indexOf(source) !== -1) return 'Google Ads';
        if (['bing', 'microsoft', 'msn'].indexOf(source) !== -1) return 'Microsoft Ads';
        if (['facebook', 'meta', 'instagram', 'fb', 'ig'].indexOf(source) !== -1) return 'Facebook Ads';
        if (source === 'linkedin') return 'LinkedIn Ads';
        if (['twitter', 'x'].indexOf(source) !== -1) return 'X Ads';
        if (source === 'reddit') return 'Reddit Ads';
        if (source === 'tiktok') return 'TikTok Ads';
        if (source === 'pinterest') return 'Pinterest Ads';
        if (['snapchat', 'snap'].indexOf(source) !== -1) return 'Snapchat Ads';
        return medium === 'paid_social' ? 'Paid Social' : 'Paid Search';
    }

    // AI assistants, matched by referrer host and, when the referrer is missing (app clicks often
    // send none), by utm_source (#246). utm_source matches when it is a listed host or a subdomain
    // of one (`chatgpt.com`), or one of the bare names. Bare names are only ones no other channel
    // uses: `meta` stays Facebook, `you` and `duck` are too generic. Keep this table, its order,
    // and Gf_Channel_Resolver::AI_ASSISTANTS identical. Order matters only for overlapping hosts.
    var AI_ASSISTANTS = [
        { label: 'ChatGPT', hosts: ['chatgpt.com', 'chat.openai.com'], sources: ['chatgpt'] },
        { label: 'Perplexity', hosts: ['perplexity.ai'], sources: ['perplexity'] },
        { label: 'Microsoft Copilot', hosts: ['copilot.microsoft.com'], sources: ['copilot'] },
        { label: 'Gemini', hosts: ['gemini.google.com'], sources: ['gemini'] },
        { label: 'Claude', hosts: ['claude.ai'], sources: ['claude'] },
        { label: 'Grok', hosts: ['grok.com'], sources: ['grok'] },
        { label: 'DeepSeek', hosts: ['deepseek.com'], sources: ['deepseek'] },
        { label: 'Meta AI', hosts: ['meta.ai'], sources: [] },
        { label: 'Mistral', hosts: ['chat.mistral.ai'], sources: ['mistral'] },
        { label: 'Poe', hosts: ['poe.com'], sources: ['poe'] },
        { label: 'You.com', hosts: ['you.com'], sources: [] },
        { label: 'Duck.ai', hosts: ['duck.ai'], sources: [] },
        { label: 'Phind', hosts: ['phind.com'], sources: ['phind'] }
    ];

    function aiLabelFromHost(host) {
        for (var i = 0; i < AI_ASSISTANTS.length; i++) {
            for (var j = 0; j < AI_ASSISTANTS[i].hosts.length; j++) {
                if (hostMatchesDomain(host, AI_ASSISTANTS[i].hosts[j])) return AI_ASSISTANTS[i].label;
            }
        }
        return '';
    }

    // utm_source is free text: accept `chatgpt.com`, `https://chatgpt.com/` or a bare name.
    function aiLabelFromSource(source) {
        var value = String(source || '').toLowerCase().trim()
            .replace(/^[a-z][a-z0-9+.-]*:\/\//, '').split(/[/?#]/)[0];
        if (!value) return '';
        for (var i = 0; i < AI_ASSISTANTS.length; i++) {
            if (AI_ASSISTANTS[i].sources.indexOf(value) !== -1) return AI_ASSISTANTS[i].label;
        }
        return value.indexOf('.') !== -1 ? aiLabelFromHost(value) : '';
    }

    function resolveChannelLabel(params, referrer) {
        // Paid click IDs — highest priority, checked before referrer
        if (params.gclid || params.gbraid || params.wbraid || params.gad_source) return 'Google Ads';
        if (params.msclkid) return 'Microsoft Ads';
        if (params.li_fat_id) return 'LinkedIn Ads';
        if (params.twclid) return 'X Ads';
        if (params.rdt_cid) return 'Reddit Ads';
        if (params.ttclid) return 'TikTok Ads';
        if (params.pin_cid || params.epik) return 'Pinterest Ads';
        if (params.snap_cid || params.sccid) return 'Snapchat Ads';
        if (params.dclid) return 'Display & Video 360';
        if (params.oppref) return 'ChatGPT Ads';

        // fbclid: Ads only when a paid medium is also present
        var med = sanitizeValue(params.utm_medium || '', 64).toLowerCase();
        if (params.fbclid && PAID_MEDIUMS.indexOf(med) !== -1) return 'Facebook Ads';

        // Email platform signals
        if (params.mc_cid || params.mc_eid) return 'Mailchimp';
        var utmSrc = sanitizeValue(params.utm_source || '', 64).toLowerCase();
        if (utmSrc === 'hubspot' || params.hs_cta) return 'HubSpot';
        if (utmSrc === 'pardot' || params.pi_u) return 'Salesforce Pardot';
        if (utmSrc === 'constantcontact') return 'Constant Contact';

        // Paid medium with no surviving click ID — classify by source before the
        // referrer block so a paid Google visit does not fall through to organic
        if (PAID_MEDIUMS.indexOf(med) !== -1) return paidLabelFromSource(utmSrc, med);

        // AI assistant named in utm_source: app clicks often arrive with no referrer
        var aiSourceLabel = aiLabelFromSource(utmSrc);
        if (aiSourceLabel) return aiSourceLabel;

        // Referrer-based classification
        var refUrl = parseUrlSafely(referrer);
        var refHost = refUrl ? normalizeHostname(refUrl.hostname) : '';

        if (refHost) {
            // AI assistants — before search engines so gemini.google.com does not match Google Organic
            var aiHostLabel = aiLabelFromHost(refHost);
            if (aiHostLabel) return aiHostLabel;
            if (hostMatchesDomain(refHost, 'bing.com') && refUrl.pathname && refUrl.pathname.startsWith('/chat')) {
                return 'Microsoft Copilot';
            }
            if (hostMatchesDomain(refHost, 'x.com') && refUrl.pathname && refUrl.pathname.startsWith('/i/grok')) {
                return 'Grok';
            }

            // Organic search
            if (hostMatchesLabel(refHost, 'google')) return 'Google Organic';
            if (hostMatchesDomain(refHost, 'bing.com')) return 'Bing Organic';
            if (hostMatchesLabel(refHost, 'yahoo')) return 'Yahoo';
            if (hostMatchesDomain(refHost, 'duckduckgo.com')) return 'DuckDuckGo';
            if (hostMatchesLabel(refHost, 'yandex')) return 'Yandex';

            // Organic social
            if (hostMatchesDomain(refHost, 'facebook.com') || hostMatchesDomain(refHost, 'fb.com')) return 'Facebook Organic';
            if (hostMatchesDomain(refHost, 'instagram.com')) return 'Instagram Organic';
            if (hostMatchesDomain(refHost, 'linkedin.com') || hostMatchesDomain(refHost, 'lnkd.in')) return 'LinkedIn Organic';
            if (hostMatchesDomain(refHost, 'twitter.com') || hostMatchesDomain(refHost, 't.co') ||
                hostMatchesDomain(refHost, 'x.com')) return 'X Organic';
            if (hostMatchesDomain(refHost, 'reddit.com')) return 'Reddit Organic';
            if (hostMatchesDomain(refHost, 'tiktok.com')) return 'TikTok Organic';
            if (hostMatchesDomain(refHost, 'pinterest.com')) return 'Pinterest Organic';
            if (hostMatchesDomain(refHost, 'snapchat.com')) return 'Snapchat Organic';
        }

        // fbclid without paid medium defaults to organic Facebook
        if (params.fbclid) return 'Facebook Organic';

        return 'Unknown';
    }

    function getExternalReferrerDetails(rawReferrer) {
        const referrerUrl = parseUrlSafely(rawReferrer, window.location.href);
        if (!referrerUrl || !/^https?:$/i.test(referrerUrl.protocol)) {
            return null;
        }

        const referrerHost = normalizeHostname(referrerUrl.hostname);
        const currentHost = normalizeHostname(window.location.hostname);

        if (!referrerHost || !currentHost || areRelatedHosts(referrerHost, currentHost)) {
            return null;
        }

        return {
            host: referrerHost,
            referrer: sanitizeValue(redactSensitiveQuery(referrerUrl.toString()), 256)
        };
    }

    // --- 1. STORE & UTILS ---
    const COOKIE_SCOPE_KEY = 'ct_cookie_scope';
    // Marker: the script has written the attribution cookie and the server has not yet re-issued it as an HTTP-set cookie (Safari ITP, #141).
    const COOKIE_REISSUE_KEY = 'ct_cookie_reissue';
    const COOKIE_REISSUE_RETRY_MS = 60 * 60 * 1000;
    const Store = {
        base64UrlEncode: function (str) {
            return btoa(unescape(encodeURIComponent(str)))
                .replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/g, "");
        },

        base64UrlDecode: function (str) {
            try {
                let s = String(str || '').replace(/-/g, '+').replace(/_/g, '/');
                while (s.length % 4) s += '=';
                return decodeURIComponent(escape(atob(s)));
            } catch (e) {
                return '';
            }
        },

        safeJsonParse: function (str) {
            try { return JSON.parse(str); } catch (e) { return null; }
        },

        getQueryParams: function () {
            const params = {};
            const queryString = window.location.search.substring(1);
            const regex = /([^&=]+)=([^&]*)/g;
            let m;
            while (m = regex.exec(queryString)) {
                let rawKey = '';
                let rawValue = '';
                try {
                    rawKey = decodeURIComponent(m[1] || '');
                    rawValue = decodeURIComponent(m[2] || '');
                } catch (e) {
                    continue;
                }
                const key = sanitizeKey(rawKey);
                // A signed cross-domain token is longer than any other value, and a cut one never verifies.
                const value = sanitizeValue(rawValue, key === sanitizeKey(CONFIG.tokenParam || 'ct_token') ? TOKEN_MAX_LENGTH : 256);
                if (key && value !== '') {
                    params[key] = value;
                }
            }
            return params;
        },

        getCookie: function (name) {
            const match = document.cookie.match(new RegExp("(^| )" + name + "=([^;]+)"));
            if (!match) return null;
            try {
                return decodeURIComponent(match[2]);
            } catch (e) {
                return null;
            }
        },

        cookieScopeReason: '',
        domainProbe: null,

        // A real browser refuses `domain=` on a public suffix (the suffix table cannot be complete), so
        // prove the domain is accepted with a throwaway cookie before any real cookie relies on it.
        probeDomain: function (domain) {
            const secureFlag = window.location.protocol === 'https:' ? '; Secure' : '';
            try {
                document.cookie = 'ct_scope_probe=1; domain=' + domain + '; path=/; SameSite=Lax' + secureFlag;
                const accepted = /(^|;\s*)ct_scope_probe=1(;|$)/.test(document.cookie);
                document.cookie = 'ct_scope_probe=; expires=Thu, 01 Jan 1970 00:00:00 GMT; Max-Age=0; domain=' + domain + '; path=/; SameSite=Lax' + secureFlag;
                return accepted;
            } catch (e) {
                try {
                    document.cookie = 'ct_scope_probe=; expires=Thu, 01 Jan 1970 00:00:00 GMT; Max-Age=0; domain=' + domain + '; path=/; SameSite=Lax' + secureFlag;
                } catch (ignore) {
                    // Nothing more to clean up.
                }
                return false;
            }
        },

        coversHost: function (domain) {
            const host = String(window.location.hostname || '').toLowerCase();
            return !!domain && (host === domain || host.endsWith('.' + domain));
        },

        // `; domain=<cookieDomain>` when the localized domain covers this host and the browser accepts it, else '' (host-only).
        cookieDomainAttr: function () {
            const domain = String(CONFIG.cookieDomain || '').toLowerCase();
            if (!domain) return '';
            if (!this.coversHost(domain)) {
                this.noteScopeReason('domain_mismatch', domain);
                return '';
            }
            if (this.domainProbe === null) this.domainProbe = this.probeDomain(domain);
            if (!this.domainProbe) {
                this.noteScopeReason('domain_rejected', domain);
                return '';
            }
            return '; domain=' + domain;
        },

        noteScopeReason: function (reason, domain) {
            if (this.cookieScopeReason === reason) return;
            this.cookieScopeReason = reason;
            if (DEBUG_ENABLED) {
                console.log('[ClickTrail] cookieDomain "' + domain + '" not applied (' + reason + '); writing host-only cookies.');
            }
        },

        // Every scope this origin may hold a copy in: host-only, the configured domain and the last domain it wrote
        // (marker). No probe: expiring a domain cookie that cannot exist is harmless, so removal never writes a probe.
        allAttrs: function () {
            const attrs = [''];
            const add = (domain) => {
                domain = String(domain || '').toLowerCase();
                if (this.coversHost(domain) && attrs.indexOf('; domain=' + domain) === -1) attrs.push('; domain=' + domain);
            };
            add(CONFIG.cookieDomain);
            try {
                add(localStorage.getItem(COOKIE_SCOPE_KEY));
            } catch (e) {
                // Marker unreadable: the configured domain still covers the common case.
            }
            return attrs;
        },

        setCookie: function (name, value, days, domainAttr) {
            const rawValue = String(value || '');
            const encodedValue = encodeURIComponent(rawValue);
            if (encodedValue.length > MAX_COOKIE_VALUE_BYTES) {
                this.removeCookie(name, domainAttr);
                return false;
            }
            let expires = "";
            if (days) {
                const date = new Date();
                date.setTime(date.getTime() + (days * 24 * 60 * 60 * 1000));
                expires = "; expires=" + date.toUTCString();
            }
            const secureFlag = window.location.protocol === 'https:' ? '; Secure' : '';
            const domain = typeof domainAttr === 'string' ? domainAttr : this.cookieDomainAttr();
            const scopes = this.allAttrs(); // before the marker below is overwritten
            document.cookie = name + "=" + encodedValue + expires + domain + "; path=/; SameSite=Lax" + secureFlag;
            const persisted = this.getCookie(name) === rawValue;
            if (domain) this.rememberCookieScope(domain.slice('; domain='.length));
            if (persisted && name === CONFIG.cookieName) this.markReissuePending();
            // Never leave the same name in the other scope: it would shadow this value in document.cookie and in PHP.
            if (persisted && typeof domainAttr !== 'string') {
                scopes.forEach((attr) => { if (attr !== domain) this.expireVariant(name, attr); });
            }
            return persisted;
        },

        expireVariant: function (name, attr) {
            if (attr === null) return;
            const secureFlag = window.location.protocol === 'https:' ? '; Secure' : '';
            document.cookie = name + "=; expires=Thu, 01 Jan 1970 00:00:00 GMT; Max-Age=0" + attr + "; path=/; SameSite=Lax" + secureFlag;
        },

        // Expires every copy: the given scope (default: the applied one) and the other one.
        removeCookie: function (name, domainAttr) {
            if (typeof domainAttr === 'string') {
                this.expireVariant(name, domainAttr);
                return;
            }
            this.allAttrs().forEach((attr) => this.expireVariant(name, attr));
        },

        // Best effort: lets a later scope change expire the domain cookie this origin wrote.
        rememberCookieScope: function (applied) {
            try {
                localStorage.setItem(COOKIE_SCOPE_KEY, applied);
            } catch (e) {
                // Marker is best effort.
            }
        },

        // One-time, per-origin move of existing cookies to the applied scope (host-only <-> domain, domain <-> domain).
        // Per name: read, expire the previous variant, and if a copy is still readable another scope already holds
        // a (shared) value, which wins; otherwise write the value in the applied scope, and put it back on failure.
        migrateCookieScope: function () {
            let previous = null;
            try {
                previous = localStorage.getItem(COOKIE_SCOPE_KEY);
            } catch (e) {
                return;
            }
            // No marker and no domain configured for this host: nothing was ever scoped, nothing to move.
            if (previous === null && !this.coversHost(String(CONFIG.cookieDomain || '').toLowerCase())) return;
            const days = Number(CONFIG.cookieDays) || 90;
            const names = [
                [CONFIG.cookieName || 'attribution', days],
                ['ct_attribution', days],
                ['ct_visitor_id', 365],
                ['ct_session_id', 1],
                ['ct_session', 1],
                [CONFIG.consentCookieName || 'ct_consent', 365],
                ['ct_consent_state', 365]
            ];
            // Enumerate first: with nothing stored there is nothing to move, and no probe cookie is written before consent.
            if (!names.some((entry) => this.getCookie(entry[0]))) return;
            // Already scoped to the configured domain: nothing to move, so no probe either.
            if (previous !== null && previous === String(CONFIG.cookieDomain || '').toLowerCase()) return;
            const attr = this.cookieDomainAttr();
            const applied = attr ? attr.slice('; domain='.length) : '';
            // No marker means cookies were written host-only (every release before this setting).
            if (previous === applied || (previous === null && applied === '')) return;
            const previousAttr = previous ? '; domain=' + previous : '';
            let moved = 0;
            let failed = false;
            names.forEach((entry) => {
                const value = this.getCookie(entry[0]);
                if (!value) return;
                this.expireVariant(entry[0], previousAttr);
                if (this.getCookie(entry[0])) {
                    moved += 1;
                    return;
                }
                if (this.setCookie(entry[0], value, entry[1], attr) === true) {
                    moved += 1;
                    return;
                }
                failed = true;
                this.setCookie(entry[0], value, entry[1], previousAttr);
            });
            if (failed) {
                if (DEBUG_ENABLED) console.log('[ClickTrail] Cookie scope migration incomplete; old cookies kept.');
                return;
            }
            if (moved > 0 || previous !== null) this.rememberCookieScope(applied);
        },

        // The stored mirror with its expiry, or null. Expired and legacy (no retention metadata) envelopes are removed.
        readLocalEnvelope: function () {
            try {
                const raw = localStorage.getItem(CONFIG.cookieName);
                if (!raw) return null;

                const parsed = this.safeJsonParse(raw);
                if (!parsed || typeof parsed !== 'object') {
                    localStorage.removeItem(CONFIG.cookieName);
                    return null;
                }

                if (
                    parsed.v === STORAGE_ENVELOPE_VERSION &&
                    parsed.data &&
                    typeof parsed.data === 'object'
                ) {
                    const expiresAt = Number(parsed.expiresAt || 0);
                    if (expiresAt > 0 && expiresAt <= Date.now()) {
                        localStorage.removeItem(CONFIG.cookieName);
                        return null;
                    }
                    return { data: normalizeStoredAttribution(parsed.data), expiresAt: expiresAt };
                }

                // Legacy localStorage copies had no retention metadata. Drop them
                // so they cannot outlive the configured cookie retention window.
                localStorage.removeItem(CONFIG.cookieName);
            } catch (e) { }

            return null;
        },

        getLocalData: function () {
            const envelope = this.readLocalEnvelope();
            return envelope ? envelope.data : null;
        },

        // Safari ITP can drop the script-written cookie (24 h after a link-decorated landing) while the mirror survives.
        // Rewrite the cookie from the unexpired mirror, with the mirror's own expiry as the bound, through the one cookie
        // writer (domain, probe, Secure, size cap). Callers run it only after live consent allows capture.
        restoreCookieFromMirror: function () {
            if (isAdminQaMode()) return false;
            if (this.getCookie(CONFIG.cookieName)) return false;
            if (CONFIG.cookieName !== 'ct_attribution' && this.getCookie('ct_attribution')) return false;
            const envelope = this.readLocalEnvelope();
            if (!envelope) return false;
            const data = Object.assign({}, envelope.data);
            delete data[CLICK_ID_HISTORY_KEY]; // browser-only, never in the server-readable cookie
            if (!Object.keys(data).length) return false;
            const configuredDays = Number(CONFIG.cookieDays) || 90;
            const remainingDays = envelope.expiresAt > 0 ? (envelope.expiresAt - Date.now()) / (24 * 60 * 60 * 1000) : configuredDays;
            const days = Math.min(configuredDays, remainingDays);
            if (!(days > 0)) return false;
            // The marker keeps the mirror's expiry, so the server re-issue cannot extend a restored cookie past it.
            this.restoreExpiresAt = envelope.expiresAt > 0 ? envelope.expiresAt : 0;
            const restored = this.setCookie(CONFIG.cookieName, JSON.stringify(data), days) === true;
            this.restoreExpiresAt = 0;
            if (restored && DEBUG_ENABLED) console.log('[ClickTrail] Attribution cookie restored from the localStorage mirror.');
            return restored;
        },

        restoreExpiresAt: 0,

        readReissueMarker: function () {
            try {
                const raw = localStorage.getItem(COOKIE_REISSUE_KEY);
                if (!raw) return null;
                const parsed = this.safeJsonParse(raw);
                if (parsed && typeof parsed === 'object' && Number(parsed.w) > 0) {
                    return { w: Number(parsed.w), t: Number(parsed.t) || 0, x: Number(parsed.x) > 0 ? Number(parsed.x) : 0 };
                }
                localStorage.removeItem(COOKIE_REISSUE_KEY);
            } catch (e) { }
            return null;
        },

        writeReissueMarker: function (marker) {
            try { localStorage.setItem(COOKIE_REISSUE_KEY, JSON.stringify(marker.x > 0 ? { w: marker.w, t: marker.t, x: marker.x } : { w: marker.w, t: marker.t })); } catch (e) { }
        },

        // Only the write that is still the latest one may clear the marker: a newer script write during the request keeps it.
        clearReissueMarker: function (writtenAt) {
            const marker = this.readReissueMarker();
            if (!marker || marker.w !== writtenAt) return;
            try { localStorage.removeItem(COOKIE_REISSUE_KEY); } catch (e) { }
        },

        // The script has just written the attribution cookie: it is script-written again (capped by Safari), so ask the server
        // to re-issue it. Nothing is stored unless the feature is on and live consent allows it.
        markReissuePending: function () {
            if (!CONFIG.cookieReissueUrl || isAdminQaMode() || !liveConsentAllows()) return;
            this.writeReissueMarker({ w: Date.now(), t: 0, x: this.restoreExpiresAt });
        },

        reissueInFlight: false,

        // One POST per page load at most, only while a marker is pending, the cookie exists and consent allows.
        // The server echoes the cookie it was sent as an HTTP-set cookie (same value, lifetime and domain).
        reissueCookie: function () {
            const url = String(CONFIG.cookieReissueUrl || '');
            const token = String(CONFIG.eventsToken || '');
            if (!url || !token || typeof window.fetch !== 'function' || this.reissueInFlight) return;
            if (isAdminQaMode() || !liveConsentAllows()) return;
            const marker = this.readReissueMarker();
            if (!marker || !this.getCookie(CONFIG.cookieName)) return;
            if (Date.now() - marker.t < COOKIE_REISSUE_RETRY_MS) return;
            // A cross-origin URL would not receive the cookie and its Set-Cookie would not reach this origin.
            try {
                if (new URL(url, window.location.href).origin !== window.location.origin) return;
            } catch (e) {
                return;
            }
            // A restored cookie must not outlive its mirror: report what is left, and drop the request when nothing is.
            const body = { token: token };
            if (marker.x > 0) {
                const left = Math.floor((marker.x - Date.now()) / 1000);
                if (left < 1) {
                    this.clearReissueMarker(marker.w);
                    return;
                }
                body.expires_in = left;
            }
            // The server cannot see whether the domain probe fell back to host-only. Say which attribute the cookie was written with
            // (the same memoized result as the real write), so the server's Set-Cookie replaces it instead of sitting next to it.
            const applied = this.cookieDomainAttr();
            body.domain_applied = applied ? applied.slice('; domain='.length) : '';
            this.writeReissueMarker({ w: marker.w, t: Date.now(), x: marker.x });
            this.reissueInFlight = true;
            fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Clicutcl-Token': token
                },
                body: JSON.stringify(body),
                keepalive: true
            })
                .then((response) => {
                    // 2xx: done. 403: consent or the setting says no and nothing here can change that. 401, 429, 5xx: retry later.
                    if (response && (response.ok || response.status === 403)) this.clearReissueMarker(marker.w);
                })
                .catch(() => { })
                .finally(() => { this.reissueInFlight = false; });
        },

        setLocalData: function (data) {
            const retentionMs = getRetentionMs();
            if (retentionMs <= 0) {
                try { localStorage.removeItem(CONFIG.cookieName); } catch (e) { }
                return;
            }

            try {
                localStorage.setItem(CONFIG.cookieName, JSON.stringify({
                    v: STORAGE_ENVELOPE_VERSION,
                    savedAt: Date.now(),
                    expiresAt: Date.now() + retentionMs,
                    data: sanitizeAttributionData(data)
                }));
            } catch (e) { }
        },

        getSessionData: function () {
            try {
                const raw = sessionStorage.getItem(CONFIG.cookieName);
                if (!raw) return null;
                const parsed = this.safeJsonParse(raw);
                if (!parsed || typeof parsed !== 'object') {
                    sessionStorage.removeItem(CONFIG.cookieName);
                    return null;
                }
                if (parsed.v === STORAGE_ENVELOPE_VERSION && parsed.data && typeof parsed.data === 'object') {
                    return normalizeStoredAttribution(parsed.data);
                }
                sessionStorage.removeItem(CONFIG.cookieName);
            } catch (e) { }
            return null;
        },

        setSessionData: function (data) {
            try {
                sessionStorage.setItem(CONFIG.cookieName, JSON.stringify({
                    v: STORAGE_ENVELOPE_VERSION,
                    savedAt: Date.now(),
                    data: sanitizeAttributionData(data)
                }));
            } catch (e) { }
        },

        clearData: function () {
            this.removeCookie(CONFIG.cookieName);
            if (CONFIG.cookieName !== 'ct_attribution') {
                this.removeCookie('ct_attribution');
            }
            try { localStorage.removeItem(CONFIG.cookieName); } catch (e) { }
            try { localStorage.removeItem(COOKIE_REISSUE_KEY); } catch (e) { }
            try { sessionStorage.removeItem(CONFIG.cookieName); } catch (e) { }
            this.signedTokenCache = '';
            this.signedTokenPayloadHash = '';
        },

        // click_id_history stays browser-internal: only the capture paths that save it back
        // (options.includeHistory) see it, never the public API, dataLayer or form payloads.
        getData: function (options) {
            const withHistory = (data) => {
                if (!(options && options.includeHistory)) delete data[CLICK_ID_HISTORY_KEY];
                return data;
            };
            // Admin QA mode: session-scoped reads only, no persistent cookie/localStorage.
            if (isAdminQaMode()) {
                const ssData = this.getSessionData();
                return withHistory(normalizeStoredAttribution(ssData || {}));
            }
            // 1. Try Cookie (canonical name first; the legacy name is read but never re-persisted)
            const canonicalRaw = this.getCookie(CONFIG.cookieName);
            const cookieRaw = canonicalRaw || (
                CONFIG.cookieName !== 'ct_attribution' ? this.getCookie('ct_attribution') : null
            );
            const cookieObj = cookieRaw ? this.safeJsonParse(cookieRaw) : null;

            // 2. Try LocalStorage
            const lsObj = this.getLocalData();

            if (canonicalRaw && cookieObj && typeof cookieObj === 'object' && !lsObj) {
                this.setLocalData(cookieObj);
            }

            // 3. Try sessionStorage (fallback for blocked cookies/localStorage)
            const ssObj = !cookieObj && !lsObj ? this.getSessionData() : null;

            // Cookie takes precedence; sessionStorage is last resort
            if (!(cookieObj && typeof cookieObj === 'object' && lsObj)) {
                return withHistory(normalizeStoredAttribution(Object.assign({}, ssObj || {}, lsObj || {}, cookieObj || {})));
            }

            // The last touch is one unit: merging it key by key brings back lt_ keys a newer touch deleted
            // (a sibling subdomain's own localStorage mirror still holds them while the cookie is shared).
            // Take every lt_ key from the copy with the newest lt_touch_timestamp; the cookie wins a tie.
            const cookieCopy = normalizeStoredAttribution(cookieObj);
            const lsCopy = normalizeStoredAttribution(lsObj);
            const stamp = (copy) => Date.parse(copy.lt_touch_timestamp) || 0;
            const newest = stamp(lsCopy) > stamp(cookieCopy) ? lsCopy : cookieCopy;
            const merged = Object.assign({}, lsCopy, cookieCopy);
            Object.keys(merged).forEach((key) => {
                if (key.indexOf('lt_') === 0) delete merged[key];
            });
            Object.keys(newest).forEach((key) => {
                if (key.indexOf('lt_') === 0) merged[key] = newest[key];
            });
            return withHistory(normalizeStoredAttribution(merged));
        },

        saveData: function (data) {
            const sanitized = normalizeStoredAttribution(data);
            if (!Object.keys(sanitized).length) {
                this.clearData();
                return;
            }
            // Admin QA mode: session-scoped writes only, no persistent cookie/localStorage.
            if (isAdminQaMode()) {
                this.setSessionData(sanitized);
                return;
            }
            // click_id_history is browser-side audit data; it would overflow the 4 KB server cookie.
            const cookieData = Object.assign({}, sanitized);
            delete cookieData[CLICK_ID_HISTORY_KEY];
            const cookiePersisted = this.setCookie(CONFIG.cookieName, JSON.stringify(cookieData), CONFIG.cookieDays);
            // Legacy name: migrate by rewrite only (no retention refresh on read), then remove it.
            if (cookiePersisted && CONFIG.cookieName !== 'ct_attribution') {
                this.removeCookie('ct_attribution');
            }
            this.setLocalData(sanitized);
            // Keep the browser copy when the server cookie is blocked or too large.
            if (!cookiePersisted) {
                this.setSessionData(sanitized);
            }
        },

        signedTokenCache: '',
        signedTokenPayloadHash: '',
        signedTokenInFlight: false,

        buildToken: function (data) {
            const normalized = withCanonicalClickIds(data || {});
            const allow = [
                'ft_source', 'ft_medium', 'ft_campaign', 'ft_term', 'ft_content',
                'ft_utm_id', 'ft_utm_source_platform', 'ft_utm_creative_format', 'ft_utm_marketing_tactic',
                'lt_source', 'lt_medium', 'lt_campaign', 'lt_term', 'lt_content',
                'lt_utm_id', 'lt_utm_source_platform', 'lt_utm_creative_format', 'lt_utm_marketing_tactic',
                'gclid', 'fbclid', 'msclkid', 'ttclid', 'wbraid', 'gbraid',
                'twclid', 'li_fat_id', 'sccid', 'epik',
                'rdt_cid', 'pin_cid', 'snap_cid', 'mc_cid', 'mc_eid', 'dclid'
            ];
            const out = {};
            allow.forEach((k) => {
                if (normalized && normalized[k]) {
                    const max = CLICK_ID_KEYS.includes(k) ? CLICK_ID_MAX_LENGTH : 128;
                    out[k] = String(normalized[k]).slice(0, max);
                }
            });
            if (!Object.keys(out).length) return null;
            return { v: 1, ts: Math.floor(Date.now() / 1000), data: out };
        },

        isSignedTokenFormat: function (token) {
            const raw = String(token || '').trim();
            return /^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/.test(raw);
        },

        getSignedToken: function () {
            return this.signedTokenCache || '';
        },

        prepareSignedToken: function (data) {
            if (!CONFIG.linkAppendToken) return;
            if (!window.fetch) return;

            const signUrl = String(CONFIG.tokenSignUrl || '');
            const eventsToken = String(CONFIG.eventsToken || '');
            if (!signUrl || !eventsToken) return;

            const payload = this.buildToken(data);
            if (!payload || !payload.data) {
                this.signedTokenCache = '';
                this.signedTokenPayloadHash = '';
                return;
            }

            const payloadHash = JSON.stringify(payload.data);
            if (this.signedTokenPayloadHash === payloadHash && this.signedTokenCache) {
                return;
            }
            if (this.signedTokenInFlight) {
                // If payload changed while a request is in flight, queue one re-sign for after it completes.
                if (this.signedTokenPayloadHash !== payloadHash) {
                    this.pendingResign = data;
                }
                return;
            }

            this.signedTokenInFlight = true;
            fetch(signUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Clicutcl-Token': eventsToken
                },
                body: JSON.stringify({
                    token: eventsToken,
                    data: payload.data
                }),
                keepalive: true
            })
                .then((response) => {
                    if (!response.ok) return null;
                    return response.json();
                })
                .then((json) => {
                    const signed = json && json.token ? String(json.token) : '';
                    if (!this.isSignedTokenFormat(signed)) return;
                    this.signedTokenCache = signed;
                    this.signedTokenPayloadHash = payloadHash;
                })
                .catch(() => { })
                .finally(() => {
                    this.signedTokenInFlight = false;
                    if (this.pendingResign) {
                        const pendingData = this.pendingResign;
                        this.pendingResign = null;
                        this.prepareSignedToken(pendingData);
                    }
                });
        },

        verifySignedToken: function (token) {
            const rawToken = sanitizeValue(token || '', TOKEN_MAX_LENGTH);
            if (!this.isSignedTokenFormat(rawToken)) {
                return Promise.resolve(null);
            }

            const verifyUrl = String(CONFIG.tokenVerifyUrl || '');
            if (!verifyUrl || !window.fetch) {
                return Promise.resolve(null);
            }

            return fetch(verifyUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Clicutcl-Token': String(CONFIG.eventsToken || '')
                },
                body: JSON.stringify({ token: rawToken }),
                keepalive: true
            })
                .then((response) => {
                    if (!response.ok) return null;
                    return response.json();
                })
                .then((json) => {
                    if (!json || !json.data || typeof json.data !== 'object') {
                        return null;
                    }
                    return sanitizeAttributionData(withCanonicalClickIds(json.data));
                })
                .catch(() => null);
        }
    };

    const PendingCapture = {
        save: function () {
            try {
                if (sessionStorage.getItem(PENDING_SS_KEY)) return; // first landing page wins
            } catch (e) {
                return;
            }
            const params = Store.getQueryParams();
            const tokenParam = CONFIG.tokenParam || 'ct_token';
            const hasSignal =
                TOUCH_QUERY_KEYS.some((k) => !!params[k]) ||
                CLICK_ID_SIGNAL_KEYS.some((k) => !!params[k]) ||
                !!(CONFIG.linkAppendToken && params[tokenParam]);
            if (!hasSignal) return;
            try {
                sessionStorage.setItem(PENDING_SS_KEY, JSON.stringify({
                    v: 1,
                    savedAt: Date.now(),
                    params: Object.keys(params).reduce((safe, key) => {
                        // The cross-domain token is read back on promotion; every other sensitive key is dropped.
                        if (key === tokenParam || !isSensitiveQueryKey(key)) safe[key] = params[key];
                        return safe;
                    }, {}),
                    referrer: redactSensitiveQuery(document.referrer || '').slice(0, 512),
                    landingPage: redactSensitiveQuery(window.location.href || '').slice(0, 512)
                }));
                if (DEBUG_ENABLED) {
                    console.log('[ClickTrail] Pending capture saved to sessionStorage.');
                }
            } catch (e) {}
        },
        read: function () {
            try {
                const raw = sessionStorage.getItem(PENDING_SS_KEY);
                if (!raw) return null;
                const parsed = JSON.parse(raw);
                if (!parsed || parsed.v !== 1 || !parsed.params) return null;
                return parsed;
            } catch (e) {
                return null;
            }
        },
        clear: function () {
            try { sessionStorage.removeItem(PENDING_SS_KEY); } catch (e) {}
        }
    };

    const BrowserIdentifiers = {
        getCookieMap: function () {
            return String(document.cookie || '')
                .split(';')
                .map((part) => part.trim())
                .filter(Boolean)
                .reduce((acc, part) => {
                    const separator = part.indexOf('=');
                    if (separator === -1) return acc;
                    const name = sanitizeKey(part.slice(0, separator));
                    if (!name) return acc;
                    let value = part.slice(separator + 1);
                    try {
                        value = decodeURIComponent(value);
                    } catch (e) { }
                    acc[name] = value;
                    return acc;
                }, {});
        },

        parseGaClientId: function (rawValue) {
            const value = sanitizeValue(rawValue || '', 128);
            if (!value) return '';

            const parts = value.split('.');
            if (parts.length >= 4) {
                const left = parts[parts.length - 2];
                const right = parts[parts.length - 1];
                if (/^\d+$/.test(left) && /^\d+$/.test(right)) {
                    return left + '.' + right;
                }
            }

            return '';
        },

        /**
         * Read GA4 session fields from a `_ga_<property>` cookie value. Only the two formats
         * gtag writes are accepted; anything else yields nothing, because a wrong session ID
         * splits the GA4 session and a missing one does not.
         * - GS2 `GS2.1.s<id>$o<num>$g<0|1>$t<ts>$j<n>...`: `$`-separated tokens after the
         *   `GS2.<n>.` prefix, so the leading `s<id>` token counts.
         * - GS1 `GS1.1.<id>.<num>.<...>`: dot-separated fields.
         */
        parseGaSessionData: function (rawValue) {
            const value = sanitizeValue(rawValue || '', 256);
            const out = {};
            if (!value) return out;

            const gs2 = /^GS2\.\d+\.(.*)$/.exec(value);
            if (gs2) {
                gs2[1].split('$').forEach((token) => {
                    const field = token.slice(1);
                    if (token.charAt(0) === 's' && !out.ga_session_id && /^\d{6,}$/.test(field)) {
                        out.ga_session_id = field;
                    } else if (token.charAt(0) === 'o' && !out.ga_session_number && /^\d+$/.test(field)) {
                        out.ga_session_number = field;
                    }
                });
                return out;
            }

            if (value.indexOf('GS1.') === 0) {
                const parts = value.split('.');
                const sessionId = parts[2] || '';
                const sessionNumber = parts[3] || '';
                if (/^\d{6,}$/.test(sessionId)) out.ga_session_id = sessionId;
                if (/^\d+$/.test(sessionNumber)) out.ga_session_number = sessionNumber;
            }

            return out;
        },

        /**
         * Lowercased `_ga_<suffix>` cookie names for the configured GA4 measurement ID(s)
         * (string or array; `G-` plus alphanumerics). Entries that do not match are ignored,
         * so a bad value leaves the read unpinned instead of dropping the session ID.
         */
        gaSessionCookieNames: function (measurementIds) {
            const ids = Array.isArray(measurementIds) ? measurementIds : [measurementIds];
            const names = [];
            ids.forEach((id) => {
                const match = typeof id === 'string' ? /^G-([A-Z0-9]+)$/i.exec(id.trim()) : null;
                if (match) names.push('_ga_' + match[1].toLowerCase());
            });
            return names;
        },

        collect: function (params) {
            const cookies = this.getCookieMap();
            const out = {};

            const fbp = sanitizeValue(cookies._fbp || cookies.fbp || params.fbp || params._fbp || '', 128);
            if (fbp) {
                out.fbp = fbp;
            }

            let fbc = sanitizeValue(cookies._fbc || cookies.fbc || params.fbc || params._fbc || '');
            if (!fbc) {
                const fbclid = sanitizeValue(params.fbclid || '');
                if (fbclid) {
                    fbc = 'fb.1.' + Date.now() + '.' + fbclid;
                }
            }
            // One that does not fit is left out: Meta cannot match a cut one.
            if (fbc && fbc.length <= CLICK_ID_MAX_LENGTH) {
                out.fbc = fbc;
            }

            const ttp = sanitizeValue(cookies._ttp || cookies.ttp || params._ttp || params.ttp || '', 128);
            if (ttp) {
                out.ttp = ttp;
            }

            const linkedInCookie = sanitizeValue(cookies.li_gc || params.li_gc || '', 128);
            if (linkedInCookie) {
                out.li_gc = linkedInCookie;
            }

            const gaClientId = this.parseGaClientId(cookies._ga || params.ga_client_id || '');
            if (gaClientId) {
                out.ga_client_id = gaClientId;
            }

            // `_ga` is the client ID source, never session data. A session number without its
            // session ID cannot join a GA4 session, so such a cookie is skipped.
            const sessionCookieNames = Object.keys(cookies).filter((name) => name !== '_ga' && name.indexOf('_ga_') === 0);
            const pinnedNames = this.gaSessionCookieNames(CONFIG.ga4MeasurementId);
            let sessionCandidates;
            if (pinnedNames.length) {
                // Pinned: configured property order; other properties' cookies are ignored.
                sessionCandidates = pinnedNames.map((name) => cookies[name] || '');
            } else {
                // Unpinned: the first `_ga_*` cookie with a session ID wins; with several properties
                // on the domain that may be another property's session.
                sessionCandidates = sessionCookieNames.map((name) => cookies[name]);
                if (sessionCookieNames.length > 1) {
                    reportDiagnostic('ga_session_property_unpinned', 'warn',
                        'Several _ga_* cookies found and no GA4 measurement ID configured; ga_session_id may belong to another GA4 property.',
                        { ga_session_cookie_count: sessionCookieNames.length });
                }
            }
            sessionCandidates.some((value) => {
                const gaSession = this.parseGaSessionData(value);
                if (!gaSession.ga_session_id) {
                    return false;
                }

                Object.assign(out, gaSession);
                return true;
            });

            if (!out.ga_session_id && params.ga_session_id) {
                out.ga_session_id = sanitizeValue(params.ga_session_id, 32);
            }
            if (!out.ga_session_number && params.ga_session_number) {
                out.ga_session_number = sanitizeValue(params.ga_session_number, 16);
            }

            return sanitizeAttributionData(out);
        }
    };

    // --- 2. PUBLIC API ---
    const API = {
        install: function (options = {}) {
            const withIdentity = options.withIdentity !== false;
            window.ClickTrail = {
                getData: () => Store.getData(),
                getField: (key) => {
                    const d = Store.getData();
                    return (d && d[key] != null) ? String(d[key]) : "";
                },
                getEncoded: () => {
                    const d = Store.getData();
                    return Store.base64UrlEncode(JSON.stringify(d || {}));
                },
                clearData: () => {
                    Store.clearData();
                    SessionManager.clear();
                    API.install({ withIdentity: false });
                },
                getSession: () => SessionManager.getPayload(),
                // The confirmed WhatsApp reference code (without the CT- prefix) for the stored
                // attribution, or '' when none is registered or consent is missing.
                getWhatsAppRef: () => WhatsAppRef.current(),
                decorateEmbedUrl: (url) => Decorator.decorateEmbedUrl(url),
                // The same redaction the stored landing page and referrer go through (#232); the
                // events script uses it for the raw document.referrer it sends.
                redactSensitiveQuery: (url) => redactSensitiveQuery(url)
            };
            window.ClickTrailIdentity = withIdentity ? Identity.get() : null;
            window.ClickTrailSession = withIdentity ? SessionManager.getPayload() : null;

            // Fire ready event
            document.dispatchEvent(new CustomEvent("ct_ready", { detail: { data: Store.getData() } }));
        }
    };

    // --- 3. FORM INJECTOR ---
    const FILL_MARKER_NAME = 'ct_fill_source';
    const Injector = {
        findInputs: function (names) {
            const selectors = names.map(function (n) { var e = CSS.escape(n); return 'input[name="' + e + '"], textarea[name="' + e + '"], select[name="' + e + '"]'; });
            return Array.from(document.querySelectorAll(selectors.join(",")));
        },

        map: function () {
            const mappings = [];

            TOUCH_QUERY_KEYS.forEach((queryKey) => {
                const fieldKey = TOUCH_QUERY_FIELD_MAP[queryKey];
                mappings.push(['ft_' + fieldKey, ['ct_ft_' + fieldKey, queryKey]]);
                mappings.push(['lt_' + fieldKey, ['ct_lt_' + fieldKey]]);
            });

            CLICK_ID_KEYS.forEach((key) => {
                const topLevelNames = ['ct_' + key, key];
                const firstTouchNames = ['ct_ft_' + key];
                const lastTouchNames = ['ct_lt_' + key];

                if (key === 'sccid') {
                    topLevelNames.push('ct_sc_click_id', 'ScCid', 'sccid', 'sc_click_id');
                    firstTouchNames.push('ct_ft_sc_click_id');
                    lastTouchNames.push('ct_lt_sc_click_id');
                }

                mappings.push([key, topLevelNames]);
                mappings.push(['ft_' + key, firstTouchNames]);
                mappings.push(['lt_' + key, lastTouchNames]);
            });

            BROWSER_IDENTIFIER_KEYS.forEach((key) => {
                const names = ['ct_' + key, key];
                if (key === 'ttp') {
                    names.push('_ttp');
                }
                mappings.push([key, names]);
            });

            mappings.push(
                ['ft_channel', ['ct_ft_channel']],
                ['lt_channel', ['ct_lt_channel']],
                ['ft_referrer', ['ct_ft_referrer']],
                ['lt_referrer', ['ct_lt_referrer', 'ct_referrer']],
                ['ft_landing_page', ['ct_ft_landing_page', 'ct_first_landing_page', 'ct_landing']],
                ['lt_landing_page', ['ct_lt_landing_page', 'ct_last_landing_page']],
                ['ft_touch_timestamp', ['ct_ft_touch_timestamp', 'ct_first_touch_timestamp']],
                ['lt_touch_timestamp', ['ct_lt_touch_timestamp', 'ct_last_touch_timestamp']],
                ['trail_id', ['ct_trail_id']],
                ['attribution_selected_click_id', ['ct_attribution_selected_click_id']],
                ['attribution_selected_click_id_reason', ['ct_attribution_selected_click_id_reason']],
                ['session_count', ['ct_session_count']]
            );

            return mappings;
        },

        // Write the hidden `ct_fill_source=js` input into the form of a filled field so the server
        // can tell browser-filled values from stale cached HTML (#152). Created once per form.
        markForm: function (input) {
            const form = input && input.closest ? input.closest('form') : null;
            if (!form) return;
            let marker = null;
            Array.from(form.elements || []).forEach(function (el) {
                if (!marker && el.name === FILL_MARKER_NAME) marker = el;
            });
            if (!marker) {
                marker = document.createElement('input');
                marker.type = 'hidden';
                marker.name = FILL_MARKER_NAME;
                form.appendChild(marker);
            }
            // The attribute is the form's reset default (CF7 resets the form after an AJAX success).
            marker.setAttribute('value', 'js');
            marker.value = 'js';
        },

        // Returns true when the input is ClickTrail's to fill (even if it already held the value).
        setIfEmpty: function (input, value) {
            if (!input) return false;
            // Config: Overwrite?
            const overwrite = CONFIG.injectOverwrite === true || CONFIG.injectOverwrite === '1';
            // ct_* fields are ClickTrail's own (some are server-rendered from the cookie one touch
            // behind); plain names count as ours only when ClickTrail wrote the current value.
            const ours = String(input.name || '').startsWith('ct_') ||
                input.value === input.getAttribute('data-clicutcl-value');

            if (!overwrite && input.value && !ours) return false; // Skip if has value and no overwrite
            input.setAttribute('data-clicutcl-value', value);
            if (input.value === value) return true;

            input.value = value;
            // Trigger events for frameworks (React, Vue, jQuery listeners)
            input.dispatchEvent(new Event("input", { bubbles: true }));
            input.dispatchEvent(new Event("change", { bubbles: true }));
            return true;
        },

        run: function () {
            if (!CONFIG.injectEnabled) return;
            // Listeners outlive an in-page withdrawal; never refill fields or mint IDs after it.
            if (!liveConsentAllows()) return;

            const data = Object.assign({}, Store.getData() || {});
            const identity = Identity.get();
            if (identity.visitor_id) {
                data.visitor_id = data.visitor_id || identity.visitor_id;
                data.session_id = data.session_id || identity.session_id;
                data.session_number = data.session_number || identity.session_number;
                data.trail_id = data.trail_id || ('trl_' + identity.visitor_id);
            }
            if (Object.keys(data).length === 0) return;

            this.map().forEach(([key, fieldNames]) => {
                const val = data[key];
                if (val == null || val === "") return;
                const inputs = this.findInputs(fieldNames);
                inputs.forEach((inp) => {
                    if (this.setIfEmpty(inp, String(val))) this.markForm(inp);
                });
            });
        },

        clear: function () {
            this.findInputs([FILL_MARKER_NAME]).forEach(function (marker) {
                if (marker.parentNode) marker.parentNode.removeChild(marker);
            });
            this.map().forEach(([, fieldNames]) => {
                const inputs = this.findInputs(fieldNames);
                inputs.forEach((input) => {
                    if (!input || input.value === '') return;
                    // ct_* names are ClickTrail's own; plain names (gclid, utm_source) only if ClickTrail filled them.
                    const filled = input.hasAttribute('data-clicutcl-value');
                    input.removeAttribute('data-clicutcl-value');
                    if (!String(input.name || '').startsWith('ct_') && !filled) return;
                    input.value = '';
                    input.dispatchEvent(new Event("input", { bubbles: true }));
                    input.dispatchEvent(new Event("change", { bubbles: true }));
                });
            });
        },

        install: function () {
            if (!CONFIG.injectEnabled) return;

            const run = () => this.run();

            // 1. Initial
            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', run);
            } else {
                run();
            }

            // 2. CF7 / Dynamic
            document.addEventListener("wpcf7init", run);

            // 3. MutationObserver (Elementor popups etc)
            if (CONFIG.injectMutationObserver) {
                const targetSelector = CONFIG.injectObserverTarget || 'body';
                const targetNode = document.querySelector(targetSelector);

                if (targetNode) {
                    let timeout;
                    const obs = new MutationObserver((mutations) => {
                        // Skip if every new anchor in the mutation is a skippable scheme
                        // (tel:, mailto:, #, javascript:) — avoids wasted cycles during
                        // Dynamic Number Insertion swaps from call-tracking tools (CallRail,
                        // CallTrackingMetrics, WhatConverts, etc.)
                        const hasDecoratable = mutations.some((m) => {
                            if (!m.addedNodes || !m.addedNodes.length) return false;
                            return Array.from(m.addedNodes).some((node) => {
                                if (node.nodeType !== 1) return false;
                                const anchors = node.tagName === 'A'
                                    ? [node]
                                    : Array.from(node.querySelectorAll('a'));
                                if (!anchors.length) return false;
                                return anchors.some((a) => !Decorator.isSkippable(a.getAttribute('href')));
                            });
                        });
                        if (!hasDecoratable) return;
                        // De-bounce execution to avoid performance hits on rapid DOM changes
                        clearTimeout(timeout);
                        timeout = setTimeout(run, 200);
                    });
                    obs.observe(targetNode, { childList: true, subtree: true });
                }
            }

            // 4. Elementor popup event -- fires when a popup opens, before the form is visible.
            document.addEventListener('elementor/popup/show', run);

            // 5. Form-input observer -- watches for new <input> elements in the DOM.
            //    Separate from the link-decoration observer so Elementor popup forms
            //    (which may render with no anchors) still get attribution injected.
            if (CONFIG.injectMutationObserver) {
                const formTargetSelector = CONFIG.injectObserverTarget || 'body';
                const formTargetNode = document.querySelector(formTargetSelector);
                if (formTargetNode) {
                    let formTimeout;
                    const formObs = new MutationObserver((mutations) => {
                        const hasNewInputs = mutations.some((m) =>
                            Array.from(m.addedNodes).some((node) => {
                                if (node.nodeType !== 1) return false;
                                return node.tagName === 'INPUT' || !!node.querySelector('input');
                            })
                        );
                        if (!hasNewInputs) return;
                        clearTimeout(formTimeout);
                        formTimeout = setTimeout(run, 100);
                    });
                    formObs.observe(formTargetNode, { childList: true, subtree: true });
                }
            }

            // 6. Fallback
            setTimeout(run, 1500);

            // 7. Submit: refresh from the latest stored touch (another tab may have captured one).
            if (!this.submitListening) {
                this.submitListening = true;
                document.addEventListener('submit', () => this.run(), true);
            }
        }
    };

    // --- 3.5 BOT DETECTOR ---
    const BotDetector = {
        isBot: function () {
            const ua = navigator.userAgent || "";
            // Decides whether attribution capture runs, so it also catches headless browsers and
            // link-preview fetchers. Not the same list as Bot_Request::DEFAULT_TOKENS (PHP), which
            // decides whether a thank-you request is the buyer; keep them apart (specs/031-thank-you-bot-gate).
            const bots = [
                "googlebot", "bingbot", "yandexbot", "duckduckbot", "baiduspider",
                "twitterbot", "facebookexternalhit", "rogerbot", "linkedinbot",
                "embedly", "quora link preview", "showyoubot", "outbrain",
                "pinterest/0.", "developers.google.com/+/web/snippet",
                "slackbot", "vkShare", "W3C_Validator", "redditbot", "applebot",
                "whatsapp", "flipboard", "tumblr", "bitlybot", "skypeuripreview",
                "nuzzel", "discordbot", "google page speed", "qwantify",
                "pinterestbot", "bitrix link preview", "xing-contenttabreceiver",
                "telegrambot", "semrushbot", "mj12bot", "ahrefsbot", "dotbot"
            ];

            // 1. User Agent Check (case-insensitive: entries such as "vkShare" are lowercased too)
            const lowerUa = ua.toLowerCase();
            if (bots.some(b => lowerUa.indexOf(b.toLowerCase()) !== -1)) return true;

            // 2. Headless Browser Check (WebDriver)
            if (navigator.webdriver) return true;

            // 3. PhantomJS / Headless Chrome specific properties
            if (window.callPhantom || window._phantom) return true;

            return false;
        }
    };

    // --- 4. LINK DECORATOR ---
    const Decorator = {
        isSkippable: function (href) {
            if (!href) return true;
            const h = href.trim().toLowerCase();
            return h.startsWith("#") || h.startsWith("mailto:") || h.startsWith("tel:") || h.startsWith("javascript:");
        },

        isSigned: function (url) {
            const qs = url.searchParams;
            const bad = ["x-amz-signature", "signature", "sig", "token"];
            return bad.some(k => qs.has(k) || qs.has(k.toUpperCase()));
        },

        matchesAllowedDomain: function (url) {
            // 1. Check configured allowed list
            const allowed = (CONFIG.linkAllowedDomains || []);
            const host = (url.hostname || "").toLowerCase();

            if (allowed.length) {
                const manualMatch = allowed.some(d => {
                    const cleanD = d.trim().toLowerCase();
                    return cleanD && (host === cleanD || host.endsWith("." + cleanD));
                });
                if (manualMatch) return true;
            }

            // 2. Auto-allow same registrable domain — covers direct subdomains AND
            //    sibling subdomains (e.g. shop.site.com → checkout.site.com) so the
            //    most common WooCommerce subdomain-checkout pattern requires zero config.
            const currentHost = window.location.hostname.toLowerCase().replace(/^www\./, '');
            const targetHost  = host.replace(/^www\./, '');

            // Direct child: target is a subdomain of current host
            if (targetHost.endsWith("." + currentHost)) return true;

            // Sibling / cousin subdomains: compare registrable domains (eTLD+1 heuristic).
            // Handles common 2-part TLDs (co.uk, com.br, etc.) without shipping a full PSL.
            function getRegistrableDomain(h) {
                const parts = h.split(".");
                if (parts.length <= 2) return h;
                const knownSLD = new Set(["co", "com", "net", "org", "gov", "edu", "ac", "ne", "or", "me"]);
                if (parts.length >= 3 && knownSLD.has(parts[parts.length - 2])) {
                    return parts.slice(-3).join(".");
                }
                return parts.slice(-2).join(".");
            }

            const currentReg = getRegistrableDomain(currentHost);
            const targetReg  = getRegistrableDomain(targetHost);
            if (currentReg && currentReg === targetReg) return true;

            return false;
        },

        // Listeners stay installed after an in-page withdrawal, so re-check live consent per call.
        consentState: function () {
            const bridge = window.ClickTrailConsent;
            if (!bridge || typeof bridge.isResolved !== 'function' || !bridge.isResolved()) return null;
            return !!bridge.isGranted();
        },

        decorateUrl: function (rawHref) {
            if (this.isSkippable(rawHref)) return null;
            if (!liveConsentAllows()) return null;

            let url;
            try { url = new URL(rawHref, window.location.href); } catch (e) { return null; }

            // Only decorate web links (never data:, vbscript:, blob:, etc.)
            if (url.protocol !== 'http:' && url.protocol !== 'https:') return null;

            // Only outbound
            if (url.origin === window.location.origin) return null;

            // Allowed domain check
            if (!this.matchesAllowedDomain(url)) return null;

            // Signed URL skip
            if (CONFIG.linkSkipSigned && this.isSigned(url)) return null;

            const data = Store.getData();
            if (!data) return null;

            // Calendly keeps only utm_* and salesforce_uuid from the scheduling URL; click IDs
            // travel in a compact consent-stamped value instead (parsed by the Calendly webhook).
            const isCalendly = this.isCalendlyHost(url.hostname);

            const keys = [
                'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content',
                'utm_id', 'utm_source_platform', 'utm_creative_format', 'utm_marketing_tactic',
                'gclid', 'fbclid', 'msclkid', 'ttclid', 'wbraid', 'gbraid',
                'twclid', 'li_fat_id', 'ScCid', 'epik',
                'rdt_cid', 'pin_cid', 'snap_cid', 'mc_cid', 'mc_eid', 'dclid'
            ];

            let changed = false;
            keys.forEach(k => {
                const isSnapchatKey = k === 'ScCid';
                const canonicalKey = isSnapchatKey ? 'sccid' : k;
                let val = data[getTouchStorageKey(k, 'lt')];
                if (!val) val = data[k]; // Try direct (if stored)

                // For Click IDs, they are just ids
                if (['gclid', 'fbclid', 'msclkid', 'ttclid', 'wbraid', 'gbraid', 'twclid', 'li_fat_id', 'ScCid', 'epik',
                        'rdt_cid', 'pin_cid', 'snap_cid', 'mc_cid', 'mc_eid', 'dclid'].includes(k)) {
                    val = data[canonicalKey] || data[k] || data['lt_' + canonicalKey] || data['ft_' + canonicalKey];
                }

                if (isCalendly && !k.startsWith('utm_')) return;

                if (val && !url.searchParams.has(k)) {
                    url.searchParams.set(k, val);
                    changed = true;
                }
            });

            const stamp = isCalendly && !url.searchParams.has('salesforce_uuid') ? this.calendlyStamp(data) : '';
            if (stamp) {
                url.searchParams.set('salesforce_uuid', stamp);
                changed = true;
            }

            if (CONFIG.linkAppendToken) {
                const tokenParam = CONFIG.tokenParam || 'ct_token';
                if (!url.searchParams.has(tokenParam)) {
                    Store.prepareSignedToken(data);
                    const token = Store.getSignedToken();
                    if (token) {
                        url.searchParams.set(tokenParam, token);
                        changed = true;
                    }
                }
            }

            return changed ? url.toString() : null;
        },

        // ClickTrail only ever writes http(s) URLs to an href (plus whatsapp:// for WhatsApp links);
        // anything else is left untouched.
        setHref: function (a, value) {
            let url;
            try { url = new URL(value, window.location.href); } catch (e) { return; }
            if (url.protocol !== 'http:' && url.protocol !== 'https:' && url.protocol !== 'whatsapp:') return;
            a.setAttribute('href', url.href);
        },

        // Remove the params ClickTrail added (present in its decoration, absent from the site's
        // original) from an href the site may have edited since; site params are kept.
        withoutAddedParams: function (current, original, decorated) {
            try {
                const base = window.location.href;
                const url = new URL(current, base);
                const from = new URL(original, base).searchParams;
                let changed = false;
                new URL(decorated, base).searchParams.forEach((value, key) => {
                    if (!from.has(key) && url.searchParams.get(key) === value) {
                        url.searchParams.delete(key);
                        changed = true;
                    }
                });
                return changed ? url.toString() : current;
            } catch (e) {
                return current;
            }
        },

        // Decorate Just-In-Time from the site's own href, never from a previous decoration, so a
        // newer touch or a withdrawn consent never leaves stale ClickTrail params on the link.
        decorateAnchor: function (a) {
            const current = a.getAttribute('href');
            if (current === null) return;
            const decoratedBefore = a.getAttribute('data-clicutcl-decorated');
            let original = current;
            if (decoratedBefore !== null) {
                original = current === decoratedBefore
                    ? a.getAttribute('data-clicutcl-href')
                    : this.withoutAddedParams(current, a.getAttribute('data-clicutcl-href'), decoratedBefore);
            }
            const decorated = this.decorateUrl(original);
            const next = decorated || original;
            if (next !== current) this.setHref(a, next);
            if (decorated) {
                a.setAttribute('data-clicutcl-href', original);
                a.setAttribute('data-clicutcl-decorated', decorated);
            } else {
                a.removeAttribute('data-clicutcl-href');
                a.removeAttribute('data-clicutcl-decorated');
            }
        },

        // Consent withdrawal: strip what ClickTrail added from every link it decorated, keeping
        // any later site change. An inline Calendly iframe or popup that already loaded keeps its
        // URL; the restored data-url only affects later renders.
        restore: function () {
            document.querySelectorAll('a[data-clicutcl-href]').forEach((a) => {
                const current = a.getAttribute('href');
                const decorated = a.getAttribute('data-clicutcl-decorated');
                const original = a.getAttribute('data-clicutcl-href');
                this.setHref(a, current === decorated ? original : this.withoutAddedParams(current, original, decorated || ''));
                a.removeAttribute('data-clicutcl-href');
                a.removeAttribute('data-clicutcl-decorated');
                a.removeAttribute('data-clicutcl-wa-ref');
            });
            document.querySelectorAll('.calendly-inline-widget[data-clicutcl-url]').forEach((el) => {
                el.setAttribute('data-url', el.getAttribute('data-clicutcl-url'));
                el.removeAttribute('data-clicutcl-url');
            });
        },

        // The one click ID handed to a third party, as [key, value], or null. With a D3 selection it
        // is that click or none: falling back would credit an older click from another platform.
        // The fixed Google-first order is only for payloads saved before the selection existed.
        oneClickId: function (data) {
            const selected = selectedClickIdKey(data);
            const order = data.attribution_selected_click_id
                ? (selected ? [selected] : [])
                : ['gclid', 'gbraid', 'wbraid', 'fbclid', 'msclkid', 'ttclid', 'li_fat_id', 'twclid', 'dclid'];
            for (const key of order) {
                const value = String(data[key] || data['lt_' + key] || data['ft_' + key] || '');
                if (/^[A-Za-z0-9._-]{1,200}$/.test(value)) return [key, value];
            }
            return null;
        },

        // Booking/form iframes the site's own script builds (window.ClickTrail.decorateEmbedUrl):
        // returns the URL to load, with last-touch utm_* and one click ID added only for an https
        // host in the embed allowlist. Exact host match on purpose: a sibling subdomain can be a
        // third-party widget. UTMs are all-or-nothing so a site-set utm_* never mixes with stored
        // ones. Any other case returns the input unchanged.
        decorateEmbedUrl: function (rawUrl) {
            if (typeof rawUrl !== 'string' || !liveConsentAllows()) return rawUrl;

            let url;
            try { url = new URL(rawUrl, window.location.href); } catch (e) { return rawUrl; }
            if (url.protocol !== 'https:') return rawUrl;

            const allowed = (CONFIG.embedAllowedDomains || []).map((d) => String(d).toLowerCase());
            if (!allowed.includes(url.hostname.toLowerCase())) return rawUrl;
            if (CONFIG.linkSkipSigned && this.isSigned(url)) return rawUrl;

            const data = Store.getData();
            if (!data) return rawUrl;

            let changed = false;
            const add = (key, value) => {
                if (value && !url.searchParams.has(key)) {
                    url.searchParams.set(key, String(value));
                    changed = true;
                }
            };
            if (!TOUCH_QUERY_KEYS.some((k) => url.searchParams.has(k))) {
                TOUCH_QUERY_KEYS.forEach((k) => add(k, data[getTouchStorageKey(k, 'lt')] || data[k]));
            }
            const click = this.oneClickId(data);
            if (click) add(click[0] === 'sccid' ? 'ScCid' : click[0], click[1]); // Snapchat's own param name, as link decoration sends it

            return changed ? url.toString() : rawUrl;
        },

        isCalendlyHost: function (hostname) {
            const host = String(hostname || '').toLowerCase();
            return host === 'calendly.com' || host.endsWith('.calendly.com');
        },

        // "ct1;<click_id_key>=<value>;c=<0|1>": one click ID (the D3-selected newest click; Google first only for legacy payloads) plus the live consent
        // decision. c is omitted when no decision exists (consent not required or unresolved),
        // so the webhook never infers a grant. Returns '' when there is nothing to carry.
        calendlyStamp: function (data) {
            // Keys match CalendlyWebhookAdapter::parse_stamp.
            const parts = ['ct1'];
            const click = this.oneClickId(data);
            if (click) parts.push(click[0] + '=' + click[1]);
            const consent = this.consentState();
            if (consent !== null) parts.push('c=' + (consent ? '1' : '0'));
            return parts.length > 1 ? parts.join(';') : '';
        },

        // Inline embeds (data-url) and the Calendly popup/inline JS API never see an anchor click.
        decorateCalendlyWidgets: function () {
            document.querySelectorAll('.calendly-inline-widget[data-url]').forEach((el) => {
                if (!el.hasAttribute('data-clicutcl-url')) el.setAttribute('data-clicutcl-url', el.getAttribute('data-url'));
                const original = el.getAttribute('data-clicutcl-url');
                el.setAttribute('data-url', this.decorateUrl(original) || original);
            });

            const calendly = window.Calendly;
            if (!calendly || calendly.__clicutclWrapped) return;
            ['initPopupWidget', 'initInlineWidget', 'initBadgeWidget'].forEach((name) => {
                const original = calendly[name];
                if (typeof original !== 'function') return;
                calendly[name] = (options, ...rest) => {
                    if (options && typeof options.url === 'string') {
                        const decorated = this.decorateUrl(options.url);
                        if (decorated) options = Object.assign({}, options, { url: decorated });
                    }
                    return original.call(calendly, options, ...rest);
                };
            });
            calendly.__clicutclWrapped = true;
        },

        install: function () {
            if (!CONFIG.linkDecorateEnabled) return;

            this.decorateCalendlyWidgets();
            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', () => this.decorateCalendlyWidgets(), { once: true });
            }
            window.addEventListener('load', () => this.decorateCalendlyWidgets(), { once: true });

            const handler = (evt) => {
                const a = evt.target.closest("a");
                if (a) this.decorateAnchor(a);
            };

            document.addEventListener("mousedown", handler, true);
            document.addEventListener("touchstart", handler, { capture: true, passive: true });
        }
    };

    // --- 4.5 IDENTITY ---
    const Identity = {
        clear: function () {
            try { sessionStorage.removeItem('ct_session_id'); } catch (e) {}
            try { sessionStorage.removeItem('ct_lead_seen'); } catch (e) {}
            try { localStorage.removeItem('ct_visitor_id'); } catch (e) {}
            Store.removeCookie('ct_session_id');
            Store.removeCookie('ct_visitor_id');
        },

        eventId: function (prefix = 'evt') {
            if (window.crypto && typeof window.crypto.randomUUID === 'function') {
                return window.crypto.randomUUID();
            }
            return prefix + '_' + Array.from(window.crypto.getRandomValues(new Uint8Array(16)), (b) => b.toString(16).padStart(2, '0')).join('');
        },

        sessionId: function () {
            try {
                const existing = sessionStorage.getItem('ct_session_id');
                if (existing) return existing;
                const created = this.eventId('sess');
                sessionStorage.setItem('ct_session_id', created);
                Store.setCookie('ct_session_id', created, 1);
                return created;
            } catch (e) {
                const cookie = Store.getCookie('ct_session_id');
                if (cookie) return cookie;
                const created = this.eventId('sess');
                Store.setCookie('ct_session_id', created, 1);
                return created;
            }
        },

        visitorId: function () {
            try {
                const existing = localStorage.getItem('ct_visitor_id');
                if (existing) return existing;
                const created = this.eventId('vis');
                localStorage.setItem('ct_visitor_id', created);
                Store.setCookie('ct_visitor_id', created, 365);
                return created;
            } catch (e) {
                const cookie = Store.getCookie('ct_visitor_id');
                if (cookie) return cookie;
                const created = this.eventId('vis');
                Store.setCookie('ct_visitor_id', created, 365);
                return created;
            }
        },

        get: function () {
            const base = {
                session_id: this.sessionId(),
                visitor_id: this.visitorId()
            };
            // Merge SessionManager state when available (provides richer session data)
            const session = SessionManager.get();
            if (session) {
                base.session_id = session.session_id;
                base.session_number = session.session_number;
            }
            return base;
        }
    };

    // --- 4.4 WHATSAPP REFERENCE ---
    const WHATSAPP_HOSTS = ['wa.me', 'whatsapp.com', 'api.whatsapp.com', 'web.whatsapp.com'];
    const WA_REF_STORAGE_KEY = 'ct_wa_ref';
    const WA_REF_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; // RFC 4648 base32
    const WA_REF_LENGTH = 8; // 40 bits

    function isWhatsAppUrl(url) {
        return !!url && (url.protocol === 'whatsapp:' || (url.protocol === 'https:' && WHATSAPP_HOSTS.indexOf(url.hostname) !== -1));
    }

    function pageHasWhatsAppLink() {
        return Array.from(document.querySelectorAll('a[href*="wa.me"], a[href*="whatsapp"]')).some((a) => {
            try {
                return isWhatsAppUrl(new URL(a.getAttribute('href'), window.location.href));
            } catch (e) {
                return false;
            }
        });
    }

    // A short client-generated code (`CT-` + 8 base32 characters) the server maps back to the
    // attribution snapshot. It is registered BEFORE a link is decorated: a code the server rejected
    // as a collision is replaced while the link is still untouched, and an unconfirmed code is never
    // put into a chat message.
    const WhatsAppRef = {
        code: '',
        hash: '',
        failedHash: '',
        pending: false,

        generate: function () {
            const cryptoApi = window.crypto;
            if (!cryptoApi || typeof cryptoApi.getRandomValues !== 'function') return '';
            const bytes = cryptoApi.getRandomValues(new Uint8Array(WA_REF_LENGTH));
            let out = '';
            for (let i = 0; i < bytes.length; i++) out += WA_REF_ALPHABET.charAt(bytes[i] & 31);
            return out;
        },

        // What the server stores: the signed-token allowlist of first/last touch and click IDs, the
        // selected click ID key and the visitor ID. Null when nothing is stored (nothing to map).
        snapshot: function () {
            const stored = Store.getData();
            const token = stored ? Store.buildToken(stored) : null;
            if (!token) return null;
            const selectedKey = selectedClickIdKey(withCanonicalClickIds(stored));
            const json = JSON.stringify([token.data, selectedKey]);
            let h = 5381;
            for (let i = 0; i < json.length; i++) h = ((h << 5) + h + json.charCodeAt(i)) | 0;
            return { data: token.data, selectedKey: selectedKey, hash: (h >>> 0).toString(16) };
        },

        readStored: function () {
            try {
                const parsed = JSON.parse(sessionStorage.getItem(WA_REF_STORAGE_KEY) || 'null');
                return parsed && typeof parsed.c === 'string' && typeof parsed.h === 'string' ? parsed : null;
            } catch (e) {
                return null;
            }
        },

        forget: function () {
            this.code = '';
            this.hash = '';
            this.failedHash = '';
            try { sessionStorage.removeItem(WA_REF_STORAGE_KEY); } catch (e) {}
        },

        // The confirmed code for the stored attribution as it is now, or ''.
        current: function () {
            if (!liveConsentAllows()) {
                this.forget();
                return '';
            }
            const snap = this.snapshot();
            if (!snap) return '';
            if (this.code && this.hash === snap.hash) return this.code;
            const stored = this.readStored();
            if (stored && stored.h === snap.hash && /^[A-Z2-7]{8}$/.test(stored.c)) {
                this.code = stored.c;
                this.hash = stored.h;
                return this.code;
            }
            return '';
        },

        // Ask the server for a code for the current snapshot unless one is confirmed, in flight, or
        // already failed for this exact snapshot.
        ensure: function () {
            const url = String(CONFIG.whatsappRefUrl || '');
            const token = String(CONFIG.eventsToken || '');
            if (this.pending || !url || !token || typeof window.fetch !== 'function') return;
            if (this.current()) return;
            const snap = this.snapshot();
            if (!snap || this.failedHash === snap.hash) return;
            this.pending = true;
            this.mint(url, token, snap, 0).then((ok) => {
                this.failedHash = ok ? '' : snap.hash;
            }).then(() => {
                this.pending = false;
            }, () => {
                this.pending = false;
            });
        },

        // One attempt plus one retry: the server answers 409 for a code that already exists.
        mint: function (url, token, snap, attempt) {
            const code = this.generate();
            if (!code) return Promise.resolve(false);
            return fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Clicutcl-Token': token
                },
                body: JSON.stringify({
                    token: token,
                    code: code,
                    visitor_id: Identity.get().visitor_id,
                    selected_click_id_key: snap.selectedKey,
                    data: snap.data
                }),
                keepalive: true
            }).then((response) => {
                if (response.status === 409 && attempt === 0) return this.mint(url, token, snap, 1);
                if (!response.ok || !liveConsentAllows()) return false;
                this.code = code;
                this.hash = snap.hash;
                try { sessionStorage.setItem(WA_REF_STORAGE_KEY, JSON.stringify({ c: code, h: snap.hash })); } catch (e) {}
                return true;
            }).catch(() => false);
        }
    };

    // --- 4.5 SESSION MANAGER ---
    // Decoupled from attribution: tracks sessions based on 30-minute inactivity
    // timeout (Stape/GA4 model). Attribution signals no longer drive session count.
    const SESSION_TIMEOUT_MS = 30 * 60 * 1000; // 30 minutes
    const SESSION_STORAGE_KEY = 'ct_session';
    const SESSION_COOKIE_NAME = 'ct_session';

    const SessionManager = {
        _state: null,

        /**
         * Read session state from cookie + localStorage.
         * Returns null if nothing stored.
         */
        _read: function () {
            // 1. Try cookie
            const cookieRaw = Store.getCookie(SESSION_COOKIE_NAME);
            const cookieObj = cookieRaw ? Store.safeJsonParse(cookieRaw) : null;

            // 2. Try localStorage
            let lsObj = null;
            try {
                const raw = localStorage.getItem(SESSION_STORAGE_KEY);
                if (raw) lsObj = Store.safeJsonParse(raw);
            } catch (e) { }

            // Cookie takes precedence (first-party, server-readable)
            const state = cookieObj || lsObj || null;
            if (state && typeof state === 'object' && state.session_id) {
                return state;
            }
            return null;
        },

        /**
         * Persist session state to cookie + localStorage.
         */
        _write: function (state) {
            if (!state || typeof state !== 'object') return;
            const json = JSON.stringify(state);
            // Session cookie: expires when browser closes OR after 24h (whichever first).
            // The inactivity timeout is enforced in touch(), not via cookie expiry.
            Store.setCookie(SESSION_COOKIE_NAME, json, 1);
            try {
                localStorage.setItem(SESSION_STORAGE_KEY, json);
            } catch (e) { }
            this._state = state;
        },

        /**
         * Clear session state (consent denial).
         */
        clear: function () {
            Store.removeCookie(SESSION_COOKIE_NAME);
            try { localStorage.removeItem(SESSION_STORAGE_KEY); } catch (e) { }
            try { sessionStorage.removeItem(SESSION_STORAGE_KEY); } catch (e) { }
            this._state = null;
        },

        /**
         * One-time migration: seed session_number from old attribution session_count.
         */
        _migrateSeed: function () {
            const attribution = Store.getData();
            if (attribution && typeof attribution.session_count === 'number' && attribution.session_count > 0) {
                return attribution.session_count;
            }
            return 0;
        },

        /**
         * Create a brand-new session, incrementing session_number.
         */
        _createSession: function (previousNumber) {
            const now = Date.now();
            const state = {
                session_id: Identity.eventId('sess'),
                session_number: (previousNumber || 0) + 1,
                session_started_at: now,
                last_activity_at: now
            };
            this._write(state);

            if (DEBUG_ENABLED) {
                console.log('[ClickTrail] New session created:', state.session_id, 'number:', state.session_number);
            }

            return state;
        },

        /**
         * Core method: call on every page view / tracked event.
         * - If no session exists → create one (migrate seed from old session_count).
         * - If last_activity_at is older than 30 min → new session.
         * - Otherwise → reuse current session, update last_activity_at.
         */
        touch: function () {
            const now = Date.now();
            let state = this._state || this._read();

            if (!state) {
                // First-ever session — try to seed from old attribution session_count
                const seed = this._migrateSeed();
                state = this._createSession(seed);
                return state;
            }

            const lastActivity = Number(state.last_activity_at || 0);
            const elapsed = now - lastActivity;

            if (elapsed > SESSION_TIMEOUT_MS) {
                // Inactivity timeout → new session
                state = this._createSession(state.session_number || 0);
                return state;
            }

            // Active session — update heartbeat
            state.last_activity_at = now;
            this._write(state);
            return state;
        },

        /**
         * Get current session state without side effects.
         */
        get: function () {
            if (this._state) return this._state;
            const stored = this._read();
            if (stored) {
                this._state = stored;
                return stored;
            }
            return null;
        },

        /**
         * Get session fields formatted for dataLayer / payloads.
         * Keeps backward compat: session_count = session_number.
         */
        getPayload: function () {
            const state = this.get();
            if (!state) return {};
            return {
                session_id: state.session_id,
                session_number: state.session_number,
                session_count: state.session_number, // backward compat alias
                session_started_at: state.session_started_at,
                last_activity_at: state.last_activity_at
            };
        }
    };

    // --- 5. MAIN ATTRIBUTION LOGIC ---
    // Preserving original class logic but using Store
    class ClickTrailAttribution {
        constructor() {
            // Anti-Bot Protection
            if (BotDetector.isBot()) {
                if (DEBUG_ENABLED) {
                    console.log('[ClickTrail] Bot detected, attribution paused.');
                }
                return;
            }
            this.hasRunAttribution = false;
            this.init();
        }

        init() {
            Store.migrateCookieScope();
            const requiresConsent = CONFIG.requireConsent === true || CONFIG.requireConsent === '1';
            this.bindConsentListener();
            const consent = this.getConsent();
            if (!requiresConsent || (consent && consent.resolved && consent.marketing)) {
                PendingCapture.save();
            }

            if (consent && consent.resolved) {
                if (consent.marketing) {
                    this.runAttribution();
                    return;
                }

                this.handleConsentDenied();
                return;
            }

            if (requiresConsent) {
                return;
            }

            this.runAttribution();
        }

        bindConsentListener() {
            document.addEventListener('ct:consentResolved', (event) => {
                const detail = event && event.detail ? event.detail : {};
                if (detail.granted) {
                    if (!this.hasRunAttribution) {
                        this.runAttribution();
                    }
                    return;
                }

                this.handleConsentDenied();
            });
        }

        getConsent() {
            return readConsent();
        }

        canCapture() {
            return liveConsentAllows();
        }

        handleConsentDenied() {
            const existingData = Store.getData() || {};
            Store.clearData();
            PendingCapture.clear();
            SessionManager.clear();
            Identity.clear();
            Injector.clear();
            Decorator.restore();
            WhatsAppRef.forget();
            // Legacy key written unconditionally in 1.10.2 and earlier; nothing reads it.
            try { localStorage.removeItem('clicutcl_js_last_seen'); } catch (e) {}
            API.install({ withIdentity: false });
            this.hasRunAttribution = false;

            if (DEBUG_ENABLED && Object.keys(existingData).length) {
                console.log('[ClickTrail] Attribution cleared after consent denial.');
            }
        }

        runAttribution() {
            if (!this.canCapture()) {
                this.handleConsentDenied();
                return;
            }
            this.hasRunAttribution = true;
            // Live consent allows capture: bring a cookie Safari dropped back from the mirror before anything reads it.
            Store.restoreCookieFromMirror();
            let currentParams = Store.getQueryParams();
            let referrer = document.referrer;

            // Phase 2: if this page has no attribution signal, promote the pending capture.
            // The pending capture exists only when consent was not required or was already granted
            // on the landing page. With required consent still pending nothing is stored, so a visitor
            // who navigates before answering the banner intentionally loses the pre-consent click ID.
            if (!this.hasTouchQuerySignal(currentParams)) {
                const pending = PendingCapture.read();
                if (pending && pending.params) {
                    // Pending is base; current page params override (a fresh UTM on page 2 wins last-touch).
                    currentParams = Object.assign({}, pending.params, currentParams);
                    if (!referrer && pending.referrer) {
                        referrer = pending.referrer;
                    }
                    if (DEBUG_ENABLED) {
                        console.log('[ClickTrail] Promoted pending capture from sessionStorage.');
                    }
                }
            }

            // Cross-domain token support
            if (CONFIG.linkAppendToken) {
                const tokenParam = CONFIG.tokenParam || 'ct_token';
                const tokenValue = currentParams[tokenParam];
                if (tokenValue) {
                    Store.verifySignedToken(tokenValue).then((tokenData) => {
                        if (!this.canCapture()) {
                            return;
                        }
                        if (!tokenData) {
                            return;
                        }

                        let stored = Store.getData({ includeHistory: true }) || {};
                        const now = new Date().toISOString();

                        // Merge token data without overwriting existing values.
                        Object.keys(tokenData).forEach((k) => {
                            if (!stored[k]) stored[k] = tokenData[k];
                        });
                        stored.lt_touch_timestamp = now;
                        stored.lt_landing_page = redactSensitiveQuery(window.location.href);
                        Store.saveData(stored);
                        API.install();
                        Store.prepareSignedToken(stored);
                    });
                }
            }

            const touch = this.resolveTouch(currentParams, referrer);
            const hasAttributionSignal = touch.hasSignal;

            let storedData = Store.getData({ includeHistory: true }) || {};
            let shouldPersist = false;

            if (this.mergeTopLevelIdentifiers(storedData, BrowserIdentifiers.collect(currentParams))) {
                shouldPersist = true;
            }

            if (hasAttributionSignal) {
                const fields = touch.fields;
                const now = new Date().toISOString();

                // First Touch
                if (!this.hasFirstTouch(storedData)) {
                    this.applyTouch('ft', storedData, fields, now);
                }

                // Last Touch (Always update on signal)
                this.applyTouch('lt', storedData, fields, now);
                applyClickIdSelection(storedData, fields, now);

                shouldPersist = true;
            }

            if (shouldPersist) {
                Store.saveData(storedData);
                storedData = Store.getData() || storedData;
                // Pending capture fulfilled — clear so it isn't re-promoted on subsequent pages.
                PendingCapture.clear();
            }
            // Only the save above needs the browser-only history; nothing below may push it.
            delete storedData[CLICK_ID_HISTORY_KEY];

            // Touch session (creates or resumes based on 30-min inactivity)
            const session = SessionManager.touch();

            // Expose API
            API.install(); // Re-announce with fresh data

            // Run Injector
            Injector.install();

            // Run Decorator
            Decorator.install();

            // Push to DataLayer
            window.dataLayer = window.dataLayer || [];
            const identity = Identity.get();
            const pageEventId = Identity.eventId('pv');
            const pageTouch = (key) => storedData['lt_' + key] || storedData['ft_' + key] || storedData[key] || '';
            const pageClickIds = {};
            ['gclid', 'wbraid', 'gbraid', 'fbclid', 'ttclid', 'msclkid', 'twclid', 'li_fat_id', 'sccid', 'epik'].forEach((key) => {
                const value = storedData[key] || storedData['lt_' + key] || storedData['ft_' + key] || '';
                if (value) pageClickIds[key] = value;
            });
            window.dataLayer.push(toDataLayerPush({
                event: 'ct_page_view',
                event_id: pageEventId,
                session_id: session ? session.session_id : identity.session_id,
                session_number: session ? session.session_number : undefined,
                visitor_id: identity.visitor_id,
                ct_attribution: storedData,
                marketing_trail: {
                    schema_version: 1,
                    event_id: 'evt_' + pageEventId,
                    trail_id: identity.visitor_id ? 'trl_' + identity.visitor_id : '',
                    anonymous_id: identity.visitor_id ? 'anon_' + identity.visitor_id : '',
                    lead_id: '',
                    workspace_id: '',
                    site_id: CONFIG.siteId ? String(CONFIG.siteId) : '',
                    event_name: 'page_view',
                    occurred_at: new Date().toISOString(),
                    landing_page: pageTouch('landing_page') || window.location.pathname,
                    referrer: pageTouch('referrer') || redactSensitiveQuery(document.referrer || ''),
                    source: pageTouch('source'),
                    medium: pageTouch('medium'),
                    campaign: pageTouch('campaign'),
                    click_ids: pageClickIds,
                    consent: {
                        analytics: !!(this.getConsent() && this.getConsent().analytics),
                        advertising: !!(this.getConsent() && this.getConsent().marketing)
                    },
                    form: { provider: '', form_id: '' }
                }
            }));

            this.initFormListeners(storedData);
            this.initWhatsAppListener(storedData);
            Store.prepareSignedToken(storedData);
            // After every script write of this page load (restore, touch, identifiers): upgrade the cookie to an HTTP-set one.
            Store.reissueCookie();
        }

        hasTouchQuerySignal(params) {
            return TOUCH_QUERY_KEYS.some((key) => !!params[key]) ||
                CLICK_ID_SIGNAL_KEYS.some((key) => !!params[key]);
        }

        resolveTouch(params, referrer) {
            // An ignored payment/checkout referrer counts like a same-site one: it
            // never forms a touch or a channel. URL UTMs and click IDs still do.
            if (isIgnoredReferrer(referrer)) {
                referrer = '';
            }

            if (this.hasTouchQuerySignal(params)) {
                const fields = this.mapQueryFields(params);
                if (Object.keys(fields).length > 0) {
                    fields.channel = resolveChannelLabel(params, referrer);
                }
                return {
                    hasSignal: Object.keys(fields).length > 0,
                    fields: fields
                };
            }

            const fields = this.mapReferrerFields(referrer);
            if (Object.keys(fields).length > 0) {
                fields.channel = resolveChannelLabel(params, referrer);
            }
            return {
                hasSignal: Object.keys(fields).length > 0,
                fields: fields
            };
        }

        hasFirstTouch(data) {
            if (!data || typeof data !== 'object') {
                return false;
            }

            return TOUCH_FIELD_KEYS.some(function (key) { return !!data['ft_' + key]; }) ||
                CLICK_ID_KEYS.some(function (key) { return !!data['ft_' + key]; });
        }

        applyTouch(prefix, data, fields, timestamp) {
            if (prefix === 'lt') {
                // A new last touch replaces the old one: drop every touch field and click ID it lacks.
                // Top-level click IDs and click_id_history are not touched here.
                TOUCH_FIELD_KEYS.concat(['channel', 'referrer'], CLICK_ID_KEYS).forEach((key) => {
                    delete data[prefix + '_' + key];
                });
                // Legacy alias of lt_sccid (normalized to lt_sccid on read).
                delete data.lt_sc_click_id;
            }
            // Apply mapped fields to data with prefix
            for (const [key, val] of Object.entries(fields)) {
                if (val) data[prefix + '_' + key] = val;
            }
            data[prefix + '_touch_timestamp'] = timestamp;
            if (prefix === 'ft' && !data[prefix + '_landing_page']) {
                data[prefix + '_landing_page'] = redactSensitiveQuery(window.location.href);
            } else if (prefix === 'lt') {
                data[prefix + '_landing_page'] = redactSensitiveQuery(window.location.href);
            }
        }

        mergeTopLevelIdentifiers(data, identifiers) {
            if (!data || typeof data !== 'object' || !identifiers || typeof identifiers !== 'object') {
                return false;
            }

            let changed = false;
            Object.entries(identifiers).forEach(([key, value]) => {
                if (!value) return;
                if (data[key] === value) return;
                data[key] = value;
                changed = true;
            });

            return changed;
        }

        mapQueryFields(params) {
            const out = {};

            TOUCH_QUERY_KEYS.forEach((queryKey) => {
                const fieldKey = TOUCH_QUERY_FIELD_MAP[queryKey];
                const value = sanitizeValue(params[queryKey] || '', 128);
                if (value) {
                    out[fieldKey] = value;
                }
            });

            CLICK_ID_KEYS.forEach((key) => {
                const value = sanitizeValue(
                    key === 'sccid'
                        ? (params.sccid || params.sc_click_id || '')
                        : (params[key] || ''),
                    key.indexOf('gad_') === 0 ? 128 : CLICK_ID_MAX_LENGTH
                );
                if (value) {
                    out[key] = value;
                }
            });

            // A paid click or marker without UTMs still says how the visit was paid for (#231).
            if ((out.gclid || out.gbraid || out.wbraid || out.gad_source || out.oppref) && !out.medium) out.medium = 'cpc';
            if (out.oppref && !out.source) out.source = 'chatgpt';

            return out;
        }

        mapReferrerFields(referrer) {
            const externalReferrer = getExternalReferrerDetails(referrer);
            if (!externalReferrer) {
                return {};
            }

            const classification = classifyReferrerHost(externalReferrer.host);
            if (!classification) {
                return {};
            }

            return {
                source: sanitizeValue(classification.source, 128),
                medium: sanitizeValue(classification.medium, 128),
                referrer: externalReferrer.referrer
            };
        }

        initFormListeners(data) {
            // Listener logic (Contact Form 7, etc) - bridging to DataLayer for submission events
            if (Array.isArray(CONFIG.disabledForms) && CONFIG.disabledForms.includes('cf7')) return;
            document.addEventListener('wpcf7mailsent', (e) => {
                this.pushDL('cf7', e.detail.contactFormId, data);
            });
            // ... (other listeners from original file can be preserved or simplified)
        }

        pushDL(provider, id, data) {
            // The listener can outlive a consent withdrawal. Re-check the live
            // bridge state before creating a lead dataLayer entry.
            if (!this.canCapture()) return;

            window.dataLayer.push(toDataLayerPush({
                event: 'lead_submit',
                form_provider: provider,
                form_id: id,
                attribution: data
            }));
            // Session evidence for `thank_you_lead = fallback`: a lead was already counted in this tab.
            // Holds no form content and is cleared on consent withdrawal.
            try { sessionStorage.setItem('ct_lead_seen', '1'); } catch (e) {}
        }

        initWhatsAppListener(data) {
            if (!CONFIG.enableWhatsapp) return;

            const requiresConsent = CONFIG.requireConsent === true || CONFIG.requireConsent === '1';
            const consent = this.getConsent();
            if (consent && consent.resolved && !consent.marketing) {
                return;
            }
            if (requiresConsent) {
                if (!consent || !consent.marketing) {
                    return;
                }
            }

            const appendAttr = CONFIG.whatsappAppendAttribution === true || CONFIG.whatsappAppendAttribution === '1';
            if (!appendAttr) return;

            // Withdrawal followed by a new grant runs attribution again; one set of listeners is enough.
            if (!this.whatsAppListening) {
                this.whatsAppListening = true;
                this.bindWhatsAppHandler();
            }

        }

        bindWhatsAppHandler() {
            const handler = (evt) => {
                // Cheap exits first: this also runs on every mouseover.
                const a = evt.target && typeof evt.target.closest === 'function' ? evt.target.closest('a') : null;
                if (!a) return;

                // The listener can outlive a consent withdrawal. Do not append
                // a reference to the outbound URL after marketing is denied.
                if (!this.canCapture()) return;

                const current = a.getAttribute('href');
                if (!current) return;
                // Same bookkeeping as Decorator.decorateAnchor, so Decorator.restore() covers it.
                const href = current === a.getAttribute('data-clicutcl-decorated')
                    ? a.getAttribute('data-clicutcl-href')
                    : current;

                let url;
                try {
                    url = new URL(href, window.location.href);
                } catch (e) {
                    return;
                }

                // The href (or the stored original it is restored from) comes from the DOM: re-validate
                // the parsed URL here, at the sinks below, and only ever write url.toString() of it.
                // Only https and whatsapp: links, and for https only the WhatsApp hosts.
                if (url.protocol !== 'https:' && url.protocol !== 'whatsapp:') return;
                if (url.protocol === 'https:' && WHATSAPP_HOSTS.indexOf(url.hostname) === -1) return;

                // Pointer or focus on the link only warms the code up, so the click finds it ready.
                if (evt.type === 'mouseover' || evt.type === 'focusin' || evt.type === 'pointerdown') {
                    WhatsAppRef.ensure();
                    return;
                }

                const code = WhatsAppRef.current();
                if (!code) {
                    // Never send a reference the server has not confirmed for this attribution.
                    WhatsAppRef.ensure();
                    if (a.hasAttribute('data-clicutcl-wa-ref')) {
                        a.setAttribute('href', url.toString());
                        a.removeAttribute('data-clicutcl-href');
                        a.removeAttribute('data-clicutcl-decorated');
                        a.removeAttribute('data-clicutcl-wa-ref');
                    }
                    return;
                }

                const text = url.searchParams.get('text') || '';
                const glue = text ? '\n\n' : '';
                url.searchParams.set('text', text + glue + 'Ref: CT-' + code);
                a.setAttribute('data-clicutcl-href', href);
                a.setAttribute('data-clicutcl-decorated', url.toString());
                a.setAttribute('data-clicutcl-wa-ref', 'CT-' + code);
                a.setAttribute('href', url.toString());
            };

            document.addEventListener('click', handler, true);
            document.addEventListener('touchstart', handler, { capture: true, passive: true });
            document.addEventListener('mouseover', handler, { capture: true, passive: true });
            document.addEventListener('focusin', handler, true);
            document.addEventListener('pointerdown', handler, { capture: true, passive: true });

            // Touch screens give a tap too little time to register: the first touch anywhere on a page
            // that holds a WhatsApp link is the warm-up there. A page view alone registers nothing.
            const warmOnTouch = () => {
                document.removeEventListener('touchstart', warmOnTouch, true);
                if (this.canCapture() && pageHasWhatsAppLink()) WhatsAppRef.ensure();
            };
            document.addEventListener('touchstart', warmOnTouch, { capture: true, passive: true });
        }
    }

    // Boot
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => new ClickTrailAttribution());
    } else {
        new ClickTrailAttribution();
    }

})();
