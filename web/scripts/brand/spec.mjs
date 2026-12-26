// The shop's brand assets (P46): the design that already exists, written down once. The name, domain and country come
// from infra/hosts.conf (P75), so another shop gets the same design with its own name.
//
// Everything below comes from the storefront: the mark from layouts/storefront.blade.php, the colours and fonts from
// resources/css/storefront.css. Change a value here, re-run `npm run brand`, and every file is rebuilt.

import { shop } from './shop.mjs';

export const mark = {
    // The north arrow, as drawn in the storefront header.
    path: 'M7 0 L14 18 L7 13 L0 18 Z',
    width: 14,
    height: 18,
};

export const colors = {
    light: {
        ground: '#EDF1EF',
        surface: '#F9FBFA',
        ink: '#102029',
        muted: '#56676C',
        line: '#CAD4D2',
        accent: '#1F5E8C',
    },
    dark: {
        ground: '#0C151A',
        surface: '#121E24',
        ink: '#E2EBEA',
        muted: '#8FA1A4',
        line: '#23343B',
        accent: '#86BAE0',
    },
};

export const wordmark = {
    // In small letters, as the header sets it (text-transform in .mark).
    text: shop.name.toLowerCase(),
    // Familjen Grotesk 700, letter-spacing -0.02em, as in .mark
    family: 'familjen-grotesk',
    weight: 700,
    tracking: -0.02,
    // The mark's height and the gap beside it, relative to the font size (21px font, 18px mark, 6px gap).
    markRatio: 18 / 21,
    gapRatio: 6 / 21,
};

export const site = {
    name: shop.name,
    domain: shop.domain,
    // Filled in from lang/{fi,sv}.json at build time; English is the key itself. The same choice as Brand::tagline().
    taglineKey: shop.country === 'FI' ? 'Domain names for Finland, Åland and the world' : 'Domain names, DNS and renewals in one place',
};

/**
 * Social images. Everything is drawn inside `safe`, which is what a platform never crops.
 */
export const social = [
    { file: 'og', width: 1200, height: 630, safe: 0.88, tagline: true, locales: true },
    { file: 'facebook-cover', width: 851, height: 315, safe: 0.62, tagline: true },
    { file: 'x-header', width: 1500, height: 500, safe: 0.6, tagline: true },
    { file: 'linkedin-cover', width: 1128, height: 191, safe: 0.9, tagline: false },
    { file: 'profile', width: 400, height: 400, safe: 0.7, tagline: false, square: true },
];
