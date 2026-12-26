# Accessibility

The project aims at **WCAG 2.2 level AA** on every page a customer sees. The EU
Accessibility Act has covered online shops since June 2025; very small businesses are exempt for services, but the
target stands anyway.

## Checked on every push (P72)

`infra/scripts/10-ci-pipeline.sh` runs `web/scripts/quality/check.mjs` before anything is deployed:

- axe-core with the WCAG 2.0, 2.1 and 2.2 A and AA rules
- every page in `web/scripts/quality/pages.mjs`, in **light and dark** mode
- a serious or critical finding fails the push; smaller findings are printed in the log
- text in the very colour of its background, which axe itself only calls "incomplete" (since P65, which had such a button)
- the run also proves axe itself worked (it counts the rules evaluated)

The gate was verified against a deliberately broken page on 2026-09-23: missing alt text, an unlabelled field, low
contrast and a missing `lang` attribute were all caught.

## What a machine cannot check

These need a person, and the result belongs in the table below.

| Check | How | Last done |
|---|---|---|
| Screen reader: search, cart and checkout end to end | NVDA (Windows) or VoiceOver (macOS) | not yet |
| Keyboard only: buy a domain without a mouse | Tab, Shift+Tab, Enter, Space | not yet |
| Zoom to 200 % and 400 % reflow | browser zoom, 1280 × 900 | not yet |
| Text over images or gradients (axe reports "incomplete") | contrast checker | not yet |
| Finnish and Swedish wording read aloud | native speaker | not yet |

Do these before your shop opens, and again whenever the client area or the storefront's design changes noticeably. **If you have done one of
them, please tell the project** what you found: nobody has yet.

## When adding a page

1. Add it to `web/scripts/quality/pages.mjs` so it is checked from then on.
2. Give every field a `<label>`, every image an `alt`, and every button a name.
3. Keep the focus outline visible; don't remove it.
4. Use headings in order (`h1`, then `h2`), and one `h1` per page.
5. Colours come from the design tokens; they were checked for contrast in both themes.
