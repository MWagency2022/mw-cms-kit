#!/usr/bin/env node
/**
 * MW CMS kit (MW Agency) - build du site + gabarits de la passerelle PHP WordPress.
 *
 * 1. build normal (prerendu)      -> pages HTML completes = secours statique
 * 2. build "gabarit" (VITE_MW_TEMPLATE=1) -> memes pages, textes remplaces
 *    par des jetons @@mw:chemin@@ (JS/CSS strictement identiques, verifie)
 * 3. dist/client = build normal + _mw/ (gabarits, contenu de reference,
 *    reglages de la passerelle)
 * 4. _mw/acf.json : groupes de champs ACF, lus directement par l'extension
 *    WordPress du kit (mw-kit.php) : aucun import ni JSON a manipuler.
 *
 * Reglages du projet : mw-cms/mw-cms.json (WordPress, cache, pages, libelles).
 * dist/client est le dossier publie par le moteur deploy@v2 (detection auto).
 * Aucun secret, aucun acces reseau.
 */
import { execFileSync } from "node:child_process";
import { createHash } from "node:crypto";
import fs from "node:fs";
import path from "node:path";

const ROOT = path.resolve(import.meta.dirname, "../..");
const OUT = path.join(ROOT, ".output/public");
const FINAL = path.join(ROOT, "dist/client");
const WORK = path.join(ROOT, ".mw-build-tmp");

const CFG = JSON.parse(fs.readFileSync(path.join(ROOT, "mw-cms/mw-cms.json"), "utf8"));
// page logique -> fichier HTML prerendu
const htmlFile = (p) => (p === "/" ? "index.html" : `${p.replace(/^\/|\/$/g, "")}/index.html`);
const PAGES = Object.fromEntries(Object.entries(CFG.pages).map(([name, p]) => [name, htmlFile(p.path)]));
// Blog (facultatif) : "blog": { "page": "<page liste>", "post": "<chemin de l'article exemple>" }
const BLOG = CFG.blog && CFG.pages[CFG.blog.page] ? { page: CFG.blog.page, path: CFG.pages[CFG.blog.page].path, post: CFG.blog.post } : null;
if (CFG.blog && !BLOG) fail("mw-cms.json : blog.page doit designer une page de \"pages\"");
if (BLOG) PAGES.post = htmlFile(CFG.blog.post);

function fail(msg) {
  console.error(`\nERREUR build MW : ${msg}`);
  process.exit(1);
}

function viteBuild(template) {
  const env = { ...process.env };
  if (template) env.VITE_MW_TEMPLATE = "1";
  else delete env.VITE_MW_TEMPLATE;
  console.log(`\n=== Build ${template ? "gabarit (jetons)" : "normal (prerendu)"} ===`);
  fs.rmSync(path.join(ROOT, ".output"), { recursive: true, force: true });
  execFileSync(process.execPath, [path.join(ROOT, "node_modules/vite/bin/vite.js"), "build"], {
    cwd: ROOT,
    env,
    stdio: "inherit",
  });
  if (!fs.existsSync(path.join(OUT, "index.html"))) fail("le prerendu n'a pas produit index.html");
}

function hashTree(dir) {
  const h = {};
  for (const f of fs.readdirSync(dir, { recursive: true })) {
    const p = path.join(dir, f);
    if (fs.statSync(p).isFile()) h[f] = createHash("sha256").update(fs.readFileSync(p)).digest("hex");
  }
  return h;
}

