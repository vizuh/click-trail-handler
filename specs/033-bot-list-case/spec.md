# Feature Specification: Case-insensitive bot list in the attribution script

**Feature Branch**: `ccr-91ff6eaf-3k60n9-bot-list-case`

**Created**: 2026-12-09

**Status**: Implemented in the PR that adds this file. Node VM test only; not run in a real browser.

**Input**: GitHub issue [#271](https://github.com/vizuh/click-trail-handler/issues/271).

## Context

`BotDetector.isBot()` (`assets/js/clicutcl-attribution.js:1761-1789` on `main` @ `619a4dc`) lowercases the user agent (`:1779`) and tests each list entry with `indexOf` (`:1780`). The entries `"vkShare"` and `"W3C_Validator"` (`:1771`) contain capitals, so they never matched and those clients were treated as visitors. When `isBot()` is true, the attribution constructor stops before capture (`:2470`).

## User Scenarios & Testing

### User Story 1 - Every listed bot is recognised whatever its case (Priority: P1)

**Independent Test**: `tools/qa/bot-detector.test.js` boots the real script in a vm with a given user agent and a `?gclid=G1` landing.

**Acceptance Scenarios**:

1. **Given** the user agent `Mozilla/5.0 (compatible; vkShare; +http://vk.com/dev/Share)`, **Then** nothing is stored.
2. **Given** the user agent `W3C_Validator/1.3 http://validator.w3.org/services`, **Then** nothing is stored.
3. **Given** a Googlebot user agent (a lowercase entry that already matched), **Then** nothing is stored, as before.
4. **Given** a normal desktop Chrome user agent, **Then** `gclid = G1` is stored, as before.

### Edge Cases

- A mixed-case entry added later must still match: the comparison lowercases each entry, not only these two.
- The list's contents are out of scope. Whether entries such as `whatsapp` also catch in-app browsers is not changed here.

## Requirements

- **FR-001**: The user-agent check MUST compare the lowercased user agent with each lowercased list entry.
- **FR-002**: No entry is added or removed.
- **FR-003**: `npm run test:attribution` MUST run the new test.

## Success Criteria

- **SC-001**: The two mixed-case cases fail on `main` and pass with the fix; the Googlebot and browser cases pass on both.
- **SC-002**: Existing `npm run smoke`, `test:consent` and `test:attribution` stay green.
