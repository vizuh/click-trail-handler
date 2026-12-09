# Feature Specification: Gravity Forms channel fallback honours a paid utm_medium

**Feature Branch**: `Atroci/ct-r3-1-gf-paid-medium`

**Status**: Implemented (PHP parity fixture). PHPUnit runs in CI; not run locally.

**Input**: GitHub issues [#263](https://github.com/vizuh/click-trail-handler/issues/263) and [#264](https://github.com/vizuh/click-trail-handler/issues/264).

## User Scenarios & Testing

### User Story 1 - A paid visit with an AI utm_source is labelled paid (Priority: P1)

`utm_source=perplexity&utm_medium=cpc` and `utm_source=chatgpt.com&utm_medium=paid` are labelled `Paid Search` by the browser classifier. The server-side Gravity Forms fallback labelled them Perplexity and ChatGPT.

**Independent Test**: `tests/unit/AiChannelParityTest.php` and `node tools/qa/ai-channel.test.js`, both reading `tests/fixtures/ai-channel/cases.json`.

**Acceptance Scenarios**:

1. **Given** a paid `utm_medium` (`cpc`, `ppc`, `paid`, `paidsearch`, `paid_social`) and an AI `utm_source`, **Then** PHP returns the same label as JS (`paidLabelFromSource`).
2. **Given** click IDs, `oppref` or email-platform signals, **Then** they still win.

## Requirements

- **FR-001**: `Gf_Channel_Resolver` mirrors JS `PAID_MEDIUMS` and `paidLabelFromSource()`, placed after the email-platform step and before the AI `utm_source` step.
- **FR-002**: The `fbclid` paid-medium check uses the same `PAID_MEDIUMS` list as JS.
- **FR-003**: `Setup_Detector` comment about WP Consent API ordering states what the order does (display order), not that it wins the suggestion. No behaviour change (#264).
- JS is the source of truth and is unchanged.