const unescape = (s) =>
  s
    .replace(/&lt;/g, "<")
    .replace(/&gt;/g, ">")
    .replace(/&quot;/g, '"')
    .replace(/&#x27;/g, "'")
    .replace(/&#39;/g, "'")
    .replace(/&amp;/g, "&");

/** Retrouve la valeur de chaque jeton en alignant gabarit et page normale. */
function extractValues(tpl, html, file) {
  const parts = tpl.split(/@@mw:([A-Za-z0-9_.]+)@@/);
  const values = {};
  if (!html.startsWith(parts[0])) fail(`${file} : debut du gabarit different de la page`);
  let pos = parts[0].length;
  for (let i = 1; i < parts.length; i += 2) {
    const token = parts[i];
    const literal = parts[i + 1];
    const last = i + 2 >= parts.length;
    // Apres le dernier jeton, seuls les scripts d'hydratation (horodatage)
    // different entre les deux builds : on aligne sur la partie stable.
    const cut = last ? literal.indexOf("<script") : -1;
    const stable = cut >= 0 ? literal.slice(0, cut) : literal;
    if (!stable) fail(`${file} : deux jetons adjacents (${token})`);
    const end = html.indexOf(stable, pos);
    if (end < 0) fail(`${file} : texte introuvable apres ${token}`);
    const value = unescape(html.slice(pos, end));
    if (token in values && values[token] !== value) fail(`${file} : valeurs differentes pour ${token}`);
    values[token] = value;
    pos = end + stable.length;
  }
  return values;
}

function setPath(obj, dotted, value) {
  const keys = dotted.split(".");
  let node = obj;
  keys.forEach((k, i) => {
    const key = /^\d+$/.test(k) ? Number(k) : k;
    if (i === keys.length - 1) {
      node[key] = /^(width|height)$/.test(k) && /^\d+$/.test(value) ? Number(value) : value;
      return;
    }
    const nextIsIndex = /^\d+$/.test(keys[i + 1]);
    node[key] ??= nextIsIndex ? [] : {};
    node = node[key];
  });
}

// ---------------------------------------------------------------- build
viteBuild(true);
fs.rmSync(WORK, { recursive: true, force: true });
fs.renameSync(OUT, WORK);
const tplAssets = hashTree(path.join(WORK, "assets"));

viteBuild(false);
const assets = hashTree(path.join(OUT, "assets"));
if (JSON.stringify(assets) !== JSON.stringify(tplAssets))
  fail("le JS/CSS du build gabarit differe du build normal (les gabarits seraient incoherents)");

const content = {};
const mwDir = path.join(OUT, "_mw");
fs.mkdirSync(mwDir);
for (const [page, file] of Object.entries(PAGES)) {
  const tpl = fs.readFileSync(path.join(WORK, file), "utf8");
  const html = fs.readFileSync(path.join(OUT, file), "utf8");
  const tokens = new Set(tpl.match(/@@mw:[A-Za-z0-9_.]+@@/g) ?? []);
  if (tokens.size === 0) fail(`${file} : aucun jeton (applyMwContent absent de site.ts ?)`);
  const values = extractValues(tpl, html, file);
  // ordre d'affichage : celui de la page (corps), puis ce qui n'est que dans <head> (SEO)
  const body = tpl.indexOf("<body");
  const rank = (t) => { const i = tpl.indexOf(`@@mw:${t}@@`, body); return i < 0 ? Infinity : i; };
  for (const token of Object.keys(values).sort((a, b) => rank(a) - rank(b))) setPath(content, token, values[token]);
  fs.writeFileSync(path.join(mwDir, `${page}.tpl`), tpl);
  console.log(`  gabarit ${page} : ${tokens.size} champ(s) modifiable(s)`);
}
// Page 404 servie pour toute adresse inconnue : HTML + CSS sans JavaScript
// (hydrater /404/ sur une autre adresse provoquerait une erreur React).
const notFound = fs
  .readFileSync(path.join(OUT, "404/index.html"), "utf8")
  .replace(/<script\b[^>]*>[\s\S]*?<\/script>/g, "")
  .replace(/<link rel="modulepreload"[^>]*>/g, "");
if (/<script/i.test(notFound)) fail("404 : script residuel");
fs.writeFileSync(path.join(mwDir, "404.tpl"), notFound);
fs.writeFileSync(path.join(mwDir, "content.json"), JSON.stringify(content, null, 1) + "\n");
fs.writeFileSync(path.join(mwDir, ".htaccess"), "Require all denied\n");
fs.writeFileSync(
  path.join(mwDir, "config.json"),
  JSON.stringify({
    wordpress: CFG.wordpress,
    cache_seconds: CFG.cache_seconds ?? 2,
    pages: Object.fromEntries(Object.entries(CFG.pages).map(([n, p]) => [n, { path: p.path, slug: p.slug, label: p.label ?? n }])),
    ...(BLOG ? { blog: BLOG } : {}),
  }, null, 1) + "\n",
);
writeAcf(content, mwDir);
fs.rmSync(path.join(OUT, "_headers"), { force: true }); // fichier Cloudflare, inutile ici
fs.rmSync(WORK, { recursive: true, force: true });

// Pages statiques X/index.html -> X.html : aucun dossier homonyme d'une page,
// sinon Apache redirige /x vers /front/x/ avant la passerelle.
for (const f of fs.readdirSync(OUT, { recursive: true })) {
  const rel = String(f).replace(/\\/g, "/");
  if (!rel.endsWith("/index.html") || rel.startsWith("_mw/")) continue;
  const dir = path.join(OUT, path.dirname(rel));
  fs.renameSync(path.join(OUT, rel), `${dir}.html`);
  if (fs.readdirSync(dir).length === 0) fs.rmdirSync(dir);
}
fs.rmSync(FINAL, { recursive: true, force: true });
fs.mkdirSync(path.dirname(FINAL), { recursive: true });
fs.renameSync(OUT, FINAL);
for (const f of ["index.php", ".htaccess"])
  if (!fs.existsSync(path.join(FINAL, f))) fail(`${f} absent du build (public/${f})`);
console.log(`\nBuild MW pret : ${path.relative(ROOT, FINAL)}/ (pages statiques + passerelle PHP + gabarits)`);


// ---------------------------------------------------------------- ACF
/**
 * Un groupe de champs par page, meme structure que le site :
 * groupe = objet, liste de N elements = groupe item_1..item_N, image = champ image.
 * Les cles sont stables (derivees du chemin) : reimporter met a jour sans rien perdre.
 */
function writeAcf(content, mwDir) {
  const key = (p) => `field_mw_${createHash("md5").update(p).digest("hex").slice(0, 13)}`;
  const label = (p, k) => {
    const parts = p.replace(/\.\d+/g, "").split(".");
    for (let i = 0; i < parts.length; i++) {
      const l = CFG.labels?.[parts.slice(i).join(".")];
      if (l) return l;
    }
    return k;
  };
  const isImage = (v) => v && typeof v === "object" && !Array.isArray(v) && "url" in v;
  const field = (name, value, p, lbl, forceLong = false) => {
    // textes : peuvent etre vides (respecte sur le site) ; images et liens : obligatoires
    const required = isImage(value) || name === "href" || name === "buttonHref" ? 1 : 0;
    const base = { key: key(p), label: lbl ?? label(p, name), name, required };
    if (isImage(value))
      return { ...base, type: "image", return_format: "array", preview_size: "medium", library: "all", mime_types: "jpg,jpeg,png,webp" };
    if (Array.isArray(value)) {
      const item = label(p, name);
      return {
        ...base, label: "", type: "group", layout: "block",
        sub_fields: value.map((v, i) => field(`item_${i + 1}`, v, `${p}.${i}`, `${item} ${i + 1}`, value.some((x) => typeof x === "string" && x.length > 70))),
      };
    }
    if (value && typeof value === "object")
      return { ...base, type: "group", layout: "block", sub_fields: Object.entries(value).map(([k, v]) => field(k, v, `${p}.${k}`)) };
    const long = forceLong || String(value).length > 70;
    return long ? { ...base, type: "textarea", rows: 3, new_lines: "" } : { ...base, type: "text" };
  };
  const groups = Object.entries(CFG.pages).map(([name, page], i) => {
    // seo : gere par Yoast ; posts : articles du blog (WordPress natif)
    const editable = Object.entries(content[name] ?? {}).filter(([k]) => k !== "seo" && k !== "posts");
    const fields = editable.flatMap(([k, v]) => [
      { key: `field_mwtab_${createHash("md5").update(`${name}.${k}`).digest("hex").slice(0, 12)}`, label: label(k, k), name: "", type: "tab", placement: "top" },
      { ...field(k, v, `${name}.${k}`), label: "" },
    ]);
    return {
      key: `group_mw_${name}`,
      title: `Contenus de la page ${page.label ?? name}`,
      fields,
      // page WordPress designee par son slug : l'extension mw-kit.php resout l'ID
      mw_page: name,
      mw_page_slug: page.slug,
      location: [],
      menu_order: i,
      position: "acf_after_title",
      style: "default",
      label_placement: "top",
      instruction_placement: "label",
      hide_on_screen: ["the_content", "excerpt", "discussion", "comments", "featured_image"],
      active: true,
      show_in_rest: 1,
      description: "MW CMS kit : genere a chaque build, ne pas modifier dans WordPress.",
    };
  });
  fs.writeFileSync(path.join(mwDir, "acf.json"), JSON.stringify(groups) + "\n");
  console.log(`  ACF : ${groups.length} groupe(s) de champs -> _mw/acf.json`);
}
