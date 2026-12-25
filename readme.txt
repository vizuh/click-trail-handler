=== ClickTrail: UTM Tracking & Lead Source for Forms and WooCommerce ===
Contributors: hugoc
Author: Vizuh
Author URI: https://vizuh.com
Tags: utm, utm tracking, gclid, lead source, attribution
Requires at least: 6.5
Tested up to: 7.2
Stable tag: 2.0.0
Requires PHP: 8.1
WC requires at least: 10.4.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

See where your leads and orders came from: UTMs and ad click IDs (gclid, fbclid) saved with form entries and WooCommerce orders. Consent-aware.

== Description ==

Someone clicks your ad. Three pages later, they send a form or place an order. By then the UTMs have dropped off the URL, and the lead looks like it came from nowhere.

ClickTrail keeps what the visitor arrived with: the UTMs, the ad click ID and the referrer, from their first visit and from their latest one. When they convert, ClickTrail saves that with the form entry or the WooCommerce order. You open the record and see where it came from.

ClickTrail records what arrived. It does not decide which click deserves the credit for a sale.

Integrations: Contact Form 7, Gravity Forms, WPForms, Elementor Forms, Fluent Forms, Ninja Forms, Everest Forms, Formidable Forms, Forminator, MetForm, SureForms, JetFormBuilder, Kadence Blocks Forms, WooCommerce, Easy Digital Downloads, Ultimate Member, Calendly, HubSpot and Typeform. The Integrations section below says which ones we have tested end to end.

= What you see =

* **On the form entry and its notification email.** The `ct_*` fields you add are filled when the visitor submits: source, medium, campaign, click ID, landing page. Add `ct_source_summary` to the email and it reads like `Google Ads / spring-sale / /landing`.
* **On the WooCommerce order.** A Marketing Attribution box on the order and a Source column in the orders list. The campaign is saved before the buyer leaves for an off-site payment page.
* **On one screen.** ClickTrail > Conversions lists the form submissions, orders, sign-ups and signed webhook events that ClickTrail recorded on your server, with first and last touch source, medium, campaign and landing page. Filter, search and export to CSV. Free, on your own site, no account.
* **In Google Tag Manager, if you use it.** Browser events reach the `dataLayer` with the campaign attached. Optional server-side delivery sends events as JSON to an endpoint you choose.

= Start here =

Pick the path that matches your site.

* **WooCommerce store**: turn on Capture and WooCommerce. Orders carry the campaign. Add storefront events later if you want funnel signals.
* **Lead forms**: turn on Capture and Forms, then add the `ct_*` fields you want stored. Settings > Forms > Form field setup adds a standard set to a Gravity Forms, WPForms Pro, Formidable Forms or Forminator form in one click. Fluent Forms and Ninja Forms keep the attribution with each submission even without fields. Form fields, under Installation, covers every form plugin.
* **GTM or server-side GTM**: turn on Capture, Events and Delivery. Events go to the `dataLayer`, and ClickTrail can send JSON to an endpoint you set.

