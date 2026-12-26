// What the shop is called, its domain and country (P75): the same facts, from the same file, as config/northname.php.
import { existsSync, readFileSync } from 'node:fs';

const file = process.env.NORTHNAME_HOSTS_FILE || '/etc/northname/hosts.conf';
const written = existsSync(file) ? readFileSync(file, 'utf8') : '';
const value = (key, otherwise) => written.match(new RegExp(`^${key}='?([^'\\r\\n]*)'?$`, 'm'))?.[1] || otherwise;

export const shop = {
    name: value('SHOP_NAME', 'Northname'),
    domain: value('SHOP_DOMAIN', 'localhost').toLowerCase(),
    country: value('SHOP_COUNTRY', 'FI').toUpperCase(),
};
