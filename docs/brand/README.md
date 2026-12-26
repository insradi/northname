# Northname brand sheet

Everything here is generated from the design that already exists in the app, by `npm run brand`
(`web/scripts/brand/build.mjs`; it runs where the app is built, so nobody needs image tools). Change a colour or the
wordmark in `web/scripts/brand/spec.mjs`, run it again, and every file below is rebuilt. Never edit the generated
files by hand.

Open [contact-sheet.html](contact-sheet.html) from this repository to see every asset on light and dark.

## The mark

A north arrow: `M7 0 L14 18 L7 13 L0 18 Z` in a 14 × 18 box, the same path the storefront header draws.

- **Clear space:** at least the width of the arrow on every side.
- **Smallest size:** 16 px tall on screen, 6 mm in print. Below that use the mark alone, never the lockup.
- **Don't:** recolour it outside the palette, outline it, add effects, stretch it, or put it on a busy photo.

## Wordmark and lockups

Lowercase `northname` in **Familjen Grotesk 700**, letter-spacing −0.02em, the same as the site header. In every
published file the letters are **outlined**, so no font file is needed to display them.

| File | Use |
|---|---|
| `mark.svg` | the arrow alone |
| `logo-horizontal.svg` | the everyday logo: arrow + wordmark |
| `logo-stacked.svg` | narrow spaces, e.g. a square advert |

Each comes in four variants: default (accent + ink), `-dark` (for dark backgrounds), `-black` and `-white`
(one colour, e.g. printing or a partner's page). PNG copies exist at 1× and 2× for places that can't take SVG.

## Colours

| Token | Light | Dark |
|---|---|---|
| Ground (page background) | `#EDF1EF` | `#0C151A` |
| Surface (cards) | `#F9FBFA` | `#121E24` |
| Ink (text) | `#102029` | `#E2EBEA` |
| Muted text | `#56676C` | `#8FA1A4` |
| Line | `#CAD4D2` | `#23343B` |
| Accent (the mark, links) | `#1F5E8C` | `#86BAE0` |

Status colours (from the app): ok `#2C7A57` / `#7CC6A1`, taken `#9B4332` / `#E39A86`.

## Fonts

| Use | Font | Licence |
|---|---|---|
| Display, wordmark | Familjen Grotesk | SIL Open Font License 1.1 |
| Body text | Hanken Grotesk | SIL Open Font License 1.1 |
| Domains, references, IDs | IBM Plex Mono | SIL Open Font License 1.1 |

All three are downloaded at build time and served from the shop's own domain. **Never** add a font CDN link: visitors'
browsers must not call fonts.googleapis.com, fonts.gstatic.com or fonts.bunny.net.

## Which file to use where

| Place | File |
|---|---|
| Browser tab | `web/public/favicon.ico` (16/32/48) and `favicon.svg` (follows light/dark) |
| Phone home screen | `web/public/apple-touch-icon.png`, `brand/icon-192.png`, `brand/icon-512.png`, `brand/icon-maskable-512.png`, `web/public/site.webmanifest` |
| Link previews (Facebook, X, LinkedIn, Slack, WhatsApp) | `brand/og-en.png`, `og-fi.png`, `og-sv.png` (1200 × 630), set per page language |
| Facebook page cover | `brand/facebook-cover.png` (851 × 315) |
| X header | `brand/x-header.png` (1500 × 500) |
| LinkedIn cover | `brand/linkedin-cover.png` (1128 × 191) |
| Profile picture anywhere | `brand/profile.png` (400 × 400, the mark alone so a circular crop still works) |
| Customer emails | `brand/email-logo.png` (`App\Support\Brand::emailLogo()`) |
| Invoice PDFs (P35) | `web/resources/brand/invoice-logo.svg`, `invoice-logo.png`, `invoice-logo-mono.svg` for one-colour printing |
| Admin panel | `brand/logo-horizontal.svg` and `-dark` (set in `AdminPanelProvider`), favicon as above |

Social covers are centred on purpose: Facebook, X and LinkedIn all place the profile picture over the bottom-left
corner of a cover.

## Rebuilding

```bash
# on server, in a copy of the repo
npm install && npm run build   # downloads the fonts
npm run brand                  # writes every file listed above
```

The script needs `public/build/assets` (the fonts Vite downloaded) and writes into `web/public/brand`,
`web/public`, `web/resources/brand` and `docs/brand`.