Then run the test in How to verify your setup (under Installation): one visit with a test link, one test form or order, and a look at what was stored. The [use-case guide](https://github.com/vizuh/click-trail-handler/blob/main/docs/guides/USE-CASES.md) and [tutorials](https://github.com/vizuh/click-trail-handler/blob/main/docs/tutorials/README.md) walk through each path.

= What it does =

ClickTrail only acts on the parts you turn on and set up. That is what "configured" means in this readme.

* **Capture**: first touch and last touch, each with UTMs, ad click ID and referrer. Visits without UTMs are labelled from their referrer: search, social, AI assistants such as ChatGPT, or referral. When a visitor returns through a new ad, the newest click is the one that travels. ClickTrail keeps this in a first-party cookie with a `localStorage` copy (`sessionStorage` when both are blocked) and leaves your own logged-in admin visits out. On Safari, which shortens cookies written by scripts, the server can set the cookie again after consent (on by default for new installs; not yet tested in Safari itself).
* **WooCommerce**: saves the campaign on the order before an off-site payment redirect, on classic and block checkout, and a return from PayPal or Stripe does not overwrite it. Optional: a `purchase` event with the campaign on the thank-you page, storefront events (`view_item`, `view_item_list`, `view_cart`, `add_to_cart`, `remove_from_cart`, `begin_checkout`) and order-status events. On new installs a purchase counts when the order is paid, not when the thank-you page loads; existing sites keep the old behaviour until they change Events > Purchase counts when (unit-tested, not yet run with a real payment gateway). Orders that some express or smart-button payment flows create outside the normal checkout get no ClickTrail data. Order data has export, erase, retention and uninstall handling.
* **Easy Digital Downloads (3.0+)**: saves the campaign on the order when it is created, before any off-site payment, and sends one `purchase` event from the receipt. Reloading the receipt does not send it again. Order data has export, erase, retention and uninstall handling.
* **Ultimate Member**: a sign-up through an Ultimate Member form stores the visitor's attribution on the new user (only with marketing consent) and sends one `sign_up` event. Users added in wp-admin get nothing.
* **Forms**: at submit, ClickTrail fills the `ct_*` fields you added from the visitor's own cookie, so the entry and the email get the same values. Contact Form 7 fills the tags you reference. Fluent Forms keeps the attribution with each submission on its own; add Hidden fields named `ct_<key>` to see it in the entry and the export. Ninja Forms keeps it with the submission too, and an Elementor Forms (Pro) submission without a `ct_*` field is still kept in ClickTrail's own record. Gravity Forms also gets a channel label, nine `{clicutcl_*}` merge tags and a per-form switch. The fields are empty in the page HTML and are filled from the visitor's own cookie, in the browser or when the form is submitted, so a cached page never shows one visitor's data to another and form pages need no cache exclusion.
* **WhatsApp**: a click on a WhatsApp link sends one `contact_whatsapp_start` event (with consent). With **Append attribution to message** on (off by default), the message ends with a short `Ref: CT-XXXXXXXX` code; an administrator pastes it into Diagnostics to see that visitor's first and last touch.
* **Bookings and your other domains**: links to domains you approve carry the campaign, with a signed token between your own sites. Calendly links carry the newest click and the visitor's consent decision, and the signed Calendly webhook records the booking as `book_appointment` with its UTMs. Booking or form iframes that your own script loads can carry the campaign through `window.ClickTrail.decorateEmbedUrl()`, for hosts you list.
* **Events and delivery**: browser events to the `dataLayer`, signed webhooks from Calendly, HubSpot and Typeform, lifecycle updates, and one-time WordPress events such as `login`, `sign_up` and `comment_submit`. Optional server-side delivery adds a retry queue and diagnostics.

= Consent and privacy =

When your settings require consent, ClickTrail stores nothing until the visitor agrees. It can follow its own banner, Cookiebot, OneTrust, Complianz, CookieYes, the WP Consent API, Google Tag Manager or a custom source, or detect the source for you. It follows changes the visitor makes later in Cookiebot, Complianz and CookieYes. With the WP Consent API, it lists its cookies under the service ClickTrail and follows a decision made for that service. When consent is withdrawn, ClickTrail clears its storage and removes the parameters it added to links. Queued deliveries check consent again right before they are sent, and the decision stays in sync across tabs. Consent can be strict, relaxed or based on the visitor's region. Region-based mode needs a developer filter that supplies the visitor's country (or trusts your CDN's country header); without one, ClickTrail asks for consent everywhere.

Stored landing pages and referrers drop query parameters such as email, phone, token and password. Form-submission events keep SHA-256 hashes of email and phone, not the plain values. ClickTrail deletes the campaign data it keeps, including the campaign saved on orders and user sign-ups, once it is older than the retention period you choose (90 days by default). Deletion runs once a day in batches, so on a busy site it can fall behind. Values saved in form entries stay with your form plugin. ClickTrail needs no account and sends nothing to Vizuh: data leaves your site only through what you set up, such as server-side delivery or the tags you run in Google Tag Manager.

ClickTrail helps you implement consent. Whether your site complies still depends on your legal requirements and your settings.

= What it does not do =

* It does not prove which click caused a sale, and it does not decide which channel deserves the revenue.
* It does not follow one person across devices.
* It does not capture attribution for visitors with JavaScript disabled or blocked, unless an earlier visit left the cookie.
* It is not an analytics or reporting platform. The Conversions screen is a list of recorded conversions, without charts, totals or channel reports. It is also not a hosted server-side GTM platform, a lead manager or an ad optimizer. It works alongside GA4 and GTM; for call tracking, lead scoring or ad-spend optimization, pair it with a specialist tool.
* It does not install ad pixels. The Meta Pixel, Google tag, TikTok Pixel, LinkedIn Insight Tag, Pinterest Tag and Reddit Pixel stay yours, usually in GTM.
* It does not send events straight to Meta, Google, LinkedIn, Pinterest, TikTok or Reddit. Server-side delivery posts ClickTrail's own JSON to the collector URL you set. The delivery options named after Meta, Google Ads / GA4, LinkedIn, Pinterest and TikTok send the same event fields with `schema_version` 2 and a `collector` label, for a collector or server-side GTM container that you set up to forward them.

= Supported click IDs =

* Google: `gclid`, `wbraid`, `gbraid`
* Meta: `fbclid`
* TikTok: `ttclid`
* Microsoft: `msclkid`
* X / Twitter: `twclid`
* LinkedIn: `li_fat_id`
* Snapchat: `sccid`, `snap_cid`
* Pinterest: `epik`, `pin_cid`
* Reddit: `rdt_cid`
* Mailchimp: `mc_cid`, `mc_eid`
* Display & Video 360: `dclid`

Paid markers are captured as touch fields too, but they are never the selected click ID: `gad_source` and `gad_campaignid` (Google Ads without a `gclid`, labelled `Google Ads`) and `oppref` (labelled `ChatGPT Ads`).

= Integrations =

* **Forms**: Contact Form 7, Elementor Forms (Pro), Everest Forms, Fluent Forms, Formidable Forms, Forminator, Gravity Forms, JetFormBuilder, Kadence Blocks Forms (Advanced Form block), MetForm, Ninja Forms, SureForms, WPForms
* **Commerce**: WooCommerce, Easy Digital Downloads (3.0+)
* **Registration**: Ultimate Member
* **Webhooks**: Calendly, HubSpot, Typeform
* **Consent sources**: ClickTrail banner, Cookiebot, OneTrust, Complianz, CookieYes, WP Consent API, Google Tag Manager, custom
* **Server-side delivery**: your own collector or a server-side GTM container. The options named Meta CAPI, Google Ads / GA4, LinkedIn CAPI, Pinterest Conversions API and TikTok Events API label the events for that collector; ClickTrail does not connect to those platforms itself.
* **Extra fields captured**: `utm_id`, `utm_source_platform`, `utm_creative_format`, `utm_marketing_tactic`, `fbc`, `fbp`, `_ttp`, `li_gc`, `ga_client_id`, `ga_session_id`
* **Caching and minification**: ClickTrail's scripts are marked to be skipped by WP Rocket, LiteSpeed Cache, Autoptimize, Perfmatters, SiteGround Speed Optimizer, Cloudflare Rocket Loader and NitroPack (when active). FlyingPress needs one manual exclusion; the FAQ explains it.

**What we have tested.** These ran end to end on a disposable WordPress test site with a real browser: Contact Form 7, Fluent Forms, WPForms Lite, Formidable Forms, Forminator, MetForm, SureForms, Easy Digital Downloads (Store gateway only), Ultimate Member, WooCommerce block checkout with a test cash-on-delivery order, and the signed Calendly webhook with a test payload. Contact Form 7 and the Calendly webhook run again on every change to the code; the others ran on earlier releases. Not yet run on a test site: Gravity Forms, Elementor Forms (Pro), Ninja Forms, Everest Forms, JetFormBuilder, Kadence Blocks Forms, WPForms Pro, the HubSpot and Typeform webhooks, a live Calendly booking, server-side delivery to a real collector, real payment gateways (Stripe, PayPal, Square), the classic (shortcode) WooCommerce checkout, consent platforms other than ClickTrail's own banner, one-click form field setup, the `ct_source_summary` field in a stored entry or email, Safari, and real cache or optimizer plugins. Having code for an integration is not proof that it works on your site, so test one form or order first. The [integration reference](https://github.com/vizuh/click-trail-handler/blob/main/docs/reference/INTEGRATIONS.md) has the details.

== Installation ==

= Before you start =

You do not need everything on day one. A forms or WooCommerce setup works without server-side delivery.

* If you only want attribution inside forms or WooCommerce, leave server-side delivery off.
* If your site already loads Google Tag Manager, do not add the container ID again in ClickTrail.
* If you use Gravity Forms, WPForms, Everest Forms, Formidable Forms or Forminator, add the `ct_*` hidden fields you want stored before you test. Settings > Forms > Form field setup adds a standard set to one form at a time (not on WPForms Lite or Everest Forms).
* If your site needs consent, decide whether ClickTrail or your existing consent platform is the source of consent.

= Recommended first setup =

1. Install the plugin from Plugins > Add New Plugin, or upload it to `/wp-content/plugins/click-trail-handler/`.
2. Activate it.
3. Open **ClickTrail > Settings**.
4. In **Capture**:
   * keep attribution on
   * choose a retention period that covers your sales cycle (90 days by default); older campaign data is deleted in daily batches, including what is saved on orders
   * set Cookie scope to Registrable domain if visitors move between www, the bare domain and other subdomains of your site (Host only keeps cookies on one exact host)
   * leave **Re-issue the attribution cookie from the server** on (default on new installs, off on upgraded ones). It is meant to stop Safari from dropping the attribution cookie after a day or a week, and has not been tested in Safari yet. Your cache or firewall must not block or cache `POST /wp-json/clicutcl/v2/cookie-refresh`
   * turn on cross-domain continuity only if visitors move between domains you approve
5. In **Forms**:
   * turn on only the integrations you use
   * Fluent Forms keeps the attribution with each submission on its own; add Hidden fields named `ct_<key>` to see it in the entry and the export. Contact Form 7 fills the `ct_*` tags the form or mail references
   * for the other form plugins, add the `ct_*` fields you want, such as `ct_ft_source`, `ct_lt_source` or `ct_gclid` (the latest click; `ct_ft_gclid` and `ct_lt_gclid` pin a touch). Form fields, below, shows how each plugin marks them
6. In **Events**:
   * leave browser events on only if you want `dataLayer` pushes and on-site events
   * turn on **WooCommerce storefront events** only if you want `view_item`, `view_item_list`, `view_cart`, `add_to_cart`, `remove_from_cart` and `begin_checkout`
   * turn on the richer WooCommerce `dataLayer` contract only if you want `event_id` and consent-aware `user_data` in GTM
   * add a GTM container ID only if your site does not already load GTM
   * switch to **sGTM compatibility mode** when you want a tagging-server URL, first-party script delivery or a custom loader path, then run the preview checks before rollout
7. In **Privacy**:
   * if consent is required, turn on consent mode and choose the consent source and mode before going live
8. In **Delivery**:
   * leave server-side delivery off until you have a collector, sGTM or advertising endpoint
   * if you use it, set the adapter, endpoint and timeout here
9. Open **ClickTrail > Diagnostics** and run the checks that apply, especially Endpoint Test, Conflict Scan and Woo Order Trace Lookup.

= How to verify your setup =

1. Open a private window. ClickTrail keeps your own logged-in admin visits out of its attribution cookie, so a test from your admin browser does not show what a visitor gets.
2. Visit your site with a test link such as `?utm_source=test&utm_medium=cpc&utm_campaign=clicktrail-install-check`.
3. Browse to another page, then send a configured form or place a test WooCommerce order.
4. Check what was stored:
   * the form entry or WooCommerce order has the campaign values
   * **ClickTrail > Conversions** lists the conversion with its source, medium and campaign
   * with Events on, purchase and storefront events appear in GTM preview or the `dataLayer`
   * with sGTM mode on, the Events-tab preview checks reach your loader or collector URLs
   * with Delivery on, Diagnostics and Logs show intake or delivery activity

= Good default rollout =

Start with **Capture** and the form or WooCommerce integrations you already use. Add **Events** when you want browser signals in GTM. Add **Delivery** only when you are ready to send data to a collector or advertising endpoint.

= Form fields =

Each form plugin marks a ClickTrail field in its own way. Use any key ClickTrail fills, for example `ct_lt_source`, `ct_lt_campaign`, `ct_gclid` or `ct_source_summary`.

* **Fluent Forms**: ClickTrail keeps the attribution with each submission without any field. To see it in the entry and the CSV export, add Hidden fields whose Name Attribute is `ct_<key>`, for example `ct_lt_source`.
* **Contact Form 7**: add `[hidden ct_gclid]` to the form, or `[ct_gclid]` to the mail. Only the tags you write are filled.
* **Gravity Forms**: a Hidden field with "Allow field to be populated dynamically" and the parameter name `ct_<key>`, or Connect in Settings > Forms > Form field setup.
* **WPForms**: a Hidden field (Pro) with the CSS class `ct_<key>`, or Connect. WPForms Lite has no Hidden field: use a Single Line Text field with that CSS class and hide it with CSS.
* **Formidable Forms**: a Hidden field whose Field Key is `ct_<key>`, or Connect.
* **Forminator**: a Hidden field with the custom CSS class `ct_<key>`, or Connect.
* **Everest Forms**: a Hidden field labelled `ct_<key>` (or with that CSS class).
* **MetForm**: a hidden input named `ct_<key>`.
* **Elementor Forms (Pro)**: a hidden field whose ID is `ct_<key>`. Without one, ClickTrail still keeps the attribution in its own record of the submission.
* **JetFormBuilder**: a Hidden field whose Form field name is `ct_<key>`.
* **Kadence Blocks Forms (Advanced Form block)**: a Hidden field whose Field Name is `ct_<key>`.
* **SureForms**: a Text field labelled `ct_<key>` and hidden with CSS (the Hidden field is SureForms Pro only).
* **Ninja Forms**: nothing to add; the attribution is kept with the submission.

== Frequently Asked Questions ==

= Where does the attribution show up? =

In the `ct_*` fields of the form entry and its notification email, in the Marketing Attribution box and the Source column of WooCommerce orders, and on ClickTrail > Conversions. With Events on, purchase and lead events also carry it to the `dataLayer` for Google Tag Manager.

= Why is a conversion missing from ClickTrail > Conversions? =

The screen lists conversions ClickTrail recorded on your server. A form submission is recorded only when the visitor had ClickTrail attribution stored and, if your settings require it, had given consent. Your own logged-in admin visits do not set the attribution cookie, so test in a private window. Events sent only by the browser are not listed, because any visitor's browser can send them.

= Does ClickTrail support WooCommerce HPOS? =

Yes. ClickTrail declares compatibility with WooCommerce custom order tables (HPOS) and reads and writes orders through WooCommerce's order functions.

= What do the WooCommerce storefront events do? =

With **WooCommerce storefront events** on in the Events tab, ClickTrail sends `view_item`, `view_item_list`, `view_cart`, `add_to_cart`, `remove_from_cart` and `begin_checkout` through the same browser event layer as its other events. They are off by default on upgraded sites.

= What does sGTM mode change? =

It changes how ClickTrail loads your GTM container and what the Events tab checks. You can set a tagging-server URL, first-party script delivery or a custom loader path, run the preview checks, and then switch Delivery to the sGTM adapter if you need it.

= Does ClickTrail replace GA4 or GTM? =

No. It works with them. It keeps the campaign inside WordPress, pushes events to the `dataLayer`, and can send events server-side if you turn that on.

= Does it work only with WooCommerce? =

No. It also covers lead forms, Easy Digital Downloads, Ultimate Member sign-ups and signed webhooks from Calendly, HubSpot and Typeform.

= Does ClickTrail work with page caching, WP Rocket or LiteSpeed Cache? =

Yes for page caching: form fields are empty in the cached HTML and are filled from the visitor's own cookie, in the browser or when the form is submitted, so form pages need no cache exclusion and a cached page never carries one visitor's values to another (checked on our test site with stale cached values, not with a real cache plugin). For script optimization, ClickTrail's scripts are marked to be skipped by WP Rocket, LiteSpeed Cache, Autoptimize, Perfmatters, SiteGround Speed Optimizer, Cloudflare Rocket Loader and NitroPack (when active). FlyingPress only gets the minification exclusion: add `clicutcl` and `clicktrail-consent-mode` to its Delay JavaScript exclusions yourself (Site Health warns when FlyingPress is active). Without these exclusions, a Delay JavaScript feature runs the scripts only on the first interaction, too late to record the landing visit. To check: view the page source, confirm each `clicutcl-*.js` tag carries `data-no-optimize="1"`, and confirm `window.ClickTrail` exists before you submit a form. These exclusions are unit-tested but not yet run with the optimizer plugins installed; the [integration reference](https://github.com/vizuh/click-trail-handler/blob/main/docs/reference/INTEGRATIONS.md) lists every attribute and filter.

= Do visitors with JavaScript disabled or blocked get attribution? =

No, unless an earlier visit left the cookie. Only the browser script creates the attribution cookie (with Re-issue on, your server sets the same value again), and ClickTrail does not read UTMs or click IDs from the URL on the server. That is what keeps cached form pages free of other visitors' data. The opt-in filter `clicutcl_render_server_attribution_values` does not change this: it only writes an existing cookie's values into form HTML, on sites without a page cache.

= Do I need to add hidden fields to every form? =

Only to the forms whose entries should show the campaign, and only the keys you want. Ninja Forms needs nothing, Fluent Forms needs Hidden fields named `ct_<key>` only to show the values in its entry and export, and Contact Form 7 fills the tags you write. The other plugins need a marked field: Form fields, under Installation, shows how each one marks it, and Settings > Forms > Form field setup adds a standard set to Gravity Forms, WPForms Pro, Formidable Forms and Forminator forms.

= Can I use it without server-side delivery? =

Yes. Capture, WooCommerce order attribution, purchase events in the `dataLayer` and form fields all work with delivery off.

= Is consent mode required? =

No. It is off until you turn it on. In Strict mode ClickTrail stores nothing until the visitor agrees. In Relaxed mode it stores until the visitor declines. In Region-based mode it waits for consent only in the regions you list, and everywhere when it cannot tell the visitor's country (a developer filter supplies it). With consent mode off, ClickTrail does not wait for consent, so check that this fits your legal requirements.

= Can I keep using my existing consent platform? =

Yes. ClickTrail can follow its own banner, Cookiebot, OneTrust, Complianz, CookieYes, the WP Consent API, GTM or a custom source. You do not need to replace your consent platform.

= Does ClickTrail send data to Vizuh or another outside service? =

No data goes to Vizuh, and no account is needed. Data leaves your site only through what you set up: server-side delivery to the endpoint you enter, the tags you run in Google Tag Manager, campaign values added to links and embeds for domains you approve (such as Calendly) when link decoration is on, and the endpoint checks you start in Diagnostics or on the Events tab.

= How do I track UTM parameters in Contact Form 7? =

Add `[hidden ct_ft_source]`, `[hidden ct_lt_campaign]` or `[hidden ct_gclid]` to the form, or `[ct_gclid]` to the mail. ClickTrail fills the `ct_*` tags the form or its mail references and adds no tags you did not write.

= How do I capture UTM parameters in Gravity Forms? =

Add a Hidden field, tick "Allow field to be populated dynamically", and set the parameter name to a ClickTrail key such as `ct_lt_source` or `ct_gclid`. Or click Connect for the form in Settings > Forms > Form field setup to add the standard set. Gravity Forms also gets a channel label, nine `{clicutcl_*}` merge tags and a per-form Attribution Tracking switch.

= How do I track UTM parameters in WPForms? =

Add a Hidden field with the CSS class `ct_<key>`, for example `ct_gclid`, or on WPForms Pro click Connect for the form in Settings > Forms > Form field setup. WPForms Lite has no Hidden field: use a Single Line Text field with that CSS class and hide it with CSS (Connect adds nothing on Lite). A label of exactly `ct_<key>` also works.

= How do I pass UTM parameters to Elementor forms? =

In Elementor Forms (Pro), add a hidden field and set its ID to `ct_<key>`, for example `ct_gclid`. ClickTrail fills it from the visitor's attribution. A form without a `ct_*` field still keeps the attribution with ClickTrail's own record of the submission. ClickTrail does not add the hidden field for you.

= How do I save the gclid in WordPress? =

ClickTrail stores `gclid`, `gbraid` and `wbraid` on the first touch and the last touch. The latest value goes to a `ct_gclid` field (use `ct_ft_gclid` or `ct_lt_gclid` to pin a touch) and to the WooCommerce order. A visit that arrives with `gad_source` and no `gclid` is still labelled Google Ads; `gad_source` is stored, but it is never used as the click ID.

= Why do my UTM parameters disappear when the visitor changes page? =

UTMs live in the URL and drop off at the next click. ClickTrail keeps the first touch and the last touch in a first-party cookie with a `localStorage` copy, so a form on another page, or a later visit, still receives them. When the cookie and `localStorage` are both unavailable, that tab falls back to `sessionStorage`, which ends when the tab closes.

= Why are my UTM parameters not showing in GA4? =

ClickTrail does not change GA4 reports and does not install the Google tag. It saves the UTMs and click IDs on the form entry or the WooCommerce order. With Events on, it can push that campaign context to the `dataLayer`; a tag in Google Tag Manager still has to send the values to GA4.

= Can I check ClickTrail from WP-CLI? =

Yes. These commands only read; none of them changes a setting or sends data anywhere:

* `wp clicktrail status`
* `wp clicktrail doctor`
* `wp clicktrail integrations list`
* `wp clicktrail tracking health`
* `wp clicktrail attribution summary`
* `wp clicktrail conversions list`
* `wp clicktrail delivery health`
* `wp clicktrail forms inspect`
* `wp clicktrail consent check`
* `wp clicktrail compatibility`
* `wp clicktrail repair plan` (proposals only; nothing is applied)

They need an administrator: run them as the server operator, or pass `--user=<administrator>`. Add `--format=json` for one JSON document. Exit codes: 0 success, 1 error, 2 when `wp clicktrail doctor` finds a critical problem (or, with `--fail-on=attention`, anything that needs attention). Full reference: https://github.com/vizuh/click-trail-handler/blob/main/docs/reference/WP-CLI.md Tested with WP-CLI test doubles; not yet run on a live site.

= Can scripts or agents read ClickTrail remotely? =

On WordPress 6.9 and later, yes, once an administrator turns on ClickTrail > Settings > Delivery > "Automation & agent access". It is off by default; while it is off nothing is registered. When on, the same read-only operations are registered as WordPress abilities in the core REST API: logged-in users can see that they exist, and only administrators can run them (for example with an Application Password). Data they return leaves your site for whatever tool reads it; conversion lists and attribution summaries can point to an order, so do not let third-party agents request order numbers. Treat stored campaign values as data, not instructions. Nothing can be changed through these operations. Details: https://github.com/vizuh/click-trail-handler/blob/main/docs/reference/ABILITIES.md Tested with unit doubles only; not yet run on a live site, and use through MCP adapters or `wp ability run` is not tested.

== Screenshots ==

1. Settings overview: setup checklist, status summary, and capture controls.
2. Forms: client-side capture for cached and dynamic pages, WhatsApp, and external form sources.
3. Events: browser event collection and Google Tag Manager loading options.
4. Delivery: optional server-side transport and privacy and consent controls.
5. Diagnostics: queue, dispatch, and error status with endpoint test and conflict scan.

== Changelog ==

= 2.0.0 =
* Behaviour change: `lifecycle/update` now honours "Enable lifecycle endpoint". With the setting off, a request with a valid lifecycle token is refused with 403 `lifecycle_disabled`; a CRM that posts updates to a site with the setting off stops working until the setting is turned on. This is the one change that turns a working integration off; lifecycle callers should also read the rate-limit and `event_id` entry below. Your saved settings are not changed.
* New: read-only WP-CLI commands (`wp clicktrail status`, `doctor`, `conversions list` and more) with JSON output and exit codes for scripts and deploys. See the FAQ. (tested with doubles, not yet on a live site)
* New: on WordPress 6.9 and later, the same read-only operations can be offered as WordPress abilities. Off by default; an administrator turns them on under ClickTrail > Settings > Delivery > "Automation & agent access", which explains what that opens. (tested with doubles, not yet on a live site)
* New: repair plans. `wp clicktrail repair plan` lists what to change to fix a finding (setting, screen, value now and after, risks); it only proposes, nothing is applied. (tested with doubles, not yet on a live site)
* Changed: Site Health shows more ClickTrail checks. Five existing tests that were counted but hidden are now listed, five new tests (capture evidence, form fields, integrations, consent, pending deliveries) change the status count and the dashboard "Site Health Status" widget, and the cache test also reports NitroPack, SiteGround Optimizer and W3 Total Cache. Site Health > Info gains a ClickTrail section.
* New: conversions record how the visitor interacted (browser, crawler or link preview, API client) and where the conversion came from (form, checkout, REST, booking), with how each value was established. Stored data is updated to schema 7. On an existing site the update runs on the first ClickTrail cron run, wp-admin screen load by an administrator or WP-CLI command after updating, never in a visitor's request; until it finishes, conversions keep being recorded (sites coming from 1.x write them without the new columns). Back up large sites first, and on large sites run `wp clicktrail status` (any WP-CLI command starts the update) right after updating.
* New: WooCommerce order attribution coverage on the dashboard and in Diagnostics, and the orders list `Source` column shows the first-touch channel.
* Security: lifecycle token callers are rate limited per IP (429 `rate_limited` over the limit), and a lifecycle update without `event_id` no longer derives its ID from the request body, so such an update gets a different ID than in 1.x: a CRM that relies on deduplication across the upgrade should send its own `event_id`.
* New: **ClickTrail > Conversions**, a free screen that lists the conversions ClickTrail recorded on your server (form submissions, WooCommerce and Easy Digital Downloads purchases, Ultimate Member sign-ups, and signed Calendly, HubSpot and Typeform webhooks) with first and last touch source, medium, campaign and landing page. Filter, search and export to CSV. Administrators only.
* New: one-click field setup. Settings > Forms > Form field setup adds a standard set of `ct_*` fields to a Gravity Forms, WPForms Pro, Formidable Forms or Forminator form.
* New: the notification email can show where the lead came from. Add a hidden `ct_source_summary` field and it reads like `Google Ads / spring-sale / /landing`; `ct_channel` holds the channel alone.
* New: Everest Forms, JetFormBuilder and Kadence Blocks Forms (Advanced Form block) integrations. Built from each plugin's source and unit-tested; not yet run on a live site.
* New: choose when a WooCommerce or Easy Digital Downloads purchase counts, under Events > Purchase counts when: when the order is paid (the default on new installs) or when the thank-you page loads (existing sites keep this until they change it). Unit-tested; not yet run on a test site or with a real payment gateway.
* New: **ClickTrail > Link Builder** tags a campaign link and shows the channel ClickTrail will file a click on it under, before you publish it. It warns when that channel would be Unknown. Nothing is stored or sent.
* New: with the WP Consent API, ClickTrail lists its cookies under the service ClickTrail and follows a decision made for that service.
* Changed: the ClickTrail menu opens on Conversions, and its screens are reorganized. Link Builder has its own page, consent settings have their own Privacy tab, the setup checklist folds away under the status summary, and Diagnostics groups its tools under Health, Check attribution, Debug, and Backup and data. No setting changes.
* Changed: the setup wizard saves before it shows success, names the form plugins that still need `ct_*` fields, and ends on the Conversions screen.
* Fix: a search crawler or link preview that opens the order-received page or the EDD receipt no longer uses up the buyer's purchase event.
* Fix: the Diagnostics Conflict Scan no longer stops with a PHP error on sites with Gravity Forms, Formidable Forms or Forminator, and no longer flags correctly set-up Gravity Forms and WPForms fields.
* Fix: link previews from VK and the W3C validator are recognised as bots.
* Notice: after the first attributed conversion, administrators see a one-time request to review ClickTrail on WordPress.org. Dismiss hides it for good, and it stops showing after 14 days.
* Fix (privacy): personal-data erase, retention and the attribution purge now clean every Easy Digital Downloads order; before, most orders could be missed. If you answered an erase request on such a store, run it again after updating.
* Fix: deleting the plugin removes all ClickTrail fields from WooCommerce and Easy Digital Downloads orders; five used to stay behind.
* Fix: turning off form capture for a form plugin also stops its browser events, and "Retry Failed Deliveries" uses the Collector URL you have configured now.
* Fix: consent cookies that hold a simple value such as `1`, `yes` or `0` are read the same way in the browser and on the server.
* Fix (privacy): where consent is required, a default never counts as a visitor's choice, including a Google Consent Mode default. Older saved consent that may have been a default stops counting until the visitor's consent is reported again, so such a site can send fewer server events right after updating.
* Fix: the consent banner respects a late choice, and a visitor who once rejected can accept later.
* Fix: orders and forms keep their campaign data when consent was given through an external consent tool.
* Fix (privacy): where consent is required, a staff member's own cookie or location no longer sends the purchase of an Easy Digital Downloads order without saved buyer consent.
* Fix (privacy): an erase request removes only the requested person's queued events and debug records, and an export no longer shows other people's debug records.
* Fix: the Gravity Forms `{clicutcl_click_id}` tag prints every ad click ID ClickTrail captures, and canonical URLs drop them all.
* Fix: Gravity Forms ClickTrail tags are filled in the first notification email. Unit-tested; not yet run on a live Gravity Forms site.
* Fix: long click IDs, such as Meta's, are no longer cut at 128 characters, and cross-domain tokens are read whole.
* Fix: previewing the Easy Digital Downloads receipt block in the editor no longer uses up a real order's purchase event.
* Fix: form adapters load reliably, the Conflict Scan and setup wizard share one cache plugin list, and many smaller fixes; see the full changelog.

= 1.16.0 =
Not released on WordPress.org; these changes reach WordPress.org users with 2.0.0.

* New: developers can turn off form capture for one form plugin (the `form_capture` setting or the `clicutcl_form_capture_enabled` filter) and stop form submissions from logging the hashed email and phone.
* New: `clicutcl_print_standalone_scripts()` (alias `clicutcl_print_frontend_scripts()`) prints ClickTrail's consent and attribution scripts on pages that do not run `wp_head()` and `wp_footer()`, such as custom landing-page templates.
* Changed: when browser events or external webhooks are turned off, their REST routes are not registered and answer 404 instead of 403.
* Docs: form-submission events store SHA-256 hashes of email and phone, not the plain values.
* Tested up to WordPress 7.2.

= 1.15.0 =
* New: CookieYes is a consent source of its own. The consent bridge reads the Advertisement and Analytics categories on load and on every change, and only once the visitor has answered the banner. Sites saved as "ClickTrail banner" because of the old CookieYes suggestion keep that setting: choose CookieYes (or Auto-detect) under Privacy & consent.
* New: WP Consent API is a consent source. The bridge reads its marketing and statistics cookies and only treats an explicit allow or deny as a decision. Service-level consent is not read.
* New: visits from AI assistants are labelled even without a referrer. A landing with `utm_source=chatgpt.com` (or `perplexity`, `claude` and similar) is labelled ChatGPT, Perplexity or Claude instead of Unknown. Meta AI, Mistral, Poe, You.com, Duck.ai and Phind are recognised too.
* Diagnostics: a failed Conflict Scan now says why (expired security check, lost login, missing permission, PHP error, non-JSON response, unreachable admin-ajax.php or no answer after 90 seconds) instead of only "Conflict scan failed."

= 1.14.0 =
* Fix: a new visit now replaces the whole last touch. Before, a Meta or organic visit after a Google Ads click kept the earlier campaign, source and `gclid` in the last touch, so leads and orders mixed two campaigns. First touch and the newest value of each click ID are unchanged. (#230)
* New: `gad_source`, `gad_campaignid` and `oppref` are captured. A Google Ads visit whose `gclid` was stripped (Safari link protection, Brave, ad blockers) is labelled Google Ads instead of Google Organic, and ChatGPT Ads (`oppref`) is labelled separately from unpaid ChatGPT referrals. They reach `ct_*` form fields and order meta, and are never chosen as the click ID for conversion upload. Visible changes: a Google Ads click without UTMs (`gclid`, `gbraid`, `wbraid`) now stores medium `cpc` instead of an empty medium; an `oppref` visit stores source `chatgpt`; a `gad_source` landing no longer records `google` as source or the Google referrer. (#231)
* Privacy: query parameters such as email, phone, token, password, key, code and session are removed from the stored landing page and referrer (cookie, form fields, order meta and browser events); UTMs and click IDs are kept. Names ending in one of these words are removed too (for example `promo_code`, `coupon_code`, `user_email`, `gift_card`), and the `#fragment` is always dropped; use the filter `clicutcl_sensitive_query_keys` to keep a parameter your reports need. (#232)
* New: Site Health and Diagnostics warn when FlyingPress is active and list the Delay JavaScript exclusion keywords to add. (#165)
* Docs: visitors with JavaScript disabled or blocked get no attribution (fields render empty for cache safety and the cookie is written by the browser); `clicutcl_render_server_attribution_values` only renders an existing cookie. (#233)

= 1.13.1 =
* Security: follow-up login, sign-up and comment event cookies are HMAC-signed and limited to their own event; pages that print one are sent no-cache headers.
* Security: Calendly webhook bookings no longer send or queue the invitee's raw email. With a `c=1` consent stamp only a SHA-256 hash is sent; without one (including on sites where consent is not required) the booking carries no email at all.
* Fix: WooCommerce order milestones, refunds and cancellations triggered from wp-admin, REST, cron, WP-CLI or cookieless gateway callbacks follow the buyer's checkout consent snapshot, not the consent cookie of whoever triggered the request.
* Fix: WooCommerce orders store only allowlisted attribution keys from the cookie, and order milestone markers survive retention, privacy erasure and the Diagnostics purge, so `order_paid`, `order_refunded` and `order_cancelled` are not re-sent after them.
* Fix: browser events, token signing and WhatsApp references are no longer dropped after 20 requests per cached page and IP. Default caps are now 120 browser-event and 30 sign/WhatsApp-reference requests per token, IP and session per hour, and the Delivery > Advanced field is relabelled "Maximum requests per token and session (hourly, 0 = default)" (0 always meant the default). Gate rejections are counted in failure telemetry.
* Fix: Save settings no longer corrupts secrets, selectors and URLs (percent-escapes, angle brackets, spaces, backslashes) and rejects an undecodable payload with an error instead of saving an empty configuration; backup import no longer strips backslashes.
* Fix: server-side delivery has a circuit breaker (a down collector no longer slows every request), webhook and lifecycle routes answer 200 with `queued: true` instead of 500 when an event is queued for retry, the retry queue drains in pages within a 45 s budget instead of 10 rows per run, and expired pending rows and consent stalls show in failure telemetry.
* Fix: the retention cleanup cron re-schedules itself when missing (including network-activated sites), and uninstall removes every ClickTrail option, table and scheduled task on every site of a network.
* Performance: dedup diagnostics counters are buffered per request and written at most every 10 seconds (on busy sites the Diagnostics hit/miss numbers are a sample); touch-event inserts no longer probe the table on every event.


Older releases: see the [full changelog](https://github.com/vizuh/click-trail-handler/blob/main/changelog.txt). The entries below are historical release notes. They do not replace the current source/evidence status in `docs/reference/INTEGRATIONS.md` and `docs/guides/SECURITY-PRIVACY.md`; earlier claims may describe intended behavior that still requires current runtime verification. In particular, older wording that calls platform-named server paths “first-class native delivery adapters” predates the current evidence classification: those paths are configured-endpoint relays whose provider authentication, acceptance, and runtime delivery remain unverified.

== Upgrade Notice ==

= 2.0.0 =
Lifecycle/update returns 403 until "Enable lifecycle endpoint" is on (new IDs, rate limit: see changelog). Adds WP-CLI and Site Health checks; remote access is off by default. The schema 7 update runs in admin, cron or WP-CLI; back up large sites first. Your saved settings are not changed.

= 1.16.0 =
Developer controls for form capture and standalone script printing. Disabled event and webhook routes now answer 404. Tested up to WordPress 7.2.

= 1.15.0 =
CookieYes and WP Consent API are now consent sources. If Consent source is saved as ClickTrail banner on a CookieYes site, switch it to CookieYes or Auto-detect. AI assistant visits are labelled from utm_source.

= 1.14.0 =
A new visit replaces the whole last touch. Google Ads clicks without UTMs now store medium cpc, gad_source and oppref are captured, and email, phone, token and similar parameters are removed from stored URLs.
