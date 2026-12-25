(function () {
    'use strict';

    const CONSENT_COOKIE = (
        window.clicutclConsentL10n && window.clicutclConsentL10n.cookieName
            ? String(window.clicutclConsentL10n.cookieName)
            : (
                window.ctConsentBridgeConfig && window.ctConsentBridgeConfig.cookieName
                    ? String(window.ctConsentBridgeConfig.cookieName)
                    : 'ct_consent'
            )
    );
    const CONSENT_DAYS = 365;

    class ClickTrailConsent {
        constructor() {
            this.init();
        }

        init() {
            if (!this.hasConsentDecision()) {
                this.showBanner();
            } else {
                const consent = this.getConsent();
                this.pushConsentToDataLayer(consent);
                this.syncBridgeFromConsent(consent, 'plugin-cookie');
            }
        }

        hasConsentDecision() {
            if (!this.getCookie(CONSENT_COOKIE)) return false;
            // Under the server cookie's name the bridge keeps defaults and refusals there too: only a grant is an answer.
            const config = window.ctConsentBridgeConfig;
            const bridge = window.ClickTrailConsent;
            if (!config || CONSENT_COOKIE !== config.serverCookieName || !bridge) return true;
            const state = bridge.getState();
            return state.marketing && ['mode-default-granted', 'timeout-fallback-granted'].indexOf(state.source) === -1;
        }

        getConsent() {
            const cookie = this.getCookie(CONSENT_COOKIE);
            if (cookie) {
                // Tokens first: JSON.parse accepts `1` and `true`, which carry no `marketing` key.
                const lowered = String(cookie).trim().toLowerCase();
                if (lowered === 'granted' || lowered === '1' || lowered === 'true' || lowered === 'yes') {
                    return { analytics: true, marketing: true };
                }
                try {
                    return JSON.parse(cookie) || { analytics: false, marketing: false };
                } catch (e) {
                    return { analytics: false, marketing: false };
                }
            }
            return { analytics: false, marketing: false };
        }

        showBanner() {
            const l10n = window.clicutclConsentL10n || {
                bannerText: 'We use cookies to improve your experience and analyze traffic.',
                readMore: 'Read more',
                acceptAll: 'Accept All',
                rejectEssential: 'Reject Non-Essential',
                privacyUrl: '/privacy-policy'
            };

            const banner = document.createElement('div');
            banner.id = 'ct-consent-banner';
            banner.setAttribute('role', 'dialog');
            banner.setAttribute('aria-live', 'polite');

            const content = document.createElement('div');
            content.className = 'ct-consent-content';

            const paragraph = document.createElement('p');
            paragraph.textContent = String(l10n.bannerText || '') + ' ';

            const link = document.createElement('a');
            link.textContent = String(l10n.readMore || '');
            const rawUrl = String(l10n.privacyUrl || '#');
            link.href = /^https?:\/\//i.test(rawUrl) ? rawUrl : '#';
            link.target = '_blank';
            link.rel = 'noopener noreferrer';
            paragraph.appendChild(link);

            const actions = document.createElement('div');
            actions.className = 'ct-consent-actions';

            const acceptBtn = document.createElement('button');
            acceptBtn.id = 'ct-accept-all';
            acceptBtn.className = 'ct-btn-primary';
            acceptBtn.textContent = String(l10n.acceptAll || '');
            acceptBtn.addEventListener('click', () => this.handleAccept());

            const rejectBtn = document.createElement('button');
            rejectBtn.id = 'ct-reject-all';
            rejectBtn.className = 'ct-btn-secondary';
            rejectBtn.textContent = String(l10n.rejectEssential || '');
            rejectBtn.addEventListener('click', () => this.handleReject());

            actions.appendChild(acceptBtn);
            actions.appendChild(rejectBtn);
            content.appendChild(paragraph);
            content.appendChild(actions);
            banner.appendChild(content);
            document.body.appendChild(banner);
        }

        hideBanner() {
            const banner = document.getElementById('ct-consent-banner');
            if (banner) banner.remove();
        }

        setConsent(preferences, source = 'plugin-banner') {
            const value = JSON.stringify(preferences);
            this.setCookie(CONSENT_COOKIE, value, CONSENT_DAYS);
            this.pushConsentToDataLayer(preferences);
            this.syncBridgeFromConsent(preferences, source);
        }

        handleAccept() {
            const prefs = { analytics: true, marketing: true };
            this.setConsent(prefs, 'plugin-banner');
            this.hideBanner();
        }

        handleReject() {
            const prefs = { analytics: false, marketing: false };
            this.setConsent(prefs, 'plugin-banner');
            this.hideBanner();
        }

        syncBridgeFromConsent(preferences, source) {
            if (typeof window.ClickTrailConsent === 'undefined') {
                return;
            }

            if (typeof window.ClickTrailConsent.update === 'function') {
                window.ClickTrailConsent.update(preferences, source || 'plugin-cookie');
                return;
            }

            const granted = !!(preferences && (preferences.analytics || preferences.marketing));
            if (granted) {
                window.ClickTrailConsent.grant(source || 'plugin-cookie');
            } else {
                window.ClickTrailConsent.deny(source || 'plugin-cookie');
            }
        }

        pushConsentToDataLayer(preferences) {
            window.dataLayer = window.dataLayer || [];

            // Push event
            // window.dataLayer.push({
            //     event: 'ct_consent_update',
            //     ct_consent: preferences
            // });

            // Google Consent Mode v2 (Basic)
            // If GTM is used, this helps. 
            // Note: Ideally this should run BEFORE GTM loads, but as a plugin we might load later.
            // Users should use the GTM template or we hook high in head.
            function gtag() { window.dataLayer.push(arguments); }

            const consentMode = {
                'analytics_storage': preferences.analytics ? 'granted' : 'denied',
                'ad_storage': preferences.marketing ? 'granted' : 'denied',
                'ad_user_data': preferences.marketing ? 'granted' : 'denied',
                'ad_personalization': preferences.marketing ? 'granted' : 'denied'
            };

            gtag('consent', 'update', consentMode);
            // The bridge ranks the banner's answer itself (syncBridgeFromConsent), so it skips this copy.
            const detail = Object.assign({ ct_source: 'clicktrail-banner' }, consentMode);
            document.dispatchEvent(new CustomEvent('ct:gtmConsentUpdate', { detail: detail }));
        }

        coversHost(domain) {
            const host = String(window.location.hostname || '').toLowerCase();
            return !!domain && (host === domain || host.endsWith('.' + domain));
        }

        // Browsers refuse `domain=` on a public suffix: prove the domain is accepted before relying on it.
        cookieDomainAttr() {
            const domain = String((window.clicutclConsentL10n && window.clicutclConsentL10n.cookieDomain) || '').toLowerCase();
            if (!this.coversHost(domain)) return '';
            if (this.domainProbe === undefined) {
                const secure = window.location.protocol === 'https:' ? '; Secure' : '';
                try {
                    document.cookie = 'ct_scope_probe=1; domain=' + domain + '; path=/; SameSite=Lax' + secure;
                    this.domainProbe = /(^|;\s*)ct_scope_probe=1(;|$)/.test(document.cookie);
                    document.cookie = 'ct_scope_probe=; expires=Thu, 01 Jan 1970 00:00:00 GMT; Max-Age=0; domain=' + domain + '; path=/; SameSite=Lax' + secure;
                } catch (e) {
                    this.domainProbe = false;
                    try {
                        document.cookie = 'ct_scope_probe=; expires=Thu, 01 Jan 1970 00:00:00 GMT; Max-Age=0; domain=' + domain + '; path=/; SameSite=Lax' + secure;
                    } catch (ignore) {
                        // Nothing more to clean up.
                    }
                }
            }
            return this.domainProbe ? '; domain=' + domain : '';
        }

        // Every scope this origin may hold a copy in: host-only, the configured domain and the last domain it wrote
        // (marker). No probe: expiring a domain cookie that cannot exist is harmless.
        allAttrs() {
            const attrs = [''];
            const add = (domain) => {
                domain = String(domain || '').toLowerCase();
                if (this.coversHost(domain) && attrs.indexOf('; domain=' + domain) === -1) attrs.push('; domain=' + domain);
            };
            add(window.clicutclConsentL10n && window.clicutclConsentL10n.cookieDomain);
            try {
                add(window.localStorage.getItem('ct_cookie_scope'));
            } catch (e) {
                // Marker unreadable: the configured domain still covers the common case.
            }
            return attrs;
        }

        expireVariant(name, attr) {
            const secure = window.location.protocol === 'https:' ? '; Secure' : '';
            document.cookie = name + '=; expires=Thu, 01 Jan 1970 00:00:00 GMT; Max-Age=0' + attr + '; path=/; SameSite=Lax' + secure;
        }

        setCookie(name, value, days) {
            let expires = "";
            if (days) {
                const date = new Date();
                date.setTime(date.getTime() + (days * 24 * 60 * 60 * 1000));
                expires = "; expires=" + date.toUTCString();
            }
            const secureFlag = window.location.protocol === 'https:' ? '; Secure' : '';
            const domainAttr = this.cookieDomainAttr();
            const scopes = this.allAttrs(); // before the marker below is overwritten
            document.cookie = name + "=" + encodeURIComponent(value || "") + expires + domainAttr + "; path=/; SameSite=Lax" + secureFlag;
            if (domainAttr) {
                try {
                    // Lets clicutcl-attribution.js expire this cookie if the scope changes later.
                    window.localStorage.setItem('ct_cookie_scope', domainAttr.slice('; domain='.length));
                } catch (e) {
                    // Best effort.
                }
            }
            // A stale copy in the other scope would shadow this decision in document.cookie and in PHP $_COOKIE.
            scopes.forEach((attr) => { if (attr !== domainAttr) this.expireVariant(name, attr); });
        }

        getCookie(name) {
            const nameEQ = name + "=";
            const ca = document.cookie.split(';');
            for (let i = 0; i < ca.length; i++) {
                let c = ca[i];
                while (c.charAt(0) === ' ') c = c.substring(1, c.length);
                if (c.indexOf(nameEQ) === 0) {
                    const value = c.substring(nameEQ.length, c.length);
                    try {
                        return decodeURIComponent(value);
                    } catch (e) {
                        return value;
                    }
                }
            }
            return null;
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => new ClickTrailConsent());
    } else {
        new ClickTrailConsent();
    }

})();
