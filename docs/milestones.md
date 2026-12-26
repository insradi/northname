# Milestones

Northname was built one piece of work at a time, from September to December 2026. Comments, tests and documents name the piece they came
with, as in "(P62)". This is what the numbers mean. They say where something comes from, not how important it is, and new work
doesn't need one.

| | |
|---|---|
| **Servers and pipeline** | |
| P00, P01 | The app's server, and the pipeline that tests a release and puts it in place |
| P02 | Authoritative DNS: a hidden primary that signs, and public secondaries |
| P03, P24 | The tunnel between the app and the .fi worker, and the signed protocol inside it ([node-protocol.md](node-protocol.md)) |
| P04 | Backups off site, tried out by themselves, and monitoring |
| P59, P76 | One tool that installs, updates, moves and restores a shop, and a demo of it |
| P72 | Accessibility, page weight and package security checked with every change |
| **The app's ground floor** | |
| P10, P11 | The Laravel app, sign-in and two-factor for customers and staff |
| P12 | English, Finnish and Swedish |
| P13, P15, P16 | Data model, pricing, and settings that live in the admin |
| P14, P46, P75 | Storefront, brand files, and a shop that can be called anything |
| **Registries** | |
| P20 | One contract for all registries, and a queue every registry call goes through |
| P21, P22, P29 | Dynadot: search, orders, transfers, and its whole catalogue |
| P23 | .ax, by hand: tasks for staff |
| P25, P26, P27 | .fi: the EPP worker, its commands, and a run through Traficom's own use cases |
| P28 | OVH |
| P43 | A nightly comparison with every registry |
| **Money** | |
| P30, P31 | Checkout, payments, account credit, bank transfer |
| P32, P33 | PayPal, BTCPay Server |
| P35, P36, P54 | Invoices and EU VAT, refunds, bank import and reconciliation, the yearly export |
| P71 | Promo codes, and credit for customers who bring others |
| **What customers have** | |
| P40, P66 | The client area, many domains at once, moves between accounts, new holders |
| P41, P63, P64 | DNS hosting with DNSSEC, ready-made templates, Domain Connect, health checks, history and undo |
| P42 | Renewals, expiry and restores |
| P44 | Email that is logged, and bounces that are noticed |
| P60, P61, P62 | The service box: web forwarding, parked pages, email forwarding |
| P65, P67 | Watching a taken name, WHOIS privacy |
| P70, P74 | Guides and free tools, an API with webhooks |
| P58 | Support |
| **Protection and duties** | |
| P47, P48, P49 | Fraud checks, abuse reports, protection against domain theft |
| P50, P53, P57 | Legal texts, the registries' rules, deleting data in time |
| P51 | The security review ([security-review.md](security-review.md)) |
| P45, P55 | The admin, staff roles, and what the shop itself has to renew |
| P56 | Drills, somebody who looks from outside, notices to every customer |
| P73 | This repository |
