/**
 * MW Agency - apercu (Lovable, dev local) : affiche les contenus WordPress
 * actuels, lus dans le NAVIGATEUR par l'API REST publique (pages publiees et
 * non protegees), avec la meme fusion que la production.
 * Regle unique, sans reglage par client : si la passerelle PHP n'a pas
 * injecte window.__MW_CONTENT__ (= on n'est pas sur le site en ligne),
 * on lit WordPress apres l'hydratation puis on reaffiche.
 * Sur le site en ligne, la passerelle injecte toujours les contenus : rien
 * n'est lu ici. Lecture seule : rien n'est jamais ecrit.
 */
import { useEffect, useState } from "react";
import cms from "../../mw-cms/mw-cms.json";
import * as site from "@/content/site";
import { isTree, merge } from "@/lib/mw-content";

type Tree = Record<string, unknown>;
const pages = (): Record<string, Tree> =>
  Object.fromEntries(
    Object.keys(cms.pages)
      .filter((n) => isTree((site as Record<string, unknown>)[n]))
      .map((n) => [n, (site as Record<string, unknown>)[n] as Tree]),
  );

/** Champs ACF -> structure du site (listes item_N, images ACF). */
function fromAcf(ref: unknown, acf: unknown): unknown {
  if (isTree(ref) && "url" in ref) {
    if (!isTree(acf) || typeof acf["url"] !== "string") return undefined;
    return { url: acf["url"], alt: acf["alt"] || acf["title"] || "", width: acf["width"], height: acf["height"] };
  }
  if (Array.isArray(ref)) {
    if (!isTree(acf) && !Array.isArray(acf)) return undefined;
    const a = acf as Record<string, unknown>;
    return ref.map((v, i) => fromAcf(v, a[`item_${i + 1}`] ?? a[i]));
  }
  if (isTree(ref)) {
    if (!isTree(acf)) return undefined;
    return Object.fromEntries(Object.keys(ref).map((k) => [k, fromAcf(ref[k], acf[k])]));
  }
  return acf;
}

/** Lit WordPress et met a jour les contenus du site. true si quelque chose a ete applique. */
async function loadMwPreview(): Promise<boolean> {
  try {
    const bySlug = Object.fromEntries(Object.entries(cms.pages).map(([n, p]) => [p.slug, n]));
    const url =
      `${cms.wordpress}/wp-json/wp/v2/pages?slug=${Object.keys(bySlug).join(",")}` +
      "&per_page=100&_fields=slug,status,content.protected,acf&acf_format=standard";
    const res = await fetch(url, { credentials: "omit", signal: AbortSignal.timeout(4000) });
    if (!res.ok) return false;
    const list: unknown = await res.json();
    if (!Array.isArray(list)) return false;
    const current = pages();
    let applied = false;
    for (const p of list) {
      if (!isTree(p) || p["status"] !== "publish" || !isTree(p["content"]) || p["content"]["protected"] !== false) continue;
      const name = bySlug[String(p["slug"])];
      if (!name || !current[name]) continue;
      merge(current[name], fromAcf(current[name], p["acf"]));
      applied = true;
    }
    return applied;
  } catch {
    return false; // WordPress injoignable : contenus du code
  }
}

/**
 * Version des contenus : change une fois WordPress lu, pour reafficher le site.
 * A utiliser comme `key` autour du contenu de la route racine.
 */
export function useMwPreview(): number {
  const [version, setVersion] = useState(0);
  useEffect(() => {
    if ((globalThis as { __MW_CONTENT__?: unknown }).__MW_CONTENT__) return; // site en ligne
    let alive = true;
    void loadMwPreview().then((ok) => {
      if (ok && alive) setVersion((v) => v + 1);
    });
    return () => {
      alive = false;
    };
  }, []);
  return version;
}
