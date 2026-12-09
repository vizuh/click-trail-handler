# Implementation Plan: Gravity Forms paid-medium channel

**Spec**: [spec.md](spec.md) | **Issues**: #263, #264

Add `PAID_MEDIUMS` and `paid_label_from_source()` to `Gf_Channel_Resolver` and call them before the AI source step. Extend the shared fixture with paid-medium cases (JS already passes them). Rewrite one comment in `Setup_Detector`.

## Repo gates

No docs trigger: `docs/reference/INTEGRATIONS.md` already states a paid `utm_medium` wins over AI `utm_source`. Changelog is proposed in the PR body.
