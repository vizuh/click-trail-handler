# ClickTrail

![ClickTrail](.github/clicktrail-cover.png)

**Keep the campaign attached to the conversion.**

Someone clicks your ad. Three pages later, they send a form or place an order. By then the UTMs have dropped off the URL, and the lead looks like it came from nowhere.

ClickTrail keeps what the visitor arrived with: the UTMs, the ad click ID and the referrer, from their first visit and from their latest one. When they convert, ClickTrail saves that with the form entry or the WooCommerce order. For a Calendly booking it records the latest campaign and click ID that the booking link carried. You open the record and see where it came from.

ClickTrail records what arrived. It does not decide which click deserves the credit for a sale.

**[Install from WordPress.org](https://wordpress.org/plugins/click-trail-handler/)**

[![WordPress.org version](https://img.shields.io/wordpress/plugin/v/click-trail-handler?label=wordpress.org)](https://wordpress.org/plugins/click-trail-handler/)
[![Active installs](https://img.shields.io/wordpress/plugin/installs/click-trail-handler)](https://wordpress.org/plugins/click-trail-handler/)
[![Rating](https://img.shields.io/wordpress/plugin/rating/click-trail-handler)](https://wordpress.org/plugins/click-trail-handler/#reviews)
[![GitHub release](https://img.shields.io/github/v/release/vizuh/click-trail-handler?label=version&color=blue)](https://github.com/vizuh/click-trail-handler/releases)
[![License](https://img.shields.io/badge/license-GPL--2.0--or--later-green)](LICENSE)
[![PHP](https://img.shields.io/badge/PHP-8.1%2B-blue)](https://www.php.net/)
[![WordPress](https://img.shields.io/badge/WordPress-6.5%2B-blue)](https://wordpress.org/)
[![GitHub stars](https://img.shields.io/github/stars/vizuh/click-trail-handler?style=social)](https://github.com/vizuh/click-trail-handler/stargazers)

<p>
  <img src="assets/vizuh-logo.png" alt="Vizuh logo" width="120">
</p>

[Read in English](README.en.md)  
[Leia em Português (Brasil)](README.pt-BR.md)  
[Contributor Guide](CONTRIBUTING.md)  
[Guia de Contribuição](CONTRIBUTING.pt-BR.md)  
[Technical Docs](docs/README.md)  
[WordPress Readme](readme.txt)

## What you see

- **On the form entry and its notification email**: the `ct_*` fields you add are filled at submit with source, medium, campaign, click ID and landing page. A `ct_source_summary` field reads like `Google Ads / spring-sale / /landing`.
- **On the WooCommerce order**: a Marketing Attribution box and a Source column in the orders list, saved before the buyer leaves for an off-site payment page.
- **On one screen**: `ClickTrail > Conversions` lists the conversions ClickTrail recorded on your server, with first and last touch source, medium, campaign and landing page, filters and a CSV export. Free, on your own site, no account. Unreleased: on `main`, ships with the next release.
- **In Google Tag Manager, if you use it**: browser events reach the `dataLayer` with the campaign attached, and optional server-side delivery sends events as JSON to an endpoint you choose.

## Start here

Pick the path that matches your site.

- **WooCommerce store**: turn on Capture and WooCommerce. Orders carry the campaign. Add storefront events later if you want funnel signals.
- **Lead forms**: turn on Capture and Forms, then add the `ct_*` fields you want stored. Contact Form 7 fills the `ct_*` tags you reference, Fluent Forms and Ninja Forms keep the attribution with each submission even without fields, and Settings > Forms > Form field setup adds a standard set to a Gravity Forms, WPForms Pro, Formidable Forms or Forminator form in one click. The [form field table](README.en.md#form-fields) covers every form plugin.
- **GTM or server-side GTM**: turn on Capture, Events and Delivery. Events go to the `dataLayer`, and ClickTrail can send JSON to an endpoint you set.

Then open a private window (your own logged-in admin visits do not set the attribution cookie), visit your site with a test link such as `?utm_source=test&utm_medium=cpc&utm_campaign=install-check`, send one test form or place one test order, and look at what was stored. The [use-case guide](docs/guides/USE-CASES.md) and [tutorials](docs/tutorials/README.md) walk through each path.

## What it does

ClickTrail only acts on the parts you turn on and set up. That is what "configured" means everywhere in these docs.

- **Capture**: first touch and last touch, each with UTMs, ad click ID and referrer. Visits without UTMs are labelled from their referrer (search, social, AI assistants, referral). When a visitor returns through a new ad, the newest click is the one that travels. Stored in a first-party cookie with a `localStorage` copy; your own admin browsing stays out of it.
- **WooCommerce and Easy Digital Downloads**: the campaign is saved on the order before an off-site payment, and one `purchase` event can carry it to the `dataLayer`. WooCommerce adds optional storefront and order-status events. Orders that some express or smart-button payment flows create outside the normal checkout get no ClickTrail data. Order data has export, erase, retention and uninstall handling.
- **Ultimate Member**: a sign-up through an Ultimate Member form stores the visitor's attribution on the new user (only with marketing consent) and sends one `sign_up` event.
- **Forms**: the `ct_*` fields are filled at submit from the visitor's own cookie. They are empty in the page HTML, so a cached page never shows one visitor's data to another. Gravity Forms also gets a channel label, merge tags and a per-form switch. Fluent Forms and Ninja Forms keep the attribution with the submission even without fields, and Elementor Forms (Pro) submissions without fields are still kept in ClickTrail's own record.
- **WhatsApp, bookings and your other domains**: WhatsApp clicks send a `contact_whatsapp_start` event; links to domains you approve and Calendly links carry the campaign, and the signed Calendly webhook records the booking.
- **Events and delivery**: browser events to the `dataLayer`, signed webhooks from Calendly, HubSpot and Typeform, and optional server-side delivery with a retry queue and diagnostics.

[README.en.md](README.en.md) has the full reference: click IDs, every integration, installation and form fields.

## Agent and automation access

From 2.0.0, ClickTrail has read-only `wp clicktrail` commands with JSON output and, on WordPress 6.9+, read-only abilities that stay off until an administrator turns them on under ClickTrail > Settings > Delivery. Repair plans are proposals; nothing is applied, and data an agent reads leaves the site. Tested with unit doubles, not yet on a live site; see [README.en.md](README.en.md#agent-and-automation-access).

## Consent and privacy

When your settings require consent, ClickTrail stores nothing until the visitor agrees. It can follow its own banner, Cookiebot, OneTrust, Complianz, CookieYes, the WP Consent API, Google Tag Manager or a custom source, or detect the source for you. When consent is withdrawn, ClickTrail clears its storage and removes the parameters it added to links, and queued deliveries check consent again right before they are sent. Stored landing pages and referrers drop parameters such as email, phone and token. Campaign data older than the retention period you choose (90 days by default) is deleted in daily batches, including what is saved on orders. ClickTrail needs no account and sends nothing to Vizuh.

ClickTrail helps you implement consent. Whether your site complies still depends on your legal requirements and your settings.

## What it does not do

- It does not prove which click caused a sale, and it does not decide which channel deserves the revenue.
- It does not follow one person across devices, and it does not capture visitors with JavaScript disabled or blocked.
- It is not an analytics or reporting platform, a hosted server-side GTM platform, a lead manager or an ad optimizer. It works alongside GA4 and GTM.
- It does not install ad pixels. The Meta Pixel, Google tag and the rest stay yours, usually in GTM.
- It does not send events straight to Meta, Google, LinkedIn, Pinterest, TikTok or Reddit. Server-side delivery posts ClickTrail's own JSON to the collector URL you set; the delivery options named after Meta, Google Ads / GA4, LinkedIn, Pinterest and TikTok only set `schema_version` 2 and add a `collector` label for your collector.

## What we have tested

Ran end to end on a disposable WordPress test site with a real browser: Contact Form 7, Fluent Forms, WPForms Lite, Formidable Forms, Forminator, MetForm, SureForms, Easy Digital Downloads (Store gateway only), Ultimate Member, WooCommerce block checkout with a test cash-on-delivery order, and the signed Calendly webhook with a test payload. Contact Form 7 and the Calendly webhook run again in CI on every change to `main`; the others ran on earlier releases.

Not yet run on a test site: Gravity Forms, Elementor Forms (Pro), Ninja Forms, Everest Forms, JetFormBuilder, Kadence Blocks Forms, WPForms Pro, the HubSpot and Typeform webhooks, a live Calendly booking, server-side delivery to a real collector, real payment gateways (Stripe, PayPal, Square), the classic (shortcode) WooCommerce checkout, consent platforms other than ClickTrail's own banner, one-click form field setup, the `ct_source_summary` field in a stored entry or email, Safari, and real cache or optimizer plugins.

Having code for an integration is not proof that it works in production. Current status lives in the [integration reference](docs/reference/INTEGRATIONS.md) and the [machine-readable ledger](docs/reference/integration-capabilities.json). The [release-phasing plan](docs/guides/RELEASE-PHASING-AND-INTEGRATION-DOCS.md) shows what gets checked next.

The current release is 2.0.0 on GitHub and WordPress.org. The full reference (click IDs, integrations, installation) lives in [README.en.md](README.en.md); history is in the [changelog](changelog.txt).

## Documentation By Audience

- **GitHub visitors**: start with [README.en.md](README.en.md) or [README.pt-BR.md](README.pt-BR.md).
- **Contributors and reviewers**: use [CONTRIBUTING.md](CONTRIBUTING.md) or [CONTRIBUTING.pt-BR.md](CONTRIBUTING.pt-BR.md).
- **Engineers and agents**: use [docs/README.md](docs/README.md).
- **Implementation teams**: start with [use cases](docs/guides/USE-CASES.md) and the [tutorial index](docs/tutorials/README.md).
- **Anyone writing public copy** (readme, changelog, admin text): follow the [copy and voice guide](docs/guides/COPY-AND-VOICE-GUIDE.md).

## Repository Map

- [docs/README.md](docs/README.md): engineering index by task and subsystem
- [docs/guides/IMPLEMENTATION-PLAYBOOK.md](docs/guides/IMPLEMENTATION-PLAYBOOK.md): practical rollout guide for lead-gen, WooCommerce, cross-domain, consent-aware, and server-side setups
- [docs/architecture/PLUGIN-OVERVIEW.md](docs/architecture/PLUGIN-OVERVIEW.md): runtime architecture and module map
- [docs/reference/INTEGRATIONS.md](docs/reference/INTEGRATIONS.md): evidence-labelled forms, commerce, consent, webhook, GTM, platform, and delivery paths
- [docs/reference/integration-capabilities.json](docs/reference/integration-capabilities.json): machine-readable integration status and evidence ledger
- [docs/guides/RELEASE-PHASING-AND-INTEGRATION-DOCS.md](docs/guides/RELEASE-PHASING-AND-INTEGRATION-DOCS.md): separately gated release plan
- [docs/guides/COMPETITIVE-POSITIONING-AND-ACQUISITION-ROADMAP-2026-08-22.md](docs/guides/COMPETITIVE-POSITIONING-AND-ACQUISITION-ROADMAP-2026-08-22.md): proposition, copy, and client-acquisition roadmap
- [docs/guides/COPY-AND-VOICE-GUIDE.md](docs/guides/COPY-AND-VOICE-GUIDE.md): voice, claim wording, WordPress.org readme limits, and the in-product copy audit
- [docs/guides/SETTINGS-AND-ADMIN.md](docs/guides/SETTINGS-AND-ADMIN.md): current admin IA and option mapping
- [changelog.txt](changelog.txt): full plain-English release history aligned with the WordPress readme
- [.github/PULL_REQUEST_TEMPLATE.md](.github/PULL_REQUEST_TEMPLATE.md): PR checklist for repo changes

## Contributor Quick Start

1. Read [CONTRIBUTING.md](CONTRIBUTING.md).
2. Use [docs/README.md](docs/README.md) to find the canonical doc for the area you will change.
3. Keep product docs, technical docs, and changelog entries aligned with the implementation.

## Requirements

- WordPress 6.5+
- PHP 8.1+

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
