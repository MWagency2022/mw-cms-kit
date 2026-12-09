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
    return Object.fromEntries(Object.keys(ref).map((k) => [k, k === "posts" ? undefined : fromAcf(ref[k], acf[k])]));
  }
  return acf;
}

const getJson = async (url: string): Promise<unknown> => {
  const res = await fetch(url, { credentials: "omit", signal: AbortSignal.timeout(4000) });
  return res.ok ? res.json() : null;
};
const isPublic = (p: unknown): p is Tree =>
  isTree(p) && p["status"] === "publish" && isTree(p["content"]) && p["content"]["protected"] === false;

/** Article WordPress -> element du site (meme forme que la passerelle). */
function postSource(p: Tree, blogPath: string): Tree {
  const mw = isTree(p["mw"]) ? p["mw"] : {};
  const seo = isTree(p["mw_seo"]) ? p["mw_seo"] : {};
  const img = isTree(mw["image"]) && mw["image"]["url"] ? mw["image"] : undefined;
  return {
    title: mw["title"], date: mw["date"], excerpt: mw["excerpt"],
    href: `${blogPath}${String(p["slug"])}/`, image: img,
    html: isTree(p["content"]) ? p["content"]["rendered"] : undefined,
    seo: { title: seo["title"] || mw["title"], description: seo["description"] || mw["excerpt"] },
  };
}

/** Blog : liste des articles publies et article de l'adresse courante. */
async function loadBlog(current: Record<string, Tree>): Promise<boolean> {
  const blog = (cms as { blog?: { page: string } }).blog;
  const page = blog && current[blog.page];
  const blogPath = blog && (cms.pages as Record<string, { path: string }>)[blog.page]?.path;
  if (!blog || !page || !blogPath || !Array.isArray(page["posts"]) || !isTree(page["posts"][0])) return false;
  const ref = page["posts"][0] as Tree;
  const list = await getJson(`${cms.wordpress}/wp-json/wp/v2/posts?per_page=24&_fields=slug,status,content.protected,mw`);
  if (!Array.isArray(list)) return false;
  page["posts"] = list.filter(isPublic).map((p) => {
    const item = structuredClone(ref);
    merge(item, fromAcf(ref, postSource(p, blogPath)));
    return item;
  });
  const slug = new RegExp(`^${blogPath}([a-z0-9-]+)/?$`).exec(location.pathname)?.[1];
  const post = (site as Record<string, unknown>)["post"];
  if (slug && isTree(post)) {
    const found = await getJson(`${cms.wordpress}/wp-json/wp/v2/posts?slug=${slug}&_fields=slug,status,content,mw,mw_seo`);
    if (Array.isArray(found) && isPublic(found[0])) merge(post, fromAcf(post, postSource(found[0], blogPath)));
  }
  return true;
}

/** Lit WordPress et met a jour les contenus du site. true si quelque chose a ete applique. */
async function loadMwPreview(): Promise<boolean> {
  try {
    const bySlug = Object.fromEntries(Object.entries(cms.pages).map(([n, p]) => [p.slug, n]));
    const url =
      `${cms.wordpress}/wp-json/wp/v2/pages?slug=${Object.keys(bySlug).join(",")}` +
      "&per_page=100&_fields=slug,status,content.protected,acf,mw_seo&acf_format=standard";
    const list = await getJson(url);
    if (!Array.isArray(list)) return false;
    const current = pages();
    let applied = false;
    for (const p of list) {
      if (!isTree(p) || p["status"] !== "publish" || !isTree(p["content"]) || p["content"]["protected"] !== false) continue;
      const name = bySlug[String(p["slug"])];
      if (!name || !current[name]) continue;
      const acf = { ...(isTree(p["acf"]) ? p["acf"] : {}), seo: p["mw_seo"] }; // SEO = Yoast
      merge(current[name], fromAcf(current[name], acf));
      applied = true;
    }
    return (await loadBlog(current)) || applied;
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
