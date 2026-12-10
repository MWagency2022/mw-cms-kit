/**
 * MW Agency - contenus modifiables depuis WordPress (passerelle PHP).
 *
 * - Navigateur : la passerelle PHP injecte `window.__MW_CONTENT__` (toutes les
 *   pages) dans le HTML ; il est fusionne ici AVANT le premier rendu React,
 *   donc l'hydratation et la navigation n'affichent jamais l'ancien contenu.
 * - Build "gabarit" (VITE_MW_TEMPLATE=1, cote serveur uniquement) : chaque
 *   texte modifiable devient un jeton `@@mw:chemin@@` que la passerelle
 *   remplace par la valeur WordPress, echappee.
 *
 * Ne change ni la structure ni le design : seules les valeurs sont remplacees.
 * Les champs structurels (routes, canonical) ne sont jamais modifiables.
 * Blog : `posts` (liste des articles) et `post` (article, `html` = contenu Gutenberg).
 */

type Tree = Record<string, unknown>;

const NON_EDITABLE = new Set(["canonical", "ctaTo", "linkTo", "to"]);
// canonical : jamais modifiable dans WordPress (la passerelle impose la valeur du site),
// mais transmis au navigateur (adresse reelle d'un article du blog).
const NOT_MERGED = new Set(["ctaTo", "linkTo", "to"]);
// champ vide dans WordPress : respecte, sauf pour les adresses (meme regle que la passerelle)
const KEEP_IF_EMPTY = new Set(["url", "href", "buttonHref", "html"]);

export function isTree(v: unknown): v is Tree {
  return typeof v === "object" && v !== null && !Array.isArray(v);
}

/** Remplace chaque valeur modifiable par son jeton (build gabarit). */
function tokenize(node: Tree | unknown[], path: string): void {
  const keys = Array.isArray(node) ? node.map((_, i) => i) : Object.keys(node);
  for (const k of keys) {
    const p = path ? `${path}.${k}` : String(k);
    const v = (node as Record<string | number, unknown>)[k];
    if (typeof k === "string" && NON_EDITABLE.has(k)) continue;
    if (typeof v === "string" || typeof v === "number") {
      (node as Record<string | number, unknown>)[k] = `@@mw:${p}@@`;
    } else if (Array.isArray(v) || isTree(v)) {
      tokenize(v, p);
    }
  }
}

/** Fusionne les valeurs injectees : meme type, memes cles, listes de taille fixe. */
export function merge(target: Tree | unknown[], source: unknown): void {
  if (Array.isArray(target)) {
    if (!Array.isArray(source)) return;
    target.forEach((v, i) => {
      const s = source[i];
      if (Array.isArray(v) || isTree(v)) merge(v, s);
      else if (typeof s === typeof v) target[i] = typeof s === "string" ? s.trim() : s;
    });
    return;
  }
  if (!isTree(source)) return;
  for (const k of Object.keys(target)) {
    if (NOT_MERGED.has(k)) continue;
    const v = target[k];
    const s = source[k];
    // articles du blog : liste de longueur variable (WordPress)
    if (k === "posts" && Array.isArray(v) && Array.isArray(s)) {
      target[k] = s;
      continue;
    }
    if (Array.isArray(v) || isTree(v)) merge(v, s);
    else if (typeof s === typeof v && !(s === "" && KEEP_IF_EMPTY.has(k))) target[k] = typeof s === "string" ? s.trim() : s;
  }
}

export function applyMwContent(pages: Record<string, Tree>): void {
  // Chaque page devient independante (un objet partage, comme la bande CTA,
  // ne doit pas recevoir la valeur d'une autre page).
  for (const page of Object.values(pages)) Object.assign(page, structuredClone(page));

  if (import.meta.env.SSR) {
    if (import.meta.env["VITE_MW_TEMPLATE"] === "1") {
      for (const [name, page] of Object.entries(pages)) tokenize(page, name);
    }
    return;
  }
  const injected = (globalThis as { __MW_CONTENT__?: unknown }).__MW_CONTENT__;
  if (!isTree(injected)) return;
  for (const [name, page] of Object.entries(pages)) merge(page, injected[name]);
}
