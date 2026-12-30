# Changelog

## [Unreleased]

## [1.3.10] - 2026-12-30

- fix(cms-plugins): align php-sdk floor to ^1.14.2 and add standalone CI to all 11 Tier-1 CMS repos
- chore: rebuild canonical CMS package

## [1.3.9] - 2026-12-30

- fix(plugins,sdks): harden webhook env parity, retry storms, SSRF, redirects & release scripts (Waves 3-10)
- chore: bundle Paymos PHP SDK v1.14.2
- chore: rebuild canonical CMS package

## [1.3.8] - 2026-12-28

- security(plugins): enforce active-environment isolation and strict boolean is_test across 26 packages
- chore: bundle Paymos PHP SDK v1.14.1

## [1.3.7] - 2026-12-27

- chore: bundle Paymos PHP SDK v1.14.0

## [1.3.6] - 2026-12-26

- fix(givewp): allow a full refund of a donation accepted slightly below its total

- Allowed a full refund of a donation Paymos completed inside its underpayment tolerance (for example 9.95 of 10): the received amount is returned. Donations an earlier version kept back with `refund_amount_unavailable` can be refunded again. The overpayment refund stays hidden for such a donation, because it has no excess.

## [1.3.5] - 2026-12-26

- chore: bundle Paymos PHP SDK v1.13.4

## [1.3.4] - 2026-12-08

- chore: bundle Paymos PHP SDK v1.13.3
- chore: rebuild canonical CMS package

## [1.3.3] - 2026-11-30

- chore: rebuild canonical CMS package

## [1.3.2] - 2026-11-30

- chore: bundle Paymos PHP SDK v1.13.2
- chore: rebuild canonical CMS package

## [1.3.1] - 2026-11-29

- fix(wordpress): harden WooCommerce 11.3, EDD 3.7.3, GiveWP 4.20, and PHP SDK for WP 7.2 and PHP 8.6
- chore: bundle Paymos PHP SDK v1.13.1
- chore: rebuild canonical CMS package

## [1.3.0] - 2026-11-29

- feat(wordpress): prepare WooCommerce, EDD, and GiveWP plugins for WordPress 7.2 and PHP 8.6

## [1.2.0] - 2026-11-28

- fix(givewp): no refunds for tolerance-paid donations, green preflight
- docs(plugins): add 6-language READMEs (EN/zh-CN/ru/es/de/tr) and YouTube walkthrough previews across all 25 Paymos-labs repos
- chore: bundle Paymos PHP SDK v1.13.0
- chore: rebuild canonical CMS package

- Stopped offering and sending refunds for a donation Paymos completed inside its underpayment tolerance (for example 9.95 of 10). Paymos refuses both refund modes for such a payment, so the request ended as Failed; the plugin now keeps it waiting with `refund_amount_unavailable` without a request and hides the refund button for that mode.

## [1.1.1] - 2026-11-22

- chore: rebuild canonical CMS package

## [1.1.0] - 2026-11-21

- feat(release): automate Odoo 20.0 and GiveWP releases across all 21 ecosystem mirrors
- chore: bundle Paymos PHP SDK v1.11.1
- chore: rebuild canonical CMS package

## 1.0.1

- Trusted server-confirmed final `paid` settlement status, preserved 24-decimal NEAR amount formatting, and expanded tolerance refund reconciliation coverage.

## 1.0.0

- Added Paymos hosted checkout for one-time donations in GiveWP Visual and legacy forms.
- Added signed invoice verification, recovery of interrupted checkout, and native GiveWP receipts.
- Added full and overpayment refund requests and reconciliation for authorized GiveWP staff.
