// Puts the WooCommerce plugin and the PHP library together in dist/jofotara-kit-woocommerce/.
// Zip that folder and upload it in WordPress.
import { cpSync, rmSync } from "node:fs";
import { fileURLToPath } from "node:url";

const root = new URL("../", import.meta.url);
const at = (path) => fileURLToPath(new URL(path, root));
const out = "dist/jofotara-kit-woocommerce";

rmSync(at(out), { recursive: true, force: true });
cpSync(at("wordpress/jofotara-kit-woocommerce"), at(out), { recursive: true });
cpSync(at("php/src"), at(`${out}/lib/src`), { recursive: true });
cpSync(at("php/autoload.php"), at(`${out}/lib/autoload.php`));
cpSync(at("LICENSE"), at(`${out}/LICENSE`));
console.log(`Built ${out}`);
