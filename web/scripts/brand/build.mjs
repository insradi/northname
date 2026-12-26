#!/usr/bin/env node
/**
 * Builds every brand asset from the design that already exists (P46). Run on server:
 *
 *   npm run brand
 *
 * A build does it by itself when the files in the repository are for another shop (ensure.mjs, P75).
 *
 * This runs where the app is built, so nobody needs image tools on their own computer. It needs the fonts Vite downloaded
 * (`npm run build` first): the wordmark's letters are turned into outlines, so no published SVG needs a font file.
 *
 * Outputs (all overwritten, never hand-edited):
 *   public/brand/…            logos, icons and social images
 *   public/favicon.ico|svg, public/apple-touch-icon.png, public/site.webmanifest
 *   resources/brand/…         the invoice logo, for PDFs (P35), and made-for.json: whose name the files carry
 *   ../docs/brand/contact-sheet.html, where that folder exists
 */
import { Resvg } from '@resvg/resvg-js';
import { existsSync, mkdirSync, readdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import opentype from 'opentype.js';
import { decompress } from 'wawoff2';
import { shop } from './shop.mjs';
import { colors, mark, site, social, wordmark } from './spec.mjs';

const web = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const out = {
    brand: join(web, 'public', 'brand'),
    publicRoot: join(web, 'public'),
    resources: join(web, 'resources', 'brand'),
    docs: join(web, '..', 'docs', 'brand'),
};

for (const dir of [out.brand, out.publicRoot, out.resources]) {
    mkdirSync(dir, { recursive: true });
}

/* ------------------------------------------------------------------ the wordmark, as outlines */

function fontFile() {
    const assets = join(web, 'public', 'build', 'assets');

    if (!existsSync(assets)) {
        throw new Error('public/build/assets is missing: run `npm run build` first, so the fonts are downloaded.');
    }

    const name = readdirSync(assets)
        .filter((file) => file.startsWith(`${wordmark.family}-${wordmark.weight}-normal`) && file.endsWith('.woff2'))
        .sort()[0];

    if (!name) {
        throw new Error(`No ${wordmark.family} ${wordmark.weight} woff2 in public/build/assets.`);
    }

    return join(assets, name);
}

const ttf = await decompress(readFileSync(fontFile()));
const font = opentype.parse(Uint8Array.from(ttf).buffer);

// A name the font has no letters for (Cyrillic, Greek) can't be drawn: the logo is then the mark alone.
const missing = [...wordmark.text].filter((character) => font.charToGlyphIndex(character) === 0);

if (missing.length > 0) {
    console.warn(`The font has no ${[...new Set(missing)].join(' ')}: the logo is drawn without the name. Use a logo of your own (see ensure.mjs).`);
}

const letters = missing.length > 0 ? '' : wordmark.text;

/**
 * The wordmark as one path, drawn from (0, 0) as the text baseline, with the tracking of the storefront header.
 */
function wordmarkPath(size) {
    if (letters === '') {
        return { d: '', width: 0 };
    }

    const parts = [];
    let x = 0;

    for (const character of letters) {
        const glyph = font.charToGlyph(character);
        parts.push(glyph.getPath(x, 0, size).toPathData(3));
        x += (glyph.advanceWidth / font.unitsPerEm) * size + wordmark.tracking * size;
    }

    return { d: parts.join(' '), width: x - wordmark.tracking * size };
}

/** Cap height of the font at this size, so the mark and the letters line up. */
function capHeight(size) {
    return ((font.tables.os2?.sCapHeight || font.unitsPerEm * 0.72) / font.unitsPerEm) * size;
}

/* ------------------------------------------------------------------ pieces of SVG */

const round = (value) => Number(value.toFixed(2));

function markSvg(x, y, height, fill) {
    const scale = height / mark.height;

    return `<path transform="translate(${round(x)} ${round(y)}) scale(${round(scale)})" d="${mark.path}" fill="${fill}"/>`;
}

/**
 * Mark and wordmark side by side, sitting on one baseline, as in the site header.
 */
function lockup({ size, markFill, textFill, x = 0, y = 0 }) {
    const word = wordmarkPath(size);
    const markHeight = wordmark.markRatio * size;
    const gap = letters === '' ? 0 : wordmark.gapRatio * size;
    const cap = capHeight(size);
    // The mark is centred on the letters' cap height, like `align-self: center` in the header.
    const markTop = y - cap / 2 - markHeight / 2;
    const markWidth = (mark.width / mark.height) * markHeight;

    return {
        svg: `${markSvg(x, markTop, markHeight, markFill)}<path transform="translate(${round(x + markWidth + gap)} ${round(y)})" d="${word.d}" fill="${textFill}"/>`,
        width: markWidth + gap + word.width,
        height: Math.max(markHeight, cap),
        cap,
        markWidth,
    };
}

function svgDocument(width, height, body, { background = null, style = '' } = {}) {
    const back = background === null ? '' : `<rect width="${round(width)}" height="${round(height)}" fill="${background}"/>`;

    return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${round(width)} ${round(height)}" width="${round(width)}" height="${round(height)}" role="img" aria-label="${site.name}">${style}${back}${body}</svg>\n`;
}

/** The hero's contour lines, quietly, as a background for the social images. */
function contours(width, height, colour) {
    const lines = [];

    for (let index = 0; index < 7; index++) {
        const offset = height * (0.18 + index * 0.16);
        const sway = height * (0.1 + (index % 3) * 0.05);
        lines.push(
            `<path d="M${-width * 0.05} ${round(offset)} C ${round(width * 0.25)} ${round(offset - sway)}, ${round(width * 0.6)} ${round(offset + sway)}, ${round(width * 1.05)} ${round(offset - sway * 0.4)}" fill="none" stroke="${colour}" stroke-width="${round(Math.max(1, height / 320))}" opacity="${index % 2 === 0 ? 0.5 : 0.3}"/>`
        );
    }

    return lines.join('');
}

/* ------------------------------------------------------------------ writing files */

const written = [];

function writeSvg(dir, name, svg) {
    writeFileSync(join(dir, name), svg);
    written.push(name);
}

function writePng(dir, name, svg, width) {
    const png = new Resvg(svg, { fitTo: { mode: 'width', value: Math.round(width) }, background: 'rgba(0,0,0,0)' })
        .render()
        .asPng();
    writeFileSync(join(dir, name), png);
    written.push(name);

    return png;
}

/** An .ico holding PNG images, which every browser since IE11 reads. */
function writeIco(path, images) {
    const header = Buffer.alloc(6 + images.length * 16);
    header.writeUInt16LE(0, 0);
    header.writeUInt16LE(1, 2);
    header.writeUInt16LE(images.length, 4);

    let offset = header.length;

    images.forEach(({ size, png }, index) => {
        const entry = 6 + index * 16;
        header.writeUInt8(size >= 256 ? 0 : size, entry);
        header.writeUInt8(size >= 256 ? 0 : size, entry + 1);
        header.writeUInt8(0, entry + 2);
        header.writeUInt8(0, entry + 3);
        header.writeUInt16LE(1, entry + 4);
        header.writeUInt16LE(32, entry + 6);
        header.writeUInt32LE(png.length, entry + 8);
        header.writeUInt32LE(offset, entry + 12);
        offset += png.length;
    });

    writeFileSync(path, Buffer.concat([header, ...images.map((image) => image.png)]));
}

/* ------------------------------------------------------------------ 1. logos */

const logoVariants = {
    '': { markFill: colors.light.accent, textFill: colors.light.ink },
    '-dark': { markFill: colors.dark.accent, textFill: colors.dark.ink },
    '-black': { markFill: '#000000', textFill: '#000000' },
    '-white': { markFill: '#FFFFFF', textFill: '#FFFFFF' },
};

const size = 100;
const pad = size * 0.12;

for (const [suffix, fills] of Object.entries(logoVariants)) {
    // Mark on its own.
    const markHeight = size;
    const markWidth = (mark.width / mark.height) * markHeight;
    writeSvg(out.brand, `mark${suffix}.svg`, svgDocument(markWidth, markHeight, markSvg(0, 0, markHeight, fills.markFill)));

    // Horizontal lockup.
    const horizontal = lockup({ size, ...fills, x: pad, y: pad + capHeight(size) });
    writeSvg(
        out.brand,
        `logo-horizontal${suffix}.svg`,
        svgDocument(horizontal.width + pad * 2, horizontal.height + pad * 2, horizontal.svg)
    );

    // Stacked lockup: mark above the wordmark.
    const word = wordmarkPath(size);
    const stackMark = size * 1.6;
    const stackMarkWidth = (mark.width / mark.height) * stackMark;
    const stackWidth = Math.max(word.width, stackMarkWidth) + pad * 2;
    const baseline = pad + stackMark + size * 0.55 + capHeight(size);
    const stacked =
        markSvg((stackWidth - stackMarkWidth) / 2, pad, stackMark, fills.markFill) +
        `<path transform="translate(${round((stackWidth - word.width) / 2)} ${round(baseline)})" d="${word.d}" fill="${fills.textFill}"/>`;
    writeSvg(out.brand, `logo-stacked${suffix}.svg`, svgDocument(stackWidth, baseline + pad, stacked));
}

// Raster copies of the logo, for places that can't take SVG (email, some documents).
for (const [name, width] of [
    ['logo-horizontal', 480],
    ['logo-horizontal-dark', 480],
    ['mark', 128],
]) {
    const svg = readFileSync(join(out.brand, `${name}.svg`), 'utf8');
    writePng(out.brand, `${name}.png`, svg, width);
    writePng(out.brand, `${name}@2x.png`, svg, width * 2);
}

/* ------------------------------------------------------------------ 2. icons */

/** The mark centred in a square, optionally on a filled background. */
function iconSvg(box, { background = null, fill = colors.light.accent, scale = 0.56, radius = 0 } = {}) {
    const height = box * scale;
    const width = (mark.width / mark.height) * height;
    const back =
        background === null
            ? ''
            : `<rect width="${box}" height="${box}" rx="${round(radius)}" fill="${background}"/>`;

    return svgDocument(box, box, back + markSvg((box - width) / 2, (box - height) / 2, height, fill));
}

// favicon.svg follows the browser's light or dark theme.
writeSvg(
    out.publicRoot,
    'favicon.svg',
    svgDocument(
        64,
        64,
        `<path class="mark" transform="translate(${round((64 - (mark.width / mark.height) * 40) / 2)} 12) scale(${round(40 / mark.height)})" d="${mark.path}"/>`,
        {
            style: `<style>.mark{fill:${colors.light.accent}}@media (prefers-color-scheme:dark){.mark{fill:${colors.dark.accent}}}</style>`,
        }
    )
);

const icoSizes = [16, 32, 48];
writeIco(
    join(out.publicRoot, 'favicon.ico'),
    icoSizes.map((box) => ({
        size: box,
        png: new Resvg(iconSvg(64, { background: colors.light.ground, fill: colors.light.accent, radius: 8 }), {
            fitTo: { mode: 'width', value: box },
        })
            .render()
            .asPng(),
    }))
);
written.push('favicon.ico');

writePng(out.publicRoot, 'apple-touch-icon.png', iconSvg(180, { background: colors.light.ground, fill: colors.light.accent, radius: 38 }), 180);
writePng(out.brand, 'icon-192.png', iconSvg(192, { background: colors.light.ground, fill: colors.light.accent, radius: 40 }), 192);
writePng(out.brand, 'icon-512.png', iconSvg(512, { background: colors.light.ground, fill: colors.light.accent, radius: 108 }), 512);
// Maskable: the safe area is the middle 80 %, so the mark is smaller and the background fills the square.
writePng(out.brand, 'icon-maskable-512.png', iconSvg(512, { background: colors.light.accent, fill: colors.light.surface, scale: 0.38 }), 512);
// A square icon for the admin panel and anywhere a small PNG is easier than an SVG.
writePng(out.brand, 'icon-96.png', iconSvg(96, { background: colors.light.ground, fill: colors.light.accent, radius: 20 }), 96);

writeFileSync(
    join(out.publicRoot, 'site.webmanifest'),
    `${JSON.stringify(
        {
            name: site.name,
            short_name: site.name,
            description: site.taglineKey,
            start_url: '/',
            display: 'browser',
            background_color: colors.light.ground,
            theme_color: colors.light.ground,
            icons: [
                { src: '/brand/icon-192.png', sizes: '192x192', type: 'image/png' },
                { src: '/brand/icon-512.png', sizes: '512x512', type: 'image/png' },
                { src: '/brand/icon-maskable-512.png', sizes: '512x512', type: 'image/png', purpose: 'maskable' },
            ],
        },
        null,
        4
    )}\n`
);
written.push('site.webmanifest');

/* ------------------------------------------------------------------ 3. social images */

/** The link previews' words, in every language that has a file in lang. */
function taglines() {
    const folder = join(web, 'lang');
    const locales = readdirSync(folder).filter((file) => file.endsWith('.json')).map((file) => file.slice(0, -'.json'.length)).sort();

    return Object.fromEntries(locales.map((locale) => [locale, JSON.parse(readFileSync(join(folder, `${locale}.json`), 'utf8'))[site.taglineKey] || site.taglineKey]));
}

/** One line of text as outlines, at a given size. */
function textPath(text, size, x, y, fill, { anchor = 'start' } = {}) {
    const path = font.getPath(text, 0, 0, size);
    const width = font.getAdvanceWidth(text, size);
    const left = anchor === 'middle' ? x - width / 2 : x;

    return { svg: `<g transform="translate(${round(left)} ${round(y)})"><path d="${path.toPathData(3)}" fill="${fill}"/></g>`, width };
}

function socialSvg({ width, height, safe, tagline, square }, text, theme = colors.light) {
    // A profile picture is cropped to a circle everywhere, so it carries the mark alone.
    if (square) {
        const markHeight = height * 0.42;
        const markWidth = (mark.width / mark.height) * markHeight;

        return svgDocument(
            width,
            height,
            `<rect width="${width}" height="${height}" fill="${theme.ground}"/>` +
                contours(width, height, 'rgba(31,94,140,.18)') +
                markSvg((width - markWidth) / 2, (height - markHeight) / 2, markHeight, theme.accent)
        );
    }

    const inner = Math.min(width, height);
    const wanted = square ? inner * 0.22 : Math.min(height * 0.16, width * 0.075);
    // A long name gets smaller letters, so it stays inside what a platform never crops.
    const logoSize = Math.min(wanted, (wanted * width * safe) / lockup({ size: wanted, markFill: '', textFill: '' }).width);
    // Always centred: Facebook, X and LinkedIn all put the profile picture over the bottom-left of a cover.
    const centre = true;
    const block = lockup({ size: logoSize, markFill: theme.accent, textFill: theme.ink, x: 0, y: 0 });
    const x = centre ? (width - block.width) / 2 : width * ((1 - safe) / 2 + 0.02);
    const baselineY = centre ? height * (tagline ? 0.46 : 0.56) : height * 0.5;

    let body =
        `<rect width="${width}" height="${height}" fill="${theme.ground}"/>` +
        contours(width, height, theme.accent === colors.light.accent ? 'rgba(31,94,140,.28)' : 'rgba(134,186,224,.20)') +
        `<g transform="translate(${round(x)} ${round(baselineY)})">${block.svg}</g>`;

    if (tagline && text) {
        const taglineSize = logoSize * 0.42;
        body += textPath(text, taglineSize, centre ? width / 2 : x, baselineY + logoSize * 0.95, theme.muted, {
            anchor: centre ? 'middle' : 'start',
        }).svg;
        body += textPath(site.domain, taglineSize * 0.85, centre ? width / 2 : x, baselineY + logoSize * 1.75, theme.accent, {
            anchor: centre ? 'middle' : 'start',
        }).svg;
    } else if (!square) {
        body += textPath(site.domain, logoSize * 0.4, centre ? width / 2 : x, baselineY + logoSize * 0.95, theme.accent, {
            anchor: centre ? 'middle' : 'start',
        }).svg;
    }

    return svgDocument(width, height, body);
}

const lines = taglines();

for (const image of social) {
    if (image.locales) {
        for (const [locale, text] of Object.entries(lines)) {
            const svg = socialSvg(image, text);
            writeSvg(out.brand, `${image.file}-${locale}.svg`, svg);
            writePng(out.brand, `${image.file}-${locale}.png`, svg, image.width);
        }

        continue;
    }

    const svg = socialSvg(image, lines.en);
    writeSvg(out.brand, `${image.file}.svg`, svg);
    writePng(out.brand, `${image.file}.png`, svg, image.width);
}

/* ------------------------------------------------------------------ 4. email, invoice and admin */

// Email header: a PNG at twice the display size, on a transparent background so it sits on any header colour.
const emailLogo = readFileSync(join(out.brand, 'logo-horizontal.svg'), 'utf8');
writePng(out.brand, 'email-logo.png', emailLogo, 440);
writePng(out.brand, 'email-logo-dark.png', readFileSync(join(out.brand, 'logo-horizontal-dark.svg'), 'utf8'), 440);

// Invoice (P35): vector for the PDF, a high-resolution PNG as a fallback, and a one-colour version for printing.
for (const [source, target] of [
    ['logo-horizontal.svg', 'invoice-logo.svg'],
    ['logo-horizontal-black.svg', 'invoice-logo-mono.svg'],
]) {
    writeSvg(out.resources, target, readFileSync(join(out.brand, source), 'utf8'));
}
writePng(out.resources, 'invoice-logo.png', emailLogo, 900);

// Fonts for the invoice PDF (P35): dompdf reads TTF, the site ships woff2, so they are converted here once.
mkdirSync(join(out.resources, 'fonts'), { recursive: true });

for (const [family, weight] of [
    ['hanken-grotesk', 400],
    ['hanken-grotesk', 600],
    ['familjen-grotesk', 700],
]) {
    const assets = join(web, 'public', 'build', 'assets');
    const file = readdirSync(assets)
        .filter((name) => name.startsWith(`${family}-${weight}-normal`) && name.endsWith('.woff2'))
        .sort()[0];

    if (!file) {
        continue;
    }

    const ttf = await decompress(readFileSync(join(assets, file)));
    writeFileSync(join(out.resources, 'fonts', `${family}-${weight}.ttf`), Buffer.from(ttf));
    written.push(`fonts/${family}-${weight}.ttf`);
}

writeFileSync(join(out.resources, 'made-for.json'), `${JSON.stringify(shop, null, 4)}\n`);

/* ------------------------------------------------------------------ 5. contact sheet for approval */

const sheet = (theme) => `
    <section class="sheet ${theme}">
      <h2>${theme === 'light' ? 'On light' : 'On dark'}</h2>
      <div class="row">
        ${['mark', 'logo-horizontal', 'logo-stacked']
            .map((name) => `<figure><img src="../../web/public/brand/${name}${theme === 'dark' ? '-dark' : ''}.svg" alt="${name}"><figcaption>${name}${theme === 'dark' ? '-dark' : ''}.svg</figcaption></figure>`)
            .join('')}
      </div>
      <div class="row">
        ${['icon-192.png', 'icon-512.png', 'icon-maskable-512.png', 'icon-96.png']
            .map((name) => `<figure><img class="icon" src="../../web/public/brand/${name}" alt="${name}"><figcaption>${name}</figcaption></figure>`)
            .join('')}
        <figure><img class="icon" src="../../web/public/apple-touch-icon.png" alt="apple touch icon"><figcaption>apple-touch-icon.png</figcaption></figure>
        <figure><img class="icon" src="../../web/public/favicon.svg" alt="favicon"><figcaption>favicon.svg</figcaption></figure>
      </div>
      <div class="row wide">
        ${[...Object.keys(lines).map((locale) => `og-${locale}.png`), 'facebook-cover.png', 'x-header.png', 'linkedin-cover.png', 'profile.png']
            .map((name) => `<figure><img src="../../web/public/brand/${name}" alt="${name}"><figcaption>${name}</figcaption></figure>`)
            .join('')}
      </div>
    </section>`;

const sheetDocument = `<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>${site.name} brand assets</title>
<style>
  body{margin:0;font:16px/1.5 system-ui,sans-serif;background:${colors.light.ground};color:${colors.light.ink}}
  h1{padding:24px 32px 0;font-size:22px}
  p.note{padding:0 32px;color:${colors.light.muted}}
  .sheet{padding:24px 32px 32px}
  .sheet.dark{background:${colors.dark.ground};color:${colors.dark.ink}}
  .row{display:flex;flex-wrap:wrap;gap:24px;align-items:flex-end;margin:16px 0}
  .row.wide figure img{max-width:420px;border:1px solid ${colors.light.line}}
  figure{margin:0;text-align:center}
  figure img{max-height:120px}
  figure img.icon{max-height:72px}
  figcaption{margin-top:8px;font-size:12px;opacity:.7}
</style>
</head>
<body>
<h1>${site.name} brand assets</h1>
<p class="note">Generated by <code>npm run brand</code> on ${new Date().toISOString().slice(0, 10)}. Open this file from the repository so the images resolve.</p>
${sheet('light')}
${sheet('dark')}
</body>
</html>
`;

// A release on server has no docs folder beside it.
if (existsSync(out.docs)) {
    writeFileSync(join(out.docs, 'contact-sheet.html'), sheetDocument);
    written.push('contact-sheet.html');
}

console.log(`Brand assets written (${written.length} files):`);
console.log(written.map((name) => `  ${name}`).join('\n'));
