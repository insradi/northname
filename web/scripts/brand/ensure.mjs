/**
 * Part of every build (P75): the brand files in the repository are Northname's. When this shop is called something
 * else, they are drawn again with its name, so no logo, icon or email header shows somebody else's.
 *
 * A logo of your own: put your files in place of those in public/brand, public/ and resources/brand, under the same
 * names, and write your name, domain and country in resources/brand/made-for.json. They are then left alone.
 */
import { existsSync, readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { shop } from './shop.mjs';

const file = join(dirname(fileURLToPath(import.meta.url)), '..', '..', 'resources', 'brand', 'made-for.json');
const madeFor = existsSync(file) ? JSON.parse(readFileSync(file, 'utf8')) : {};

if (Object.entries(shop).every(([key, value]) => madeFor[key] === value)) {
    console.log(`Brand files: ${shop.name}'s are in place.`);
} else {
    console.log(`Brand files: drawing them for ${shop.name} (${shop.domain}).`);
    await import('./build.mjs');
}
