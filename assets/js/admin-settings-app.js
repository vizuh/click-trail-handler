(function (wp, config) {
    'use strict';

    if (!wp || !wp.element || !wp.components) {
        return;
    }

    var el = wp.element.createElement;
    var useState = wp.element.useState;
    var useEffect = wp.element.useEffect;
    var __ = wp.i18n && wp.i18n.__ ? wp.i18n.__ : function (s) { return s; };

    var Button = wp.components.Button;
    var Notice = wp.components.Notice;
    var Spinner = wp.components.Spinner;
    var TextControl = wp.components.TextControl;
    var TextareaControl = wp.components.TextareaControl;
    var ToggleControl = wp.components.ToggleControl;
    var SelectControl = wp.components.SelectControl;

    function deepClone(value) {
        try {
            return JSON.parse(JSON.stringify(value || {}));
        } catch (e) {
            return {};
        }
    }

    function getIn(obj, path, fallback) {
        var parts = String(path || '').split('.');
        var cursor = obj;
        var i;

        for (i = 0; i < parts.length; i++) {
            if (!cursor || typeof cursor !== 'object' || !(parts[i] in cursor)) {
                return fallback;
            }
            cursor = cursor[parts[i]];
        }

        return cursor;
    }

    function setIn(obj, path, value) {
        var parts = String(path || '').split('.');
        var cursor = obj;
        var i;

        for (i = 0; i < parts.length - 1; i++) {
            if (!cursor[parts[i]] || typeof cursor[parts[i]] !== 'object') {
                cursor[parts[i]] = {};
            }
            cursor = cursor[parts[i]];
        }

        cursor[parts[parts.length - 1]] = value;
    }

    function postAjax(action, payload) {
        var body = new URLSearchParams();
        body.set('action', action);
        body.set('nonce', String(config.nonce || ''));
        Object.keys(payload || {}).forEach(function (key) {
            body.set(key, payload[key]);
        });

        return fetch(String(config.ajaxUrl || ''), {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
            },
            body: body.toString()
        }).then(function (res) {
            return res.json();
        });
    }

    function settingLabel(label, badge) {
        if (!badge) {
            return label;
        }

        return el('span', { className: 'clicktrail-setting-label' }, [
            el('span', { key: 'text' }, label),
            el('span', {
                key: 'badge',
                className: 'clicktrail-card__tag clicktrail-card__tag--recommended'
            }, badge)
        ]);
    }

    function wrapControl(key, control, disabled) {
        return el('div', {
            key: key,
            className: 'clicktrail-setting-block' + (disabled ? ' is-disabled' : '')
        }, control);
    }

    function AppCard(props) {
        var collapseState = useState(!!props.collapsed);
        var collapsed = collapseState[0];
        var setCollapsed = collapseState[1];
        var collapsible = !!props.collapsible;
        var classes = ['clicktrail-card'];

        if (collapsible) {
            classes.push('clicktrail-card--collapsible');
        }
        if (collapsed) {
            classes.push('is-collapsed');
        }

        function toggle() {
            if (collapsible) {
                setCollapsed(!collapsed);
            }
        }

        return el('section', {
            className: classes.join(' '),
            id: props.sectionId || undefined,
            tabIndex: props.sectionId ? '-1' : undefined
        }, [
            collapsible
                ? el('button', {
                    key: 'header',
                    type: 'button',
                    className: 'clicktrail-card__header',
                    onClick: toggle,
                    'aria-expanded': collapsed ? 'false' : 'true'
                }, [
                    el('span', { key: 'main', className: 'clicktrail-card__header-main' }, [
                        el('span', {
                            key: 'icon',
                            className: 'clicktrail-card__icon dashicons ' + (props.icon || 'dashicons-admin-generic'),
                            'aria-hidden': 'true'
                        }),
                        el('span', { key: 'heading', className: 'clicktrail-card__heading' }, [
                            el('span', { key: 'title', className: 'clicktrail-card__title' }, props.title || ''),
                            props.description
                                ? el('span', { key: 'desc', className: 'clicktrail-card__description' }, props.description)
                                : null
                        ])
                    ]),
                    el('span', { key: 'meta', className: 'clicktrail-card__meta' }, [
                        props.tag
                            ? el('span', {
                                key: 'tag',
                                className: 'clicktrail-card__tag ' + (props.tagClass || 'clicktrail-card__tag--muted')
                            }, props.tag)
                            : null,
                        el('span', {
                            key: 'chevron',
                            className: 'clicktrail-card__chevron dashicons dashicons-arrow-down-alt2',
                            'aria-hidden': 'true'
                        })
                    ])
                ])
                : el('div', {
                    key: 'header',
                    className: 'clicktrail-card__header clicktrail-card__header--static'
                }, [
                    el('span', { key: 'main', className: 'clicktrail-card__header-main' }, [
                        el('span', {
                            key: 'icon',
                            className: 'clicktrail-card__icon dashicons ' + (props.icon || 'dashicons-admin-generic'),
                            'aria-hidden': 'true'
                        }),
                        el('span', { key: 'heading', className: 'clicktrail-card__heading' }, [
                            el('span', { key: 'title', className: 'clicktrail-card__title' }, props.title || ''),
                            props.description
                                ? el('span', { key: 'desc', className: 'clicktrail-card__description' }, props.description)
                                : null
                        ])
                    ]),
                    el('span', { key: 'meta', className: 'clicktrail-card__meta' }, [
                        props.tag
                            ? el('span', {
                                key: 'tag',
                                className: 'clicktrail-card__tag ' + (props.tagClass || 'clicktrail-card__tag--muted')
                            }, props.tag)
                            : null
                    ])
                ]),
            el('div', { key: 'body', className: 'clicktrail-card__body clicktrail-card__body--react' }, props.children)
        ]);
    }

    function SummaryBar(props) {
        return el('div', { className: 'clicktrail-summary-bar' }, (props.items || []).map(function (item) {
            return el('div', {
                key: item.key,
                className: 'clicktrail-status-pill clicktrail-status-pill--' + item.tone
            }, [
                el('span', { key: 'dot', className: 'clicktrail-status-pill__dot', 'aria-hidden': 'true' }),
                el('span', { key: 'text', className: 'clicktrail-status-pill__text' }, [
                    el('strong', { key: 'label' }, item.label + ':'),
                    ' ',
                    item.value
                ])
            ]);
        }));
    }

    function InlineNotice(props) {
        return el('div', {
            className: 'clicktrail-inline-notice' + (props.warning ? ' clicktrail-inline-notice--warning' : '')
        }, [
            el('span', {
                key: 'icon',
                className: 'dashicons ' + (props.icon || 'dashicons-info-outline'),
                'aria-hidden': 'true'
            }),
            el('span', { key: 'text' }, props.text || '')
        ]);
    }

    // UTM link builder (#261). The server builds the link and runs the existing classifier
    // (Gf_Channel_Resolver) through clicutcl_build_utm_link; nothing is stored or sent off the site.
    var UTM_FIELDS = ['url', 'source', 'medium', 'campaign', 'term', 'content'];

    function utmFieldLabel(field) {
        return {
            url: __('Landing page URL', 'click-trail-handler'),
            source: __('Source (utm_source)', 'click-trail-handler'),
            medium: __('Medium (utm_medium)', 'click-trail-handler'),
            campaign: __('Campaign (utm_campaign)', 'click-trail-handler'),
            term: __('Term (utm_term, optional)', 'click-trail-handler'),
            content: __('Content (utm_content, optional)', 'click-trail-handler')
        }[field] || field;
    }

    function utmErrorText(field, code) {
        var label = utmFieldLabel(field);
        if (code === 'required') {
            return __('Required:', 'click-trail-handler') + ' ' + label;
        }
        if (code === 'scheme') {
            return __('Use an http:// or https:// landing page URL.', 'click-trail-handler');
        }
        if (code === 'credentials') {
            return __('Remove the user name and password from the landing page URL.', 'click-trail-handler');
        }
        return __('Not a valid value (control characters or a malformed URL):', 'click-trail-handler') + ' ' + label;
    }

    function utmFieldHelp(field) {
        return {
            url: __('The page people land on after the click.', 'click-trail-handler'),
            source: __('Who sends the traffic, for example google, facebook or newsletter.', 'click-trail-handler'),
            medium: __('The kind of traffic, for example cpc, paid_social or email.', 'click-trail-handler'),
            campaign: __('Your name for the campaign, for example spring-sale.', 'click-trail-handler'),
            term: __('The paid keyword, if there is one.', 'click-trail-handler'),
            content: __('Tells apart ads or links in the same campaign.', 'click-trail-handler')
        }[field] || '';
    }

    function UtmLinkBuilder() {
        var valuesState = useState({});
        var values = valuesState[0];
        var setValues = valuesState[1];
        var resultState = useState(null);
        var result = resultState[0];
        var setResult = resultState[1];
        var errorsState = useState({});
        var errors = errorsState[0];
        var setErrors = errorsState[1];
        var busyState = useState(false);
        var busy = busyState[0];
        var setBusy = busyState[1];
        var copyState = useState('');
        var copyStatus = copyState[0];
        var setCopyStatus = copyState[1];

        function change(field, value) {
            setValues(function (prev) {
                var next = Object.assign({}, prev);
                next[field] = value;
                return next;
            });
            setResult(null);
            setCopyStatus('');
        }

        function build(event) {
            if (event && typeof event.preventDefault === 'function') {
                event.preventDefault();
            }
            var payload = {};
            UTM_FIELDS.forEach(function (field) {
                payload[field] = String(values[field] || '');
            });
            setBusy(true);
            setErrors({});
            setResult(null);
            setCopyStatus('');
            postAjax('clicutcl_build_utm_link', payload)
                .then(function (json) {
                    if (json && json.success && json.data) {
                        setResult(json.data);
                        return;
                    }
                    var data = json && json.data ? json.data : {};
                    setErrors(data.errors && typeof data.errors === 'object' ? data.errors : { url: 'invalid' });
                })
                .catch(function () {
                    setErrors({ _request: 'failed' });
                })
                .finally(function () {
                    setBusy(false);
                });
        }

        function copy() {
            if (!result || !result.url || !navigator.clipboard || typeof navigator.clipboard.writeText !== 'function') {
                setCopyStatus(__('Copy the link from the field above.', 'click-trail-handler'));
                return;
            }
            navigator.clipboard.writeText(result.url).then(function () {
                setCopyStatus(__('Link copied.', 'click-trail-handler'));
            }, function () {
                setCopyStatus(__('Copy the link from the field above.', 'click-trail-handler'));
            });
        }

        function renderField(field) {
            return el('div', {
                key: 'utm-' + field,
                className: 'clicktrail-setting-block clicktrail-link-builder__field' + (errors[field] ? ' has-error' : '')
            }, el(TextControl, {
                label: utmFieldLabel(field),
                help: utmFieldHelp(field),
                value: String(values[field] || ''),
                placeholder: field === 'url' ? 'https://example.com/offer' : '',
                type: field === 'url' ? 'url' : 'text',
                onChange: function (value) {
                    change(field, value);
                }
            }));
        }

        var messages = [];
        var warnings = [];
        if (result) {
            warnings = Array.isArray(result.warnings) ? result.warnings : [];
            var notes = Array.isArray(result.notes) ? result.notes : [];
            if (warnings.indexOf('unknown') !== -1) {
                messages.push({ warning: true, text: __('A click on this link that arrives without a referrer will be stored as Unknown. Check the source and medium.', 'click-trail-handler') });
            }
            if (warnings.indexOf('medium_not_paid') !== -1) {
                messages.push({ warning: true, text: __('This medium looks paid but is not treated as paid, so the click is not labelled as an ad click. Channel instead:', 'click-trail-handler') + ' ' + String(result.channel || '') });
            }
            if (notes.indexOf('macro') !== -1) {
                messages.push({ text: __('The link contains a {placeholder}. The ad platform must replace it; ClickTrail drops values that arrive still wrapped in {{ }}.', 'click-trail-handler') });
            }
            if (notes.indexOf('other_host') !== -1) {
                messages.push({ text: __('The landing page is on another host. ClickTrail must run on that site to capture the click.', 'click-trail-handler') });
            }
        }

        var formCard = el(AppCard, {
            key: 'form',
            sectionId: 'link-builder-details',
            icon: 'dashicons-edit',
            title: __('Campaign details', 'click-trail-handler'),
            description: __('Where the link goes and how it is tagged. Values are lower-cased and encoded for you.', 'click-trail-handler')
        }, el('form', { className: 'clicktrail-link-builder__form', onSubmit: build, noValidate: true }, [
            el('div', { key: 'url', className: 'clicktrail-field-row' }, [renderField('url')]),
            el('div', { key: 'required', className: 'clicktrail-field-row clicktrail-field-row--3' }, ['source', 'medium', 'campaign'].map(renderField)),
            el('div', { key: 'optional', className: 'clicktrail-field-row clicktrail-field-row--2' }, ['term', 'content'].map(renderField)),
            Object.keys(errors).length
                ? el('div', { key: 'errors', className: 'clicktrail-link-builder__errors', role: 'alert' }, Object.keys(errors).map(function (field) {
                    return el(InlineNotice, {
                        key: 'error-' + field,
                        warning: true,
                        icon: 'dashicons-warning',
                        text: field === '_request'
                            ? __('The link could not be built. Reload the page and try again.', 'click-trail-handler')
                            : utmErrorText(field, errors[field])
                    });
                }))
                : null,
            el('div', { key: 'actions', className: 'clicktrail-link-builder__actions' }, el(Button, {
                variant: 'primary',
                type: 'submit',
                isBusy: busy,
                disabled: busy
            }, __('Build link', 'click-trail-handler')))
        ]));

        var resultBody = result
            ? [
                el('div', {
                    key: 'channel',
                    className: 'clicktrail-diagnostic-stat clicktrail-diagnostic-stat--' + (warnings.length ? 'warn' : 'ok') + ' clicktrail-link-builder__channel'
                }, [
                    el('div', { key: 'label', className: 'clicktrail-diagnostic-stat__label' }, __('Channel ClickTrail gives this link:', 'click-trail-handler')),
                    el('div', { key: 'value', className: 'clicktrail-diagnostic-stat__value' }, String(result.channel || ''))
                ]),
                el('div', { key: 'output', className: 'clicktrail-setting-block clicktrail-link-builder__output' }, el(TextareaControl, {
                    label: __('Tagged link', 'click-trail-handler'),
                    value: String(result.url || ''),
                    readOnly: true,
                    rows: 3,
                    onChange: function () {}
                })),
                el('div', { key: 'copy', className: 'clicktrail-link-builder__actions' }, [
                    el(Button, { key: 'copy-button', variant: 'primary', onClick: copy }, __('Copy link', 'click-trail-handler')),
                    copyStatus ? el('span', { key: 'copy-status', className: 'clicktrail-link-builder__copy-status', role: 'status' }, copyStatus) : null
                ])
            ].concat(messages.map(function (message, index) {
                return el(InlineNotice, {
                    key: 'message-' + index,
                    warning: !!message.warning,
                    icon: message.warning ? 'dashicons-warning' : 'dashicons-info-outline',
                    text: message.text
                });
            }))
            : [
                el('p', { key: 'empty', className: 'clicktrail-link-builder__empty' }, __('Fill in the landing page, source, medium and campaign, then select Build link. The tagged link and the channel ClickTrail gives it appear here.', 'click-trail-handler'))
            ];

        var resultCard = el(AppCard, {
            key: 'result',
            sectionId: 'link-builder-result',
            icon: 'dashicons-admin-links',
            title: __('Your link', 'click-trail-handler'),
            description: __('Nothing is saved.', 'click-trail-handler')
        }, resultBody.concat([
            el('p', { key: 'referrer-note', className: 'description clicktrail-link-builder__note' }, __('The check assumes the click arrives without a referrer. A click with a referrer, for example a link clicked on facebook.com, can get a different channel.', 'click-trail-handler'))
        ]));

        return el('div', { className: 'clicktrail-link-builder' }, [
            el('div', { key: 'main', className: 'clicktrail-link-builder__main' }, formCard),
            el('div', { key: 'side', className: 'clicktrail-link-builder__side', 'aria-live': 'polite' }, resultCard)
        ]);
    }

    function PageHeader(props) {
        return el('div', { className: 'clicktrail-page-header' }, [
            el('div', { key: 'title', className: 'clicktrail-page-title' }, [
                el('span', { key: 'eyebrow', className: 'clicktrail-page-eyebrow' }, config.pageTitle || 'ClickTrail'),
                el('h1', { key: 'heading' }, props.title || ''),
                props.description
                    ? el('p', { key: 'desc', className: 'clicktrail-page-description' }, props.description)
                    : null
            ])
        ]);
    }

    function LinkBuilderPage() {
        return el('div', { className: 'clicktrail-settings-app clicktrail-link-builder-page' }, [
            el(PageHeader, {
                key: 'header',
                title: __('Link Builder', 'click-trail-handler'),
                description: __('Tag a campaign link and see which channel ClickTrail will file its visits under, before you publish it.', 'click-trail-handler')
            }),
            el(UtmLinkBuilder, { key: 'builder' })
        ]);
    }

    function SetupChecklist(props) {
        var items = Array.isArray(props.items) ? props.items : [];
        if (!items.length) {
            return null;
        }

        function toneForStatus(status) {
            if (status === 'ready') {
                return 'ok';
            }
            if (status === 'attention') {
                return 'warn';
            }
            if (status === 'disabled') {
                return 'neutral';
            }
            return 'info';
        }

        function renderItem(item) {
            var isNavigable = !!(item && item.target_tab);
            var classes = 'clicktrail-diagnostic-stat clicktrail-diagnostic-stat--' + toneForStatus(item.status || 'info') + (isNavigable ? ' clicktrail-diagnostic-stat--action' : '');
            var children = [
                el('div', { key: 'label', className: 'clicktrail-diagnostic-stat__label' }, item.label || ''),
                el('div', { key: 'value', className: 'clicktrail-diagnostic-stat__value' }, item.status === 'ready' ? __('Ready', 'click-trail-handler') : (item.status === 'attention' ? __('Needs Review', 'click-trail-handler') : (item.status === 'disabled' ? __('Unavailable', 'click-trail-handler') : __('Optional', 'click-trail-handler')))),
                el('div', { key: 'detail', className: 'clicktrail-diagnostic-stat__sub' }, item.detail || '')
            ];

            if (!isNavigable) {
                return el('div', {
                    key: item.key || item.label,
                    className: classes
                }, children);
            }

            return el('button', {
                key: item.key || item.label,
                type: 'button',
                className: classes,
                onClick: function () {
                    if (typeof props.onNavigate === 'function') {
                        props.onNavigate(item);
                    }
                }
            }, children);
        }

        return el(AppCard, {
            key: 'setup-checklist',
            icon: 'dashicons-yes-alt',
            title: __('Setup Checklist', 'click-trail-handler'),
            description: __('Read-only readiness checks for rollout, delivery, and WooCommerce coverage.', 'click-trail-handler')
        }, el('div', { className: 'clicktrail-diagnostics-grid clicktrail-diagnostics-grid--compact' }, items.map(renderItem)));
    }

    // Settings opens on the tabs: the status pills stay visible, the full checklist opens on demand
    // (and starts open when a check needs review).
    function SetupOverview(props) {
        var items = Array.isArray(props.items) ? props.items : [];
        var attention = items.filter(function (item) {
            return item && item.status === 'attention';
        }).length;
        var openState = useState(attention > 0);
        var open = openState[0];
        var setOpen = openState[1];
        var sprintf = wp.i18n && typeof wp.i18n.sprintf === 'function' ? wp.i18n.sprintf : function (format, value) {
            return String(format).replace('%d', String(value));
        };
        var reviewText = attention
            ? sprintf(
                wp.i18n && typeof wp.i18n._n === 'function'
                    ? wp.i18n._n('%d check needs review', '%d checks need review', attention, 'click-trail-handler')
                    : '%d checks need review',
                attention
            )
            : '';

        return el('div', { className: 'clicktrail-setup-overview' + (open ? ' is-open' : '') }, [
            el('div', { key: 'bar', className: 'clicktrail-setup-overview__bar' }, [
                el(SummaryBar, { key: 'summary', items: props.statusItems || [] }),
                items.length
                    ? el('div', { key: 'toggle', className: 'clicktrail-setup-overview__actions' }, [
                        reviewText
                            ? el('span', { key: 'review', className: 'clicktrail-setup-overview__review' }, reviewText)
                            : null,
                        el(Button, {
                            key: 'button',
                            variant: 'secondary',
                            'aria-expanded': open ? 'true' : 'false',
                            onClick: function () {
                                setOpen(!open);
                            }
                        }, open ? __('Hide setup checklist', 'click-trail-handler') : __('Show setup checklist', 'click-trail-handler'))
                    ])
                    : null
            ]),
            open && items.length
                ? el(SetupChecklist, { key: 'checklist', items: items, onNavigate: props.onNavigate })
                : null
        ]);
    }

    function App() {
        var settingsState = useState(deepClone(config.settings || {}));
        var settings = settingsState[0];
        var setSettings = settingsState[1];

        var loadingState = useState(false);
        var loading = loadingState[0];
        var setLoading = loadingState[1];

        var savingState = useState(false);
        var saving = savingState[0];
        var setSaving = savingState[1];

        var noticeState = useState(null);
        var notice = noticeState[0];
        var setNotice = noticeState[1];

        var tabState = useState(String(config.activeTab || 'capture'));
        var activeTab = tabState[0];
        var setActiveTab = tabState[1];
        var pendingSectionState = useState(String(window.location.hash || '').replace(/^#/, ''));
        var pendingSection = pendingSectionState[0];
        var setPendingSection = pendingSectionState[1];

        var sgtmPreviewState = useState(null);
        var sgtmPreview = sgtmPreviewState[0];
        var setSgtmPreview = sgtmPreviewState[1];

        var sgtmPreviewLoadingState = useState(false);
        var sgtmPreviewLoading = sgtmPreviewLoadingState[0];
        var setSgtmPreviewLoading = sgtmPreviewLoadingState[1];

        var formConnectionsState = useState(null);
        var formConnections = formConnectionsState[0];
        var setFormConnections = formConnectionsState[1];

        var formConnectionsLoadingState = useState(false);
        var formConnectionsLoading = formConnectionsLoadingState[0];
        var setFormConnectionsLoading = formConnectionsLoadingState[1];

        var connectingState = useState('');
        var connecting = connectingState[0];
        var setConnecting = connectingState[1];

        var connectResultsState = useState({});
        var connectResults = connectResultsState[0];
        var setConnectResults = connectResultsState[1];

        var tabs = config.tabs || {};
        var tabOrder = ['capture', 'forms', 'events', 'privacy', 'delivery'];
        var activeMeta = tabs[activeTab] || tabs.capture || {};
        var settingsBaseUrl = getIn(settings, 'urls.settings', '');
        var registry = config.registry || {};
        var setupChecklist = Array.isArray(getIn(settings, 'setup_checklist', [])) ? getIn(settings, 'setup_checklist', []) : [];
        var adapterRegistry = Array.isArray(registry.adapters) ? registry.adapters : [];
        var destinationRegistry = Array.isArray(registry.destinations) ? registry.destinations : [];
        var serverLocked = !!getIn(settings, 'delivery.server.has_network_defaults', false) && !!getIn(settings, 'delivery.server.use_network', false);
        var serverEnabled = !!getIn(settings, 'delivery.server.enabled', false);
        var consentEnabled = !!getIn(settings, 'delivery.privacy.enabled', false);
        var browserPipelineEnabled = !!getIn(settings, 'events.browser_pipeline', false);
        var lifecycleEnabled = !!getIn(settings, 'events.lifecycle.accept_updates', false);
        var lifecycleEndpointEnabled = lifecycleEnabled && !!getIn(settings, 'events.lifecycle.endpoint_enabled', false);
        var formFallbackEnabled = !!getIn(settings, 'forms.client_fallback', false);
        var linkDecorationEnabled = !!getIn(settings, 'capture.decorate_links', false);
        var whatsappEnabled = !!getIn(settings, 'forms.whatsapp.enabled', false);
        var webhookSourcesEnabled = !!getIn(settings, 'forms.webhook_sources_enabled', false);
        var gtmMode = String(getIn(settings, 'events.gtm_mode', 'standard') || 'standard');
        var sgtmModeEnabled = gtmMode === 'sgtm';
        var customLoaderEnabled = !!getIn(settings, 'events.gtm_custom_loader_enabled', false);
        var wooEnhancedDataLayerEnabled = !!getIn(settings, 'events.woo_enhanced_datalayer', false);

        function update(path, value) {
            setSettings(function (prev) {
                var next = deepClone(prev);
                setIn(next, path, value);
                return next;
            });
        }

        function buildTabUrl(slug) {
            if (!settingsBaseUrl) {
                return '#';
            }

            return settingsBaseUrl + '&tab=' + encodeURIComponent(slug);
        }

        function switchTab(event, slug) {
            if (event && typeof event.preventDefault === 'function') {
                event.preventDefault();
            }

            setActiveTab(slug);

            if (window.history && typeof window.history.replaceState === 'function') {
                window.history.replaceState({}, document.title, buildTabUrl(slug));
            }
        }

        function scrollToSection(sectionId) {
            if (!sectionId) {
                return false;
            }

            var node = document.getElementById(sectionId);
            if (!node) {
                return false;
            }

            if (typeof node.scrollIntoView === 'function') {
                node.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }

            if (typeof node.focus === 'function') {
                try {
                    node.focus({ preventScroll: true });
                } catch (e) {
                    node.focus();
                }
            }

            return true;
        }

        function navigateChecklistItem(item) {
            var targetTab = String(item && (item.target_tab || item.targetTab) || '');
            var targetSection = String(item && (item.target_section || item.targetSection) || '');

            if (targetSection) {
                setPendingSection(targetSection);
            }

            if (targetTab) {
                switchTab(null, targetTab);
            }
        }

        useEffect(function () {
            var attempts = 0;
            var timer = 0;

            if (!pendingSection) {
                return undefined;
            }

            function tryScroll() {
                if (scrollToSection(pendingSection)) {
                    setPendingSection('');
                    return;
                }

                attempts += 1;
                if (attempts >= 6) {
                    setPendingSection('');
                    return;
                }

                timer = window.setTimeout(tryScroll, 70);
            }

            tryScroll();

            return function () {
                if (timer) {
                    window.clearTimeout(timer);
                }
            };
        }, [activeTab, pendingSection]);

        function reload() {
            setLoading(true);
            setNotice(null);
            setSgtmPreview(null);
            postAjax('clicutcl_get_admin_settings', {})
                .then(function (json) {
                    if (!json || !json.success) {
                        throw new Error((json && json.data && json.data.message) || 'load_failed');
                    }
                    setSettings(deepClone(json.data.settings || {}));
                    setNotice({
                        status: 'success',
                        message: __('Settings reloaded.', 'click-trail-handler')
                    });
                })
                .catch(function () {
                    setNotice({
                        status: 'error',
                        message: __('Failed to reload settings.', 'click-trail-handler')
                    });
                })
                .finally(function () {
                    setLoading(false);
                });
        }

        function save() {
            setSaving(true);
            setNotice(null);
            postAjax('clicutcl_save_admin_settings', {
                settings: JSON.stringify(settings || {})
            })
                .then(function (json) {
                    if (!json || !json.success) {
                        throw new Error((json && json.data && json.data.message) || 'save_failed');
                    }
                    setSettings(deepClone(json.data.settings || {}));
                    setNotice({
                        status: 'success',
                        message: (json.data && json.data.message) || __('Settings saved.', 'click-trail-handler')
                    });
                })
                .catch(function () {
                    setNotice({
                        status: 'error',
                        message: __('Failed to save settings.', 'click-trail-handler')
                    });
                })
                .finally(function () {
                    setSaving(false);
                });
        }

        function runSgtmPreviewChecks() {
            setSgtmPreviewLoading(true);
            setNotice(null);
            postAjax('clicutcl_sgtm_preview_check', {
                settings: JSON.stringify(settings || {})
            })
                .then(function (json) {
                    if (!json || !json.success) {
                        throw new Error((json && json.data && json.data.message) || 'preview_failed');
                    }

                    setSgtmPreview(json.data && json.data.report ? json.data.report : null);
                })
                .catch(function () {
                    setNotice({
                        status: 'error',
                        message: __('Failed to run sGTM preview checks.', 'click-trail-handler')
                    });
                })
                .finally(function () {
                    setSgtmPreviewLoading(false);
                });
        }

        function loadFormConnections() {
            setFormConnectionsLoading(true);
            return postAjax('clicutcl_list_form_connections', {})
                .then(function (json) {
                    if (!json || !json.success) {
                        throw new Error('list_failed');
                    }
                    setFormConnections(json.data || { groups: [] });
                })
                .catch(function () {
                    setFormConnections({ groups: [], error: true });
                })
                .finally(function () {
                    setFormConnectionsLoading(false);
                });
        }

        useEffect(function () {
            if (activeTab === 'forms' && formConnections === null && !formConnectionsLoading) {
                loadFormConnections();
            }
        }, [activeTab]);

        // Connect one form: the server re-reads it and adds only the standard ct_* fields it lacks.
        function connectForm(builder, formId) {
            var rowKey = builder + ':' + formId;
            setConnecting(rowKey);
            postAjax('clicutcl_connect_form_fields', { builder: builder, form_id: String(formId) })
                .then(function (json) {
                    var data = (json && json.data) || {};
                    setConnectResults(function (prev) {
                        var next = Object.assign({}, prev);
                        next[rowKey] = {
                            ok: !!(json && json.success),
                            message: String(data.message || __('Connect failed.', 'click-trail-handler')),
                            notes: Array.isArray(data.notes) ? data.notes : []
                        };
                        return next;
                    });
                    return loadFormConnections();
                })
                .catch(function () {
                    setConnectResults(function (prev) {
                        var next = Object.assign({}, prev);
                        next[rowKey] = { ok: false, message: __('Connect failed.', 'click-trail-handler'), notes: [] };
                        return next;
                    });
                })
                .finally(function () {
                    setConnecting('');
                });
        }

        function renderFormFieldSetup() {
            var groups = formConnections && Array.isArray(formConnections.groups) ? formConnections.groups : [];
            var standard = formConnections && Array.isArray(formConnections.standard) ? formConnections.standard : [];
            var stateLabels = {
                connected: __('Connected', 'click-trail-handler'),
                partial: __('Partly connected', 'click-trail-handler'),
                none: __('Not connected', 'click-trail-handler')
            };
            var children = [];

            if (formConnectionsLoading && formConnections === null) {
                return [el(Spinner, { key: 'spinner' })];
            }
            if (formConnections && formConnections.error) {
                return [el(InlineNotice, { key: 'error', warning: true, text: __('The form list could not be loaded.', 'click-trail-handler') })];
            }
            if (!groups.length) {
                return [el(InlineNotice, { key: 'empty', text: __('No Gravity Forms, WPForms, Formidable Forms or Forminator forms found.', 'click-trail-handler') })];
            }

            if (standard.length) {
                children.push(el('p', { key: 'standard', className: 'description' },
                    __('Connect adds the missing hidden fields of this set to one form: ', 'click-trail-handler') + standard.join(', ') + '. ' +
                    __('Fields you added by hand are kept. The fields render empty and are filled when the form is submitted.', 'click-trail-handler')));
            }

            groups.forEach(function (group) {
                var forms = Array.isArray(group.forms) ? group.forms : [];
                children.push(el('h4', { key: 'h-' + group.builder }, String(group.label || group.builder)));
                if (group.note) {
                    children.push(el(InlineNotice, { key: 'note-' + group.builder, text: String(group.note) }));
                }
                if (!forms.length) {
                    children.push(el('p', { key: 'none-' + group.builder, className: 'description' }, __('No published forms.', 'click-trail-handler')));
                    return;
                }
                children.push(el('ul', { key: 'list-' + group.builder, className: 'clicktrail-plain-list' }, forms.map(function (form) {
                    var rowKey = group.builder + ':' + form.id;
                    var result = connectResults[rowKey];
                    var missing = Array.isArray(form.missing) ? form.missing : [];
                    return el('li', { key: rowKey, className: 'clicktrail-setting-block' }, [
                        el('strong', { key: 'title' }, String(form.title || ('#' + form.id))),
                        el('span', { key: 'state' }, ' ' + (stateLabels[form.state] || '') + (form.state === 'partial' && missing.length ? ' (' + __('missing', 'click-trail-handler') + ': ' + missing.join(', ') + ')' : '') + ' '),
                        group.can_connect && form.state !== 'connected'
                            ? el(Button, {
                                key: 'connect',
                                variant: 'secondary',
                                isBusy: connecting === rowKey,
                                disabled: !!connecting,
                                onClick: function () {
                                    connectForm(group.builder, form.id);
                                }
                            }, __('Connect', 'click-trail-handler'))
                            : null,
                        result
                            ? el(InlineNotice, {
                                key: 'result',
                                warning: !result.ok,
                                text: [result.message].concat(result.notes).join(' ')
                            })
                            : null
                    ]);
                })));
            });

            return children;
        }

        function computeStatusItems() {
            var providers = ['calendly', 'hubspot', 'typeform'];
            var providersOn = providers.some(function (provider) {
                return !!getIn(settings, 'forms.providers.' + provider + '.enabled', false);
            });
            var formsOn = !!getIn(settings, 'forms.client_fallback', false)
                || !!getIn(settings, 'forms.whatsapp.enabled', false)
                || providersOn;
            var crossDomainOn = !!getIn(settings, 'capture.decorate_links', false)
                || !!getIn(settings, 'capture.pass_token', false);

            return [
                {
                    key: 'capture',
                    label: __('Capture', 'click-trail-handler'),
                    value: !!getIn(settings, 'capture.enabled', false) ? __('On', 'click-trail-handler') : __('Off', 'click-trail-handler'),
                    tone: !!getIn(settings, 'capture.enabled', false) ? 'success' : 'neutral'
                },
                {
                    key: 'forms',
                    label: __('Forms', 'click-trail-handler'),
                    value: formsOn ? __('On', 'click-trail-handler') : __('Off', 'click-trail-handler'),
                    tone: formsOn ? 'success' : 'neutral'
                },
                {
                    key: 'events',
                    label: __('Events', 'click-trail-handler'),
                    value: !!getIn(settings, 'events.browser_pipeline', false) ? __('On', 'click-trail-handler') : __('Off', 'click-trail-handler'),
                    tone: !!getIn(settings, 'events.browser_pipeline', false) ? 'success' : 'neutral'
                },
                {
                    key: 'cross_domain',
                    label: __('Cross-domain', 'click-trail-handler'),
                    value: crossDomainOn ? __('On', 'click-trail-handler') : __('Off', 'click-trail-handler'),
                    tone: crossDomainOn ? 'info' : 'neutral'
                },
                {
                    key: 'delivery',
                    label: __('Delivery', 'click-trail-handler'),
                    value: !!getIn(settings, 'delivery.server.enabled', false) ? __('On', 'click-trail-handler') : __('Off', 'click-trail-handler'),
                    tone: !!getIn(settings, 'delivery.server.enabled', false) ? 'success' : 'neutral'
                },
                {
                    key: 'consent',
                    label: __('Consent', 'click-trail-handler'),
                    value: !!getIn(settings, 'delivery.privacy.enabled', false) ? __('On', 'click-trail-handler') : __('Off', 'click-trail-handler'),
                    tone: !!getIn(settings, 'delivery.privacy.enabled', false) ? 'success' : 'neutral'
                }
            ];
        }

        function renderToggle(path, label, help, options) {
            var opts = options || {};
            return wrapControl(
                opts.key || path,
                el(ToggleControl, {
                    label: settingLabel(label, opts.badge || ''),
                    help: help || null,
                    checked: !!getIn(settings, path, false),
                    disabled: !!opts.disabled,
                    onChange: function (value) {
                        update(path, !!value);
                    }
                }),
                !!opts.disabled
            );
        }

        function renderText(path, label, help, options) {
            var opts = options || {};
            return wrapControl(
                opts.key || path,
                el(TextControl, {
                    label: settingLabel(label, opts.badge || ''),
                    help: help || null,
                    value: String(getIn(settings, path, '')),
                    type: opts.type || 'text',
                    disabled: !!opts.disabled,
                    placeholder: opts.placeholder || '',
                    onChange: function (value) {
                        update(path, value);
                    }
                }),
                !!opts.disabled
            );
        }

        function renderTextarea(path, label, help, options) {
            var opts = options || {};
            return wrapControl(
                opts.key || path,
                el(TextareaControl, {
                    label: settingLabel(label, opts.badge || ''),
                    help: help || null,
                    value: String(getIn(settings, path, '')),
                    disabled: !!opts.disabled,
                    rows: opts.rows || 3,
                    placeholder: opts.placeholder || '',
                    onChange: function (value) {
                        update(path, value);
                    }
                }),
                !!opts.disabled
            );
        }

        function renderSelect(path, label, help, options, items) {
            var opts = options || {};
            return wrapControl(
                opts.key || path,
                el(SelectControl, {
                    label: settingLabel(label, opts.badge || ''),
                    help: help || null,
                    value: String(getIn(settings, path, '')),
                    disabled: !!opts.disabled,
                    options: items || [],
                    onChange: function (value) {
                        update(path, value);
                    }
                }),
                !!opts.disabled
            );
        }

        function renderCaptureTab() {
            return [
                el(AppCard, {
                    key: 'capture-core',
                    sectionId: 'capture-core',
                    icon: 'dashicons-chart-area',
                    title: __('Core tracking', 'click-trail-handler'),
                    description: __('Enable attribution tracking and choose how long visit source data should be stored.', 'click-trail-handler')
                }, [
                    renderToggle('capture.enabled', __('Enable attribution tracking', 'click-trail-handler'), __('Capture campaign and referral data for each visit.', 'click-trail-handler')),
                    renderText('capture.retention_days', __('Attribution retention (days)', 'click-trail-handler'), __('How long attribution data should be stored.', 'click-trail-handler'), {
                        type: 'number'
                    }),
                    renderSelect('capture.cookie_scope', __('Cookie scope', 'click-trail-handler'), __('Host only keeps cookies on the exact host. Registrable domain shares them with every subdomain of your site, including staging and other subdomains. Custom lets you choose a parent domain.', 'click-trail-handler'), {}, [
                        { label: __('Host only (this exact host)', 'click-trail-handler'), value: 'host' },
                        { label: __('Registrable domain (all subdomains)', 'click-trail-handler'), value: 'registrable' },
                        { label: __('Custom parent domain', 'click-trail-handler'), value: 'custom' }
                    ]),
                    renderText('capture.cookie_custom_domain', __('Custom cookie domain', 'click-trail-handler'), __('A parent domain of this site, for example example.com. Ignored unless Cookie scope is Custom. Public suffixes and unrelated domains are rejected and cookies stay host-only.', 'click-trail-handler'), {
                        disabled: getIn(settings, 'capture.cookie_scope', 'host') !== 'custom',
                        placeholder: 'example.com'
                    }),
                    renderToggle('capture.cookie_reissue', __('Re-issue the attribution cookie from the server', 'click-trail-handler'), __('Safari shortens or purges cookies written by JavaScript. With this on, the browser asks ClickTrail once after it writes the attribution cookie, and the response sets the same cookie again (same value, same lifetime, same domain), which Safari does not cap. Needs a REST POST to /wp-json/clicutcl/v2/cookie-refresh that your cache or firewall does not block or cache. Only runs with marketing consent when consent is required.', 'click-trail-handler')),
                    renderText('capture.ga4_measurement_id', __('GA4 measurement ID', 'click-trail-handler'), __('For example G-ABC123. When set, the GA4 session ID is read only from that property\'s _ga_ cookie, so a second GA4 property on the same domain cannot supply it. Separate several IDs with commas. Leave empty to use the first _ga_ cookie that has a session ID.', 'click-trail-handler'), {
                        placeholder: 'G-XXXXXXXXXX'
                    })
                ]),
                el(AppCard, {
                    key: 'capture-cross-domain',
                    sectionId: 'capture-cross-domain',
                    icon: 'dashicons-admin-links',
                    title: __('Cross-domain attribution', 'click-trail-handler'),
                    description: __('Preserve attribution when visitors move between your domains or subdomains.', 'click-trail-handler')
                }, [
                    renderToggle('capture.decorate_links', __('Decorate outgoing links', 'click-trail-handler'), __('Append attribution parameters to approved links.', 'click-trail-handler')),
                    renderTextarea('capture.allowed_domains', __('Allowed cross-domain destinations', 'click-trail-handler'), __('Domains where attribution parameters may be added.', 'click-trail-handler'), {
                        disabled: !linkDecorationEnabled,
                        placeholder: 'app.example.com\ncheckout.example.com'
                    }),
                    renderToggle('capture.skip_signed_urls', __('Do not modify signed URLs', 'click-trail-handler'), __('Recommended when links contain temporary signatures or protected access tokens.', 'click-trail-handler'), {
                        disabled: !linkDecorationEnabled,
                        badge: __('Recommended', 'click-trail-handler')
                    }),
                    renderToggle('capture.pass_token', __('Pass cross-domain attribution token', 'click-trail-handler'), __('Adds a temporary token to preserve attribution across approved domains. No personal data is included.', 'click-trail-handler'), {
                        disabled: !linkDecorationEnabled
                    }),
                    renderTextarea('capture.embed_domains', __('Embedded widget hosts', 'click-trail-handler'), __('Exact hosts of booking or form iframes your own script loads. Your script calls window.ClickTrail.decorateEmbedUrl(url) to add UTMs and one click ID.', 'click-trail-handler'), {
                        placeholder: 'booking.example.com'
                    })
                ])
            ];
        }

        function renderProvider(providerKey, label) {
            var enabledPath = 'forms.providers.' + providerKey + '.enabled';
            var secretPath = 'forms.providers.' + providerKey + '.secret';

            return el('div', { key: providerKey, className: 'clicktrail-provider-block' + (webhookSourcesEnabled ? '' : ' is-disabled') }, [
                el(ToggleControl, {
                    key: providerKey + '_toggle',
                    label: label,
                    help: __('Enable this source and accept signed webhook submissions.', 'click-trail-handler'),
                    checked: !!getIn(settings, enabledPath, false),
                    disabled: !webhookSourcesEnabled,
                    onChange: function (value) {
                        update(enabledPath, !!value);
                    }
                }),
                el(TextControl, {
                    key: providerKey + '_secret',
                    label: __('Signing secret', 'click-trail-handler'),
                    help: __('Leave unchanged to keep the current secret.', 'click-trail-handler'),
                    value: String(getIn(settings, secretPath, '')),
                    disabled: !webhookSourcesEnabled || !getIn(settings, enabledPath, false),
                    onChange: function (value) {
                        update(secretPath, value);
                    }
                })
            ]);
        }

        function renderFormsTab() {
            return [
                el(AppCard, {
                    key: 'forms-onsite',
                    sectionId: 'forms-onsite',
                    icon: 'dashicons-feedback',
                    title: __('On-site form capture', 'click-trail-handler'),
                    description: __('Recommended settings to keep attribution attached to forms on cached pages and dynamic sites.', 'click-trail-handler'),
                    tag: __('Recommended', 'click-trail-handler'),
                    tagClass: 'clicktrail-card__tag--recommended'
                }, [
                    renderToggle('forms.client_fallback', __('Client-side capture fallback', 'click-trail-handler'), __('Recommended for cached or highly optimized pages.', 'click-trail-handler'), {
                        badge: __('Recommended', 'click-trail-handler')
                    }),
                    renderToggle('forms.watch_dynamic_content', __('Watch dynamic content', 'click-trail-handler'), __('Detect forms and links added after page load.', 'click-trail-handler'), {
                        disabled: !formFallbackEnabled,
                        badge: __('Recommended', 'click-trail-handler')
                    }),
                    renderToggle('forms.replace_existing_values', __('Replace existing attribution values', 'click-trail-handler'), __('Use newly detected values even if attribution was already stored.', 'click-trail-handler'), {
                        disabled: !formFallbackEnabled
                    })
                ]),
                el(AppCard, {
                    key: 'forms-field-setup',
                    sectionId: 'forms-field-setup',
                    icon: 'dashicons-forms',
                    title: __('Form field setup', 'click-trail-handler'),
                    description: __('Gravity Forms, WPForms, Formidable Forms and Forminator need ct_* fields in each form. Connect adds them to one form at a time.', 'click-trail-handler')
                }, renderFormFieldSetup()),
                el(AppCard, {
                    key: 'forms-whatsapp',
                    sectionId: 'forms-whatsapp',
                    icon: 'dashicons-format-chat',
                    title: __('WhatsApp', 'click-trail-handler'),
                    description: __('Carry attribution into outbound WhatsApp clicks and pre-filled messages.', 'click-trail-handler'),
                    collapsible: true,
                    collapsed: true
                }, [
                    renderToggle('forms.whatsapp.enabled', __('Enable WhatsApp tracking', 'click-trail-handler'), __('Track clicks on WhatsApp links and buttons.', 'click-trail-handler')),
                    renderToggle('forms.whatsapp.append_attribution', __('Append attribution to message', 'click-trail-handler'), __('End the pre-filled WhatsApp message with a short Ref: CT-… code that Diagnostics maps back to the stored attribution.', 'click-trail-handler'), {
                        disabled: !whatsappEnabled
                    })
                ]),
                el(AppCard, {
                    key: 'forms-providers',
                    sectionId: 'forms-providers',
                    icon: 'dashicons-randomize',
                    title: __('External form sources', 'click-trail-handler'),
                    description: __('Accept attributed submissions from supported providers without exposing raw engineering controls.', 'click-trail-handler')
                }, [
                    renderToggle('forms.webhook_sources_enabled', __('Accept external form source webhooks', 'click-trail-handler'), __('Enable signed inbound submissions from supported providers.', 'click-trail-handler')),
                    renderProvider('calendly', 'Calendly'),
                    renderProvider('hubspot', 'HubSpot'),
                    renderProvider('typeform', 'Typeform')
                ]),
                el(AppCard, {
                    key: 'forms-advanced',
                    sectionId: 'forms-advanced',
                    icon: 'dashicons-admin-tools',
                    title: __('Advanced technical options', 'click-trail-handler'),
                    description: __('Only change these if you need more control over how the browser watches the page.', 'click-trail-handler'),
                    collapsible: true,
                    collapsed: true,
                    tag: __('Advanced', 'click-trail-handler'),
                    tagClass: 'clicktrail-card__tag--muted'
                }, [
                    renderText('forms.observer_target', __('Dynamic content root selector', 'click-trail-handler'), __('Defaults to body. Narrow this only if you need to watch a specific part of the page.', 'click-trail-handler'), {
                        disabled: !formFallbackEnabled,
                        placeholder: 'body'
                    })
                ])
            ];
        }

        function renderEventsTab() {
            var previewChecks = Array.isArray(getIn(sgtmPreview, 'checks', [])) ? getIn(sgtmPreview, 'checks', []) : [];
            var templateHints = Array.isArray(getIn(sgtmPreview, 'template_hints', [])) ? getIn(sgtmPreview, 'template_hints', []) : [];

            function destinationHelp(entry) {
                if (entry && entry.support_level === 'relay_only') {
                    return __('Mark this destination when another relay or downstream collector owns final delivery.', 'click-trail-handler');
                }

                return __('Send eligible events to this destination when the matching delivery adapter or downstream collector is configured.', 'click-trail-handler');
            }

            function toneForCheck(status) {
                if (status === 'ready') {
                    return 'ok';
                }
                if (status === 'attention') {
                    return 'warn';
                }
                return 'info';
            }

            return [
                el(InlineNotice, {
                    key: 'events-note',
                    text: __('ClickTrail uses one unified event pipeline behind the scenes for browser events, webhooks, and server delivery. Configure the capabilities you use without worrying about the internal pipeline.', 'click-trail-handler')
                }),
                el(AppCard, {
                    key: 'events-core',
                    sectionId: 'events-core',
                    icon: 'dashicons-chart-bar',
                    title: __('Event collection', 'click-trail-handler'),
                    description: __('Control browser event collection and choose whether GTM should load in standard or sGTM compatibility mode.', 'click-trail-handler')
                }, [
                    renderToggle('events.browser_pipeline', __('Enable browser event collection', 'click-trail-handler'), __('Collect page, click, and form events through ClickTrail\'s unified event layer.', 'click-trail-handler')),
                    renderText('events.gtm_container_id', __('Google Tag Manager container ID', 'click-trail-handler'), __('Use only if your site does not already load Google Tag Manager.', 'click-trail-handler'), {
                        placeholder: 'GTM-XXXXXXX'
                    }),
                    renderSelect('events.gtm_mode', __('GTM loader mode', 'click-trail-handler'), __('Use standard mode for the default Google host, or sGTM mode when you want a tagging-server URL or custom loader path.', 'click-trail-handler'), {}, [
                        { label: __('Standard GTM', 'click-trail-handler'), value: 'standard' },
                        { label: __('sGTM compatibility mode', 'click-trail-handler'), value: 'sgtm' }
                    ]),
                    renderText('events.gtm_tagging_server_url', __('Tagging server URL', 'click-trail-handler'), __('Used for first-party GTM delivery and preview checks in sGTM mode.', 'click-trail-handler'), {
                        disabled: !sgtmModeEnabled,
                        placeholder: 'https://sgtm.example.com'
                    }),
                    renderToggle('events.gtm_first_party_script', __('Use first-party script delivery', 'click-trail-handler'), __('Load `gtm.js` and `ns.html` from the tagging server instead of the default Google host.', 'click-trail-handler'), {
                        disabled: !sgtmModeEnabled
                    }),
                    renderToggle('events.gtm_custom_loader_enabled', __('Use a custom loader path', 'click-trail-handler'), __('Prefer a same-site loader path when your sGTM setup rewrites GTM requests through a first-party URL.', 'click-trail-handler'), {
                        disabled: !sgtmModeEnabled
                    }),
                    renderText('events.gtm_custom_loader_url', __('Custom loader URL or path', 'click-trail-handler'), __('Examples: `/metrics/gtm.js` or `https://metrics.example.com/gtm.js`.', 'click-trail-handler'), {
                        disabled: !sgtmModeEnabled || !customLoaderEnabled,
                        placeholder: '/metrics/gtm.js'
                    }),
                    el(InlineNotice, {
                        key: 'events-gtm-mode-note',
                        text: sgtmModeEnabled
                            ? __('sGTM mode changes only the loader path and preview workflow. ClickTrail still uses the same canonical event pipeline underneath.', 'click-trail-handler')
                            : __('Standard mode keeps the default Google Tag Manager loader. Switch to sGTM mode when you need a tagging-server URL, first-party delivery, or a custom loader path.', 'click-trail-handler')
                    })
                ]),
                el(AppCard, {
                    key: 'events-sgtm-wizard',
                    sectionId: 'events-sgtm-wizard',
                    icon: 'dashicons-cloud',
                    title: __('sGTM setup wizard', 'click-trail-handler'),
                    description: __('Use this checklist when ClickTrail should cooperate with a server-side GTM stack without turning into a generic tag manager.', 'click-trail-handler')
                }, [
                    el(InlineNotice, {
                        key: 'events-sgtm-intro',
                        text: __('Recommended flow: set the web container, choose a tagging-server URL or custom loader, point Delivery to the sGTM adapter when ClickTrail sends server events, then verify ownership in GTM Preview.', 'click-trail-handler')
                    }),
                    el('ol', {
                        key: 'events-sgtm-steps',
                        className: 'clicktrail-checklist'
                    }, [
                        el('li', { key: 'step-container' }, __('Set the GTM web container ID for the site that owns the browser dataLayer.', 'click-trail-handler')),
                        el('li', { key: 'step-loader' }, __('Choose a tagging-server URL for first-party delivery or a custom loader path if your stack rewrites GTM requests.', 'click-trail-handler')),
                        el('li', { key: 'step-delivery' }, __('When ClickTrail should send server events into sGTM, switch Delivery to the sGTM adapter and point it at the collector URL.', 'click-trail-handler')),
                        el('li', { key: 'step-preview' }, __('Run preview checks here, then confirm the web and server containers receive the events you expect without duplicate ownership.', 'click-trail-handler'))
                    ]),
                    el('div', { key: 'events-sgtm-actions', className: 'clicktrail-ops-links' }, [
                        el(Button, {
                            key: 'events-sgtm-run',
                            variant: 'secondary',
                            isBusy: sgtmPreviewLoading,
                            disabled: sgtmPreviewLoading,
                            onClick: runSgtmPreviewChecks
                        }, __('Run Preview Checks', 'click-trail-handler'))
                    ]),
                    sgtmPreviewLoading
                        ? el('div', { key: 'events-sgtm-loading', style: { marginTop: '12px' } }, el(Spinner))
                        : null,
                    sgtmPreview && getIn(sgtmPreview, 'summary', '')
                        ? el(InlineNotice, {
                            key: 'events-sgtm-summary',
                            text: String(getIn(sgtmPreview, 'summary', ''))
                        })
                        : null,
                    previewChecks.length
                        ? el('div', { key: 'events-sgtm-checks', className: 'clicktrail-diagnostics-grid clicktrail-diagnostics-grid--compact' }, previewChecks.map(function (check) {
                            return el('div', {
                                key: check.key || check.label,
                                className: 'clicktrail-diagnostic-stat clicktrail-diagnostic-stat--' + toneForCheck(check.status || 'info')
                            }, [
                                el('div', { key: 'label', className: 'clicktrail-diagnostic-stat__label' }, check.label || ''),
                                el('div', { key: 'value', className: 'clicktrail-diagnostic-stat__value' }, check.status === 'ready' ? __('Ready', 'click-trail-handler') : (check.status === 'attention' ? __('Needs Review', 'click-trail-handler') : __('Optional', 'click-trail-handler'))),
                                el('div', { key: 'detail', className: 'clicktrail-diagnostic-stat__sub' }, check.detail || '')
                            ]);
                        }))
                        : null,
                    templateHints.length
                        ? el('div', { key: 'events-sgtm-hints', className: 'clicktrail-setting-block' }, [
                            el('strong', { key: 'events-sgtm-hints-title' }, __('Destination template hints', 'click-trail-handler')),
                            el('ul', { key: 'events-sgtm-hints-list' }, templateHints.map(function (hint) {
                                return el('li', { key: hint.key || hint.label }, (hint.label || '') + ': ' + (hint.detail || ''));
                            }))
                        ])
                        : null
                ]),
                el(AppCard, {
                    key: 'events-woocommerce',
                    sectionId: 'events-woocommerce',
                    icon: 'dashicons-cart',
                    title: __('WooCommerce', 'click-trail-handler'),
                    description: __('Keep campaign context visible on WooCommerce orders and extend the same event pipeline into the storefront when you need it.', 'click-trail-handler')
                }, [
                    el(InlineNotice, {
                        key: 'events-woo-orders',
                        text: __('Order attribution is stored on WooCommerce orders during checkout, so campaign context remains available after the visitor leaves the landing page.', 'click-trail-handler')
                    }),
                    el(InlineNotice, {
                        key: 'events-woo-purchase',
                        text: __('Purchase events are pushed in the browser and can also flow into ClickTrail\'s server-side delivery adapters when Delivery is enabled. When they count is set under Conversion semantics below.', 'click-trail-handler')
                    }),
                    renderToggle('events.woocommerce_storefront_events', __('Enable WooCommerce storefront events', 'click-trail-handler'), __('Emit GA4-style `view_item`, `view_item_list`, `view_cart`, `add_to_cart`, `remove_from_cart`, and `begin_checkout` events through ClickTrail\'s browser event layer. Existing installs keep this off until you enable it.', 'click-trail-handler'), {
                        disabled: !browserPipelineEnabled
                    }),
                    renderToggle('events.woo_enhanced_datalayer', __('Use the richer Woo dataLayer contract', 'click-trail-handler'), __('Add `event_id` to Woo purchase pushes and make richer Woo browser events available for GTM-first setups.', 'click-trail-handler')),
                    renderToggle('events.woo_include_user_data', __('Include consent-aware Woo user_data', 'click-trail-handler'), __('Emit `user_data` objects with browser identifiers and purchase identity only when the richer contract is on and marketing consent is granted.', 'click-trail-handler'), {
                        disabled: !wooEnhancedDataLayerEnabled
                    }),
                    el(InlineNotice, {
                        key: 'events-woo-contract',
                        text: __('The richer contract is optional. ClickTrail still keeps Woo tracking on the same canonical pipeline and only widens the dataLayer shape for GTM-first workflows.', 'click-trail-handler')
                    }),
                    el(InlineNotice, {
                        key: 'events-woo-verify',
                        text: __('Verify WooCommerce order attribution in the order screen, storefront/browser events with GTM Preview or the dataLayer, and server-side traces from ClickTrail > Diagnostics.', 'click-trail-handler')
                    })
                ]),
                el(AppCard, {
                    key: 'events-conversion-semantics',
                    sectionId: 'events-conversion-semantics',
                    icon: 'dashicons-yes-alt',
                    title: __('Conversion semantics', 'click-trail-handler'),
                    description: __('Decide what counts as a purchase and whether a thank-you page counts as a lead.', 'click-trail-handler')
                }, [
                    renderSelect('capture.purchase_trigger', __('Purchase counts when', 'click-trail-handler'), __('A purchase is reported when the order reaches a paid status: processing or completed in WooCommerce, completed in Easy Digital Downloads. Bank transfers and orders waiting for payment are not counted until they are paid. Cash on delivery counts when WooCommerce marks it processing, which is before the cash is collected. The thank-you page is reported separately as `ct_thank_you_view`.', 'click-trail-handler'), {}, [
                        { label: __('The order is paid (recommended)', 'click-trail-handler'), value: 'paid' },
                        { label: __('The visitor reaches the thank-you page (legacy)', 'click-trail-handler'), value: 'thankyou' }
                    ]),
                    el(InlineNotice, {
                        key: 'events-purchase-trigger-warning',
                        warning: true,
                        text: __('Changing this changes your reported revenue. Before you switch, move any Google Tag Manager trigger or ad conversion that fires on the thank-you page URL to the `purchase` event, or the same sale is counted twice.', 'click-trail-handler')
                    }),
                    renderSelect('capture.thank_you_lead', __('Thank-you page counts as a lead', 'click-trail-handler'), __('Pages added with `clicutcl_thank_you_matchers` are always reported as `ct_thank_you_view`. Choose Only when no form submit was seen if some of your forms have no ClickTrail integration; Always counts every visit to the page as a lead, including reloads in a new tab.', 'click-trail-handler'), {}, [
                        { label: __('Never: only the form submit is a lead (recommended)', 'click-trail-handler'), value: 'never' },
                        { label: __('Only when no form submit was seen in this visit', 'click-trail-handler'), value: 'fallback' },
                        { label: __('Always (legacy)', 'click-trail-handler'), value: 'always' }
                    ])
                ]),
                el(AppCard, {
                    key: 'events-destinations',
                    sectionId: 'events-destinations',
                    icon: 'dashicons-share',
                    title: __('Destinations', 'click-trail-handler'),
                    description: __('Choose which advertising platforms should receive compatible event payloads.', 'click-trail-handler')
                }, (destinationRegistry.length ? destinationRegistry : [
                    { key: 'meta', label: __('Meta', 'click-trail-handler') },
                    { key: 'google', label: __('Google', 'click-trail-handler') },
                    { key: 'linkedin', label: __('LinkedIn', 'click-trail-handler') },
                    { key: 'reddit', label: __('Reddit', 'click-trail-handler') },
                    { key: 'pinterest', label: __('Pinterest', 'click-trail-handler') },
                    { key: 'tiktok', label: __('TikTok', 'click-trail-handler') }
                ]).map(function (entry) {
                    return renderToggle('events.destinations.' + entry.key, entry.label, destinationHelp(entry));
                })),
                el(AppCard, {
                    key: 'events-lifecycle',
                    sectionId: 'events-lifecycle',
                    icon: 'dashicons-update',
                    title: __('Lifecycle updates', 'click-trail-handler'),
                    description: __('Accept lifecycle updates from your CRM or backend and route them through the same event pipeline.', 'click-trail-handler')
                }, [
                    renderToggle('events.lifecycle.accept_updates', __('Accept lifecycle updates', 'click-trail-handler'), __('Allow lifecycle events to enter the unified event pipeline.', 'click-trail-handler')),
                    renderToggle('events.lifecycle.endpoint_enabled', __('Enable lifecycle endpoint', 'click-trail-handler'), __('Turn on the REST endpoint used by your CRM or backend.', 'click-trail-handler'), {
                        disabled: !lifecycleEnabled
                    }),
                    renderText('events.lifecycle.token', __('Lifecycle endpoint token', 'click-trail-handler'), __('Leave unchanged to keep the current token.', 'click-trail-handler'), {
                        disabled: !lifecycleEndpointEnabled
                    })
                ])
            ];
        }

        // Spec 048 FR-022 to FR-025: one default-off switch for the Abilities API, in its own card.
        function renderDeliveryAgents() {
            var abilitiesApiAvailable = !!(config.environment && config.environment.abilities_api);

            return el(AppCard, {
                key: 'delivery-agents',
                sectionId: 'delivery-agents',
                icon: 'dashicons-rest-api',
                title: __('Automation & agent access', 'click-trail-handler'),
                description: __('Read-only access to ClickTrail diagnostics and attribution data for scripts and agents. WP-CLI needs no setting; the switch below adds remote access.', 'click-trail-handler')
            }, [
                renderToggle(
                    'delivery.agents.abilities_enabled',
                    __('Allow remote read-only access through the WordPress Abilities API', 'click-trail-handler'),
                    abilitiesApiAvailable
                        ? __('Off by default. When on, any logged-in user can see that these read-only operations exist; only administrators can run them (for example with an Application Password). They return diagnostics, conversion lists and attribution data (source, medium, campaign), never secrets or visitor IDs. Nothing can be changed through them. WP-CLI commands (wp clicktrail …) work whether this is on or off.', 'click-trail-handler')
                        : __('Requires WordPress 6.9 or later. WP-CLI commands (wp clicktrail …) work on this site.', 'click-trail-handler'),
                    { disabled: !abilitiesApiAvailable }
                ),
                el('p', { key: 'delivery-agents-note', className: 'description' }, __('Before you turn this on: every Application Password of every administrator can then run these operations, and other plugins on this site that use the Abilities API can offer them to their own clients. Data returned to an agent leaves the site for the agent host and its model provider. Conversion lists and attribution summaries can point to an order and its customer; do not let third-party agents request order numbers (include_order_id). Uninstalling ClickTrail with data preserved turns this off again.', 'click-trail-handler')),
                el('p', { key: 'delivery-agents-link' },
                    el('a', {
                        href: 'https://github.com/vizuh/click-trail-handler/blob/main/docs/reference/ABILITIES.md',
                        target: '_blank',
                        rel: 'noopener noreferrer'
                    }, __('What this opens, in detail (ABILITIES.md on GitHub)', 'click-trail-handler')))
            ]);
        }

        function renderDeliveryHealth() {
            var ops = getIn(settings, 'delivery.operations', {});
            var lastError = ops.last_error_code ? ops.last_error_code : __('None', 'click-trail-handler');

            return el(AppCard, {
                key: 'delivery-health',
                sectionId: 'delivery-health',
                icon: 'dashicons-chart-area',
                title: __('Delivery health', 'click-trail-handler'),
                description: __('Quick operational summary for queue health, recent delivery attempts, and debug state.', 'click-trail-handler')
            }, [
                !serverEnabled
                    ? el(InlineNotice, {
                        key: 'delivery-disabled',
                        warning: true,
                        icon: 'dashicons-warning',
                        text: __('Server-side delivery is currently off. Historical diagnostics can still appear until their retention window expires.', 'click-trail-handler')
                    })
                    : null,
                el('div', { key: 'stats', className: 'clicktrail-diagnostics-grid clicktrail-diagnostics-grid--compact' }, [
                    el('div', { key: 'queue', className: 'clicktrail-diagnostic-stat ' + ((ops.queue_pending || 0) > 0 ? 'clicktrail-diagnostic-stat--warn' : 'clicktrail-diagnostic-stat--ok') }, [
                        el('div', { key: 'label', className: 'clicktrail-diagnostic-stat__label' }, __('Queue Backlog', 'click-trail-handler')),
                        el('div', { key: 'value', className: 'clicktrail-diagnostic-stat__value' }, String(ops.queue_pending || 0)),
                        el('div', { key: 'sub', className: 'clicktrail-diagnostic-stat__sub' }, __('Due now: ', 'click-trail-handler') + String(ops.queue_due_now || 0))
                    ]),
                    el('div', { key: 'dispatch', className: 'clicktrail-diagnostic-stat clicktrail-diagnostic-stat--info' }, [
                        el('div', { key: 'label', className: 'clicktrail-diagnostic-stat__label' }, __('Last Dispatch', 'click-trail-handler')),
                        el('div', { key: 'value', className: 'clicktrail-diagnostic-stat__value' }, String(ops.latest_dispatch || __('No attempts yet', 'click-trail-handler'))),
                        el('div', { key: 'sub', className: 'clicktrail-diagnostic-stat__sub' }, String(ops.latest_dispatch_time || ''))
                    ]),
                    el('div', { key: 'error', className: 'clicktrail-diagnostic-stat ' + (ops.last_error_code ? 'clicktrail-diagnostic-stat--err' : 'clicktrail-diagnostic-stat--ok') }, [
                        el('div', { key: 'label', className: 'clicktrail-diagnostic-stat__label' }, __('Last Error', 'click-trail-handler')),
                        el('div', { key: 'value', className: 'clicktrail-diagnostic-stat__value' }, lastError),
                        el('div', { key: 'sub', className: 'clicktrail-diagnostic-stat__sub' }, String(ops.last_error_time || __('No errors recorded.', 'click-trail-handler')))
                    ]),
                    el('div', { key: 'debug', className: 'clicktrail-diagnostic-stat clicktrail-diagnostic-stat--neutral' }, [
                        el('div', { key: 'label', className: 'clicktrail-diagnostic-stat__label' }, __('Debug Logging', 'click-trail-handler')),
                        el('div', { key: 'value', className: 'clicktrail-diagnostic-stat__value' }, ops.debug_active ? __('Enabled', 'click-trail-handler') : __('Disabled', 'click-trail-handler')),
                        el('div', { key: 'sub', className: 'clicktrail-diagnostic-stat__sub' }, ops.debug_active ? String(ops.debug_until || '') : __('Enable it from Diagnostics when you need a short trace window.', 'click-trail-handler'))
                    ])
                ]),
                el('div', { key: 'links', className: 'clicktrail-ops-links' }, [
                    el(Button, {
                        key: 'diagnostics',
                        variant: 'secondary',
                        href: getIn(settings, 'urls.diagnostics', '#')
                    }, __('Open Diagnostics', 'click-trail-handler')),
                    el(Button, {
                        key: 'logs',
                        variant: 'secondary',
                        href: getIn(settings, 'urls.logs', '#')
                    }, __('Open Logs', 'click-trail-handler'))
                ])
            ]);
        }

        function renderPrivacyTab() {
            return [
                el(AppCard, {
                    key: 'delivery-privacy',
                    sectionId: 'delivery-privacy',
                    icon: 'dashicons-privacy',
                    title: __('Privacy & consent', 'click-trail-handler'),
                    description: __('Control when tracking is allowed to start and which consent signals ClickTrail should use.', 'click-trail-handler')
                }, [
                    renderToggle('delivery.privacy.enabled', __('Enable consent mode', 'click-trail-handler'), __('Gate attribution and event collection until consent requirements are satisfied.', 'click-trail-handler')),
                    renderSelect('delivery.privacy.mode', __('Consent behavior', 'click-trail-handler'), __('Strict: nothing is stored until the visitor agrees. Relaxed: campaign data is stored until the visitor declines. Region-based: consent is required in the regions below, and everywhere when the visitor\'s country is unknown; a developer filter or a trusted CDN country header supplies the country.', 'click-trail-handler'), {
                        disabled: !consentEnabled
                    }, [
                        { label: __('Strict', 'click-trail-handler'), value: 'strict' },
                        { label: __('Relaxed', 'click-trail-handler'), value: 'relaxed' },
                        { label: __('Region-based', 'click-trail-handler'), value: 'geo' }
                    ]),
                    renderTextarea('delivery.privacy.regions', __('Regions requiring consent', 'click-trail-handler'), __('One region per line. Examples: EEA, UK, CA, US-CA.', 'click-trail-handler'), {
                        disabled: !consentEnabled,
                        rows: 3,
                        placeholder: 'EEA\nUK'
                    }),
                    renderSelect('delivery.privacy.cmp_source', __('Consent source', 'click-trail-handler'), __('Which consent platform ClickTrail should listen to. ClickTrail buffers landing-page attribution to sessionStorage before consent resolves, so first-touch UTMs and click IDs are preserved even when the banner is accepted on a later page.', 'click-trail-handler'), {
                        disabled: !consentEnabled
                    }, [
                        { label: __('Auto-detect', 'click-trail-handler'), value: 'auto' },
                        { label: __('ClickTrail plugin', 'click-trail-handler'), value: 'plugin' },
                        { label: __('Cookiebot', 'click-trail-handler'), value: 'cookiebot' },
                        { label: __('OneTrust', 'click-trail-handler'), value: 'onetrust' },
                        { label: __('Complianz', 'click-trail-handler'), value: 'complianz' },
                        { label: __('CookieYes', 'click-trail-handler'), value: 'cookieyes' },
                        { label: __('WP Consent API', 'click-trail-handler'), value: 'wp_consent_api' },
                        { label: __('Google Tag Manager', 'click-trail-handler'), value: 'gtm' },
                        { label: __('Custom', 'click-trail-handler'), value: 'custom' }
                    ]),
                    renderText('delivery.privacy.cmp_timeout_ms', __('Consent wait time (ms)', 'click-trail-handler'), __('How long ClickTrail should wait for a consent signal before continuing.', 'click-trail-handler'), {
                        disabled: !consentEnabled,
                        type: 'number'
                    })
                ])
            ];
        }

        function renderDeliveryTab() {
            return [
                el(InlineNotice, {
                    key: 'delivery-note',
                    text: __('Most sites only need the server-side transport card. Consent settings are on the Privacy tab.', 'click-trail-handler')
                }),
                serverLocked
                    ? el(InlineNotice, {
                        key: 'network-note',
                        warning: true,
                        icon: 'dashicons-admin-site-alt3',
                        text: __('This site is currently using network defaults for server-side delivery. Disable the network toggle below to customize this site independently.', 'click-trail-handler')
                    })
                    : null,
                el(AppCard, {
                    key: 'delivery-server',
                    sectionId: 'delivery-server',
                    icon: 'dashicons-cloud',
                    title: __('Server-side transport', 'click-trail-handler'),
                    description: __('Route events through your own collector endpoint when you need a more durable delivery path.', 'click-trail-handler')
                }, [
                    !!getIn(settings, 'delivery.server.has_network_defaults', false)
                        ? renderToggle('delivery.server.use_network', __('Use network defaults', 'click-trail-handler'), __('Use the multisite network configuration for this site.', 'click-trail-handler'))
                        : null,
                    renderToggle('delivery.server.enabled', __('Enable server-side delivery', 'click-trail-handler'), __('Send events through your own collector endpoint.', 'click-trail-handler'), {
                        disabled: serverLocked
                    }),
                    renderText('delivery.server.endpoint_url', __('Collector URL', 'click-trail-handler'), __('Endpoint that receives server-side events.', 'click-trail-handler'), {
                        disabled: serverLocked || !serverEnabled,
                        placeholder: 'https://collect.example.com'
                    }),
                    renderSelect('delivery.server.adapter', __('Delivery adapter', 'click-trail-handler'), __('Choose the format best suited to your receiving endpoint.', 'click-trail-handler'), {
                        disabled: serverLocked || !serverEnabled
                    }, adapterRegistry.length ? adapterRegistry : [
                        { label: __('Generic Collector', 'click-trail-handler'), value: 'generic' },
                        { label: __('sGTM (Server GTM)', 'click-trail-handler'), value: 'sgtm' },
                        { label: __('Meta CAPI', 'click-trail-handler'), value: 'meta_capi' },
                        { label: __('Google Ads / GA4', 'click-trail-handler'), value: 'google_ads' },
                        { label: __('LinkedIn CAPI', 'click-trail-handler'), value: 'linkedin_capi' },
                        { label: __('Pinterest Conversions API', 'click-trail-handler'), value: 'pinterest_capi' },
                        { label: __('TikTok Events API', 'click-trail-handler'), value: 'tiktok_events_api' }
                    ]),
                    renderText('delivery.server.timeout', __('Request timeout (seconds)', 'click-trail-handler'), __('How long ClickTrail should wait before treating a delivery attempt as failed.', 'click-trail-handler'), {
                        disabled: serverLocked || !serverEnabled,
                        type: 'number'
                    }),
                    renderToggle('delivery.server.remote_failure_telemetry', __('Share anonymous failure counts', 'click-trail-handler'), __('Only aggregated failure counts are shared. No payloads or personal data are included.', 'click-trail-handler'), {
                        disabled: serverLocked || !serverEnabled
                    })
                ]),
                renderDeliveryHealth(),
                renderDeliveryAgents(),
                el(AppCard, {
                    key: 'delivery-advanced',
                    sectionId: 'delivery-advanced',
                    icon: 'dashicons-admin-tools',
                    title: __('Advanced delivery controls', 'click-trail-handler'),
                    description: __('Security, buffering, deduplication, and low-level transport controls for technical users.', 'click-trail-handler'),
                    collapsible: true,
                    collapsed: true,
                    tag: __('Advanced', 'click-trail-handler'),
                    tagClass: 'clicktrail-card__tag--muted'
                }, [
                    renderToggle('delivery.advanced.use_native_adapters', __('Use native platform adapters', 'click-trail-handler'), __('Prefer ClickTrail\'s built-in platform adapters when available.', 'click-trail-handler')),
                    renderToggle('delivery.advanced.store_event_diagnostics', __('Store structured event diagnostics', 'click-trail-handler'), __('Keep a structured intake buffer for troubleshooting and validation.', 'click-trail-handler')),
                    renderToggle('delivery.advanced.encrypt_saved_secrets', __('Encrypt saved secrets', 'click-trail-handler'), __('Encrypt stored secrets at rest when supported by the host environment.', 'click-trail-handler')),
                    renderText('delivery.advanced.token_ttl_seconds', __('Attribution token lifetime (seconds)', 'click-trail-handler'), __('Controls how long attribution tokens remain valid.', 'click-trail-handler'), { type: 'number' }),
                    renderText('delivery.advanced.token_nonce_limit', __('Maximum requests per token and session (hourly, 0 = default)', 'click-trail-handler'), __('Requests allowed per page token, visitor IP and session in one hour. 0 uses the built-in default (120 for browser events, 30 for attribution signing and WhatsApp references). Visitors sharing a cached page do not share a counter.', 'click-trail-handler'), { type: 'number' }),
                    renderText('delivery.advanced.webhook_replay_window', __('Webhook replay protection window (seconds)', 'click-trail-handler'), __('Reject webhook signatures that fall outside this replay window.', 'click-trail-handler'), { type: 'number' }),
                    renderText('delivery.advanced.rate_limit_window', __('API rate limit window (seconds)', 'click-trail-handler'), __('The time window used by intake rate limiting.', 'click-trail-handler'), { type: 'number' }),
                    renderText('delivery.advanced.rate_limit_limit', __('API requests allowed per window', 'click-trail-handler'), __('Maximum requests allowed within the configured rate limit window.', 'click-trail-handler'), { type: 'number' }),
                    renderTextarea('delivery.advanced.trusted_proxies', __('Trusted proxy IPs or CIDR ranges', 'click-trail-handler'), __('One proxy per line. Only add proxies you control.', 'click-trail-handler'), { rows: 3 }),
                    renderTextarea('delivery.advanced.allowed_token_hosts', __('Allowed token hosts', 'click-trail-handler'), __('Hosts allowed to mint or receive attribution tokens. One host per line.', 'click-trail-handler'), { rows: 3 }),
                    renderText('delivery.advanced.dispatch_buffer_size', __('Recent dispatch records kept', 'click-trail-handler'), __('How many recent dispatch attempts should be kept for diagnostics.', 'click-trail-handler'), { type: 'number' }),
                    renderText('delivery.advanced.failure_flush_interval', __('Failure summary flush interval (seconds)', 'click-trail-handler'), __('How often failure counters are flushed into hourly telemetry buckets.', 'click-trail-handler'), { type: 'number' }),
                    renderText('delivery.advanced.failure_bucket_retention', __('Failure summary retention (hours)', 'click-trail-handler'), __('How long failure telemetry buckets should be retained.', 'click-trail-handler'), { type: 'number' }),
                    renderText('delivery.advanced.dedup_ttl_seconds', __('Event deduplication window (seconds)', 'click-trail-handler'), __('How long dispatch deduplication markers should be kept.', 'click-trail-handler'), { type: 'number' })
                ])
            ];
        }

        function renderActiveTab() {
            if (activeTab === 'forms') {
                return renderFormsTab();
            }
            if (activeTab === 'events') {
                return renderEventsTab();
            }
            if (activeTab === 'privacy') {
                return renderPrivacyTab();
            }
            if (activeTab === 'delivery') {
                return renderDeliveryTab();
            }
            return renderCaptureTab();
        }

        return el('div', { className: 'clicktrail-settings-app' }, [
            el(PageHeader, {
                key: 'header',
                title: __('Settings', 'click-trail-handler'),
                description: __('Choose what ClickTrail captures, how it reaches your forms, what it asks consent for and where it sends events.', 'click-trail-handler')
            }),
            config.migrationNotice
                ? el(Notice, {
                    key: 'migration',
                    status: 'info',
                    isDismissible: false
                }, config.migrationNotice)
                : null,
            notice
                ? el(Notice, {
                    key: 'notice',
                    status: notice.status || 'info',
                    isDismissible: true,
                    onRemove: function () {
                        setNotice(null);
                    }
                }, notice.message || '')
                : null,
            el(SetupOverview, { key: 'overview', items: setupChecklist, statusItems: computeStatusItems(), onNavigate: navigateChecklistItem }),
            loading ? el('div', { key: 'loading', style: { marginBottom: '12px' } }, el(Spinner)) : null,
            el('h2', { key: 'tabs', className: 'nav-tab-wrapper clicktrail-app-tabs' }, tabOrder.map(function (slug) {
                var tab = tabs[slug] || {};
                return el('a', {
                    key: slug,
                    href: buildTabUrl(slug),
                    className: 'nav-tab ' + (slug === activeTab ? 'nav-tab-active' : ''),
                    onClick: function (event) {
                        switchTab(event, slug);
                    }
                }, [
                    el('span', {
                        key: 'icon',
                        className: 'dashicons ' + (tab.icon || 'dashicons-admin-generic'),
                        'aria-hidden': 'true'
                    }),
                    ' ',
                    tab.label || slug
                ]);
            })),
            activeMeta.description
                ? el('p', { key: 'tab-intro', className: 'clicktrail-tab-intro' }, activeMeta.description)
                : null,
            el('div', { key: 'panel', className: 'clicktrail-settings-panel' }, renderActiveTab()),
            el('div', { key: 'actions', className: 'clicktrail-save-bar' }, [
                el(Button, {
                    key: 'save',
                    variant: 'primary',
                    isBusy: saving,
                    disabled: saving || loading,
                    onClick: save
                }, __('Save Changes', 'click-trail-handler')),
                el(Button, {
                    key: 'reload',
                    variant: 'secondary',
                    disabled: saving || loading,
                    onClick: reload
                }, __('Reload Saved Settings', 'click-trail-handler'))
            ])
        ]);
    }

    function mount() {
        var builderRoot = document.getElementById('clicutcl-link-builder-root');
        var root = builderRoot || document.getElementById('clicutcl-admin-settings-root');
        var component = builderRoot ? LinkBuilderPage : App;
        if (!root) {
            return;
        }

        if (typeof wp.element.createRoot === 'function') {
            wp.element.createRoot(root).render(el(component));
        } else if (typeof wp.element.render === 'function') {
            wp.element.render(el(component), root);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', mount);
    } else {
        mount();
    }
})(window.wp, window.clicutclAdminSettingsConfig || {});
