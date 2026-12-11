# Feature Specification: No thank-you purchase or sent marker for crawlers, link previews and read-aloud agents

**Feature Branch**: `feat/thank-you-bot-gate`

**Created**: 2026-12-09

**Status**: Implemented in the PR from branch `ccr-91ff6eaf-3k60n9-thank-you-bot-gate` (P1 and P2, EDD included per the FR-005 default) on the current, not yet restructured `push_purchase_event()`: the gate sits after the consent checks and before the marker read, so it carries over unchanged when spec 014 lands. PHPUnit-covered only; unverified: a real order-received page fetched by a crawler and then a browser (SC-003), spec 014 `paid` mode (not on `main` yet), and the read-aloud agent token (GTM4WP #491 could not be read, so no read-aloud token is in the default list).

**Input**: GitHub issue [#257](https://github.com/vizuh/click-trail-handler/issues/257) and its scoping comment, the bot part only. The order-status rules (Failed, Cancelled, Pending, On hold) are owned by spec 014 (FR-007, FR-011: in `paid` mode a `purchase` only for a status in `paid_statuses()`) and are not repeated here.

## Context

- `push_purchase_event()` is hooked to `woocommerce_thankyou` (`includes/integrations/class-woocommerce.php:64`, function at `:228-304`). It checks consent (`:235-249`), the marker `_clicutcl_tracking_sent` (`:250-252`), retention (`:258-260`) and the claim lock (`:266-269`), dispatches the server copy (`:289`), prints the `dataLayer` purchase (`:290-295`) and writes the marker when `should_mark_milestone_sent( $result )` accepts the result (`:297-299`; a skipped result counts as sent on this path, `:829-848`).
- No user-agent check exists on this path. The only user-agent read in the class is the order's stored checkout user agent for the identity block (`:1165-1177`), which is the buyer's, not the requesting client's.
- A request that is not the buyer's browser (a crawler, a chat app fetching a link preview, a read-aloud agent opening the order-received URL, the GTM4WP #491 case cited in the issue) runs the same PHP: it dispatches the server copy and writes the marker, so the buyer's own later load finds the marker and pushes nothing. The browser `dataLayer` push in that request is lost because such clients usually do not run GTM.
- A browser-side bot list already exists in `assets/js/clicutcl-attribution.js:1762-1790` (`BotDetector`, used at `:2470` to pause attribution). It lowercases the user agent but contains the mixed-case entries `vkShare` and `W3C_Validator` (`:1771`), which therefore never match. It cannot help here because the thank-you purchase is decided in PHP.

### Marker split: already covered by spec 014

The issue comment proposes a two-part marker (the browser push marks once printed, whatever the server result; the server copy keeps its own marker). Spec 014 already defines this: one key `_clicutcl_tracking_sent` with values `''`, `server`, `browser`, `yes`, the browser and server channels each returning on their own value and a write unioning them (spec 014 FR-007(c); plan "Scope decisions" Marker row and the Contract block). This spec does not re-specify it. In legacy `thankyou` mode spec 014 FR-006 keeps 1.13.0 behaviour, including the suspected reprint after a delivery error that is neither queued nor skipped (issue comment item 4); that stays with spec 014 and its status-matrix tests.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - A bot request does not use up the purchase (Priority: P1)

A buyer pays. Before the buyer's browser loads the order-received page, a link-preview fetcher or read-aloud agent requests the same URL. ClickTrail emits nothing for that request and leaves the marker untouched, so the buyer's load emits the purchase as usual.

**Independent Test**: PHPUnit in the style of the existing Woo purchase tests, setting `$_SERVER['HTTP_USER_AGENT']` per case.

**Acceptance Scenarios**:

1. **Given** consent granted, an eligible order and a request user agent containing a listed token (case-insensitive), **When** `woocommerce_thankyou` fires, **Then** no `dataLayer` script is printed, no server dispatch happens, no lock is taken, the marker is unchanged and no spec 014 step event (`ct_thank_you_view`) is printed.
2. **Given** scenario 1 happened, **When** the buyer's browser then loads the page, **Then** the purchase is pushed and marked exactly as without the bot request, in both `thankyou` and `paid` modes.
3. **Given** a normal desktop or mobile browser user agent, or the in-app browsers of Facebook, Instagram and LINE, **Then** the behaviour is unchanged.
4. **Given** a site adds or removes a token through the filter, **Then** the gate follows the filtered list.

### User Story 2 - The EDD receipt follows the same gate (Priority: P2)

**Acceptance Scenarios**:

1. **Given** a listed user agent on the EDD receipt (`includes/integrations/class-edd.php:70`, `:113`), **Then** no push, no dispatch and no `yes` marker (`:180-182`).

### Edge Cases

- Empty or missing user agent: not treated as a bot. Some privacy tools strip it, and losing a real buyer's purchase is worse than letting one unknown client through.
- A token that also appears in a real buyer's in-app browser must not be listed; each default token needs a test against those in-app user agents.
- Paid-hook server dispatches in spec 014 `paid` mode (payment webhook, admin, cron) are not request-bound and are not gated; the bot gate covers only the customer-facing thank-you and receipt output.
- Prefetch and prerender requests from real browsers are out of scope; the existing lock and marker handle them (`class-woocommerce.php:262-269`).
- The specific user-agent string of the read-aloud agent in GTM4WP #491 is unverified: that issue could not be read in this session.

## Requirements *(mandatory)*

### Functional Requirements

- **FR-001**: One PHP helper (proposed `Bot_Request::is_non_buyer()`) MUST decide from the current request's `HTTP_USER_AGENT`, unslashed and lowercased, with substring matching against a lowercased token list. It never reads the order's stored user agent.
- **FR-002**: The default list MUST be short and limited to crawlers, link-preview fetchers and read-aloud agents, for example `googlebot`, `bingbot`, `applebot`, `facebookexternalhit`, `twitterbot`, `linkedinbot`, `slackbot`, `telegrambot`, `discordbot`, `skypeuripreview`, plus the read-aloud agent token once confirmed. [NEEDS CLARIFICATION: confirm the default tokens, especially link-preview and read-aloud agents. Recommended default: the list above, with the read-aloud token added only after it is confirmed from the GTM4WP #491 report or a live request log.]
- **FR-003**: The list MUST pass through a new filter (proposed `clicutcl_thank_you_bot_user_agents`, array of strings); non-string and empty entries are dropped.
- **FR-004**: In `push_purchase_event()` the gate MUST run after the consent checks and before the marker read, the retention check, the lock, the dispatch, the print and the marker write, in both `purchase_trigger` modes of spec 014. A gated request returns without output or side effects.
- **FR-005**: The EDD receipt MUST use the same helper at the same point. [NEEDS CLARIFICATION: include EDD in this change? Recommended default: yes; the receipt has the same read, print, mark sequence.]
- **FR-006**: When debug logging is on, a gated request records one line (order ID, matched token), with no other request data.
- **FR-007**: Docs: `docs/reference/HOOKS-REFERENCE.md` (the filter), `docs/reference/INTEGRATIONS.md` (Woo and EDD purchase flow), the readme WooCommerce section (the issue's acceptance item), `changelog.txt`.

## Success Criteria *(mandatory)*

- **SC-001**: PHPUnit: for each default token, zero output, zero dispatch and an unchanged marker; for the browser and in-app user agents, output identical to the ungated function.
- **SC-002**: PHPUnit: bot request then buyer request gives exactly one purchase per channel in both modes.
- **SC-003**: Harness: a real order-received page requested with a crawler user agent and then a browser user agent on a disposable site. Until then, source-present / runtime-unverified.

## Assumptions

- Crawlers and preview fetchers identify themselves in the user agent. A client that sends a browser user agent is not detected; this gate reduces the problem and does not remove it.
- Spec 014's restructured `push_purchase_event()` keeps a single entry point for the thank-you output.
