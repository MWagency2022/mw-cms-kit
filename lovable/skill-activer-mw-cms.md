---
name: mw-activer-cms
description: Activer MW CMS - rendre les textes et images d'un site MW Lovable existant modifiables depuis WordPress (kit MWagency2022/mw-cms-kit), sans changer design, animations, fonctionnalites, langues ni SEO.
---

# Activer MW CMS

But : preparer le projet pour le kit MW CMS. WordPress deviendra la source des contenus ;
le design, les animations, les fonctionnalites, les langues et le SEO restent strictement identiques.
Le rendu visuel de l'apercu doit etre identique avant/apres. Ne publie pas (ne touche pas `publier.txt`).

## 0. Prerequis
- Projet TanStack Start avec prerendu. Si le projet est une SPA Vite sans prerendu : STOP, signale-le, ne modifie rien.
- `mw-config.json` present (sinon STOP : le site doit d'abord etre branche sur le deploiement MW).

## 1. Contenus centralises : `src/content/site.ts`
Si ce standard est deja respecte, verifie seulement. Sinon, deplace les contenus sans changer leur texte :
- un objet exporte par page publique (nom court en anglais : `home`, `services`, `about`, `contact`...) + `global` (navigation, footer : non modifiables dans WordPress) ;
- chaque page : `seo: { title, description, canonical }` puis ses sections dans l'ordre d'affichage ;
- textes = chaines simples (aucun JSX/HTML dans une valeur) ; listes = tableaux d'elements de meme forme ;
- images = `{ url, alt, width, height }` avec `url` issu d'un import (`import heroImg from "@/assets/hero.jpg"`) ;
- champs structurels non modifiables, garder ces noms : `canonical`, `to`, `linkTo`, `ctaTo` (routes internes) ;
- composants et `head()` des routes lisent UNIQUEMENT ces objets (plus aucun texte de page en dur dans le JSX) ;
- `export const SITE_URL = "<domain de mw-config.json>"` ; canonical et og:image absolus ;
- langues : une page par langue (`home`, `homeEn`...), chacune son objet et sa route (`/en/...`), `lang` et `hreflang` corrects ; pas d'extension multilingue.
- a la fin du fichier, exactement :
```ts
// MW Agency : contenus modifiables depuis WordPress (ne pas retirer).
applyMwContent({ home, services } as unknown as Record<string, Record<string, unknown>>);
```
(liste = tous les objets de pages ; import : `import { applyMwContent } from "@/lib/mw-content";`)

## 2. Fichiers du kit (copier tels quels, ne jamais les modifier)
Telecharge (commande shell du sandbox) et ecris a l'identique :
```sh
curl -fsSL https://raw.githubusercontent.com/MWagency2022/mw-cms-kit/v1/front/src/lib/mw-content.ts -o src/lib/mw-content.ts
curl -fsSL https://raw.githubusercontent.com/MWagency2022/mw-cms-kit/v1/front/src/lib/mw-preview.tsx -o src/lib/mw-preview.tsx
```

## 3. Apercu = contenus WordPress actuels : `src/routes/__root.tsx`
Dans le composant racine : `const mwVersion = useMwPreview();` (import depuis `@/lib/mw-preview`) et entoure
en-tete + contenu (`<Outlet />`) + pied de page de `<Fragment key={mwVersion}>...</Fragment>` (import `Fragment` de "react").
Ne change rien d'autre.

## 4. Page 404 prerendue
`src/components/NotFound.tsx` (composant 404 existant ou sobre, textes dans `global`), route `src/routes/404.tsx`
(meta robots noindex) et `notFoundComponent: NotFoundComponent` dans la route racine.

## 5. Prerendu : `vite.config.ts`
Dans les options TanStack Start : `prerender: { enabled: true, crawlLinks: false, failOnError: true }` et
`pages:` = chaque page publique (chemin avec `/` final, accueil `/`) + `{ path: "/404/" }`.

## 6. `mw-cms/mw-cms.json`
```json
{
  "cache_seconds": 2,
  "pages": {
    "home": { "path": "/", "slug": "accueil", "label": "Accueil" },
    "services": { "path": "/prestations/", "slug": "prestations", "label": "Prestations" }
  },
  "labels": { "hero": "Bandeau principal", "eyebrow": "Surtitre", "title": "Titre", "seo.title": "Titre Google (60 caracteres conseilles)" }
}
```
Une entree par objet de page (cle = nom de l'objet, slug WordPress en minuscules sans accent, unique).
`labels` : libelles francais clairs pour le client, par cle (`hero`) ou chemin (`home.whyUs.items`).

## 6b. Blog (si le site a un blog ou si on le demande)
- Page liste : objet `blog` (textes de la page + `seo`) avec `posts: [{ title, excerpt, date, href, image }]` = UN seul article exemple ;
  entree `"blog": { "path": "/blog/", "slug": "blog", "label": "Blog" }` dans `pages` de `mw-cms.json` et `/blog/` dans `mw-config.json`.
- Chaque article de la liste dans un element `data-mw-repeat` (`<li>` ou `<article>`, sans element de meme balise a l'interieur) ;
  lien vers l'article = `<a href={p.href}>` (pas `Link`).
- Article : objet `post` = `{ seo: { title, description, canonical }, title, date, excerpt, image, html }` + libelles fixes (ex. retour au blog) ;
  route `/blog/$slug` qui affiche `post` (corps : `<div dangerouslySetInnerHTML={{ __html: post.html }} />` avec styles pour h2, h3, p, ul, ol, a, img, figure, blockquote) ;
  `head()` depuis `post.seo`, og:image absolue ; prerendu de `/blog/exemple/` (pas dans `mw-config.json`).
- `mw-cms.json` : `"blog": { "page": "blog", "post": "/blog/exemple/" }` ; `post` inclus dans `applyMwContent({ ..., blog, post })`.

## 7. Workflow : `.github/workflows/mw-cms.yml`
```sh
curl -fsSL https://raw.githubusercontent.com/MWagency2022/mw-cms-kit/v1/modeles/mw-cms.yml -o .github/workflows/mw-cms.yml
```

## 8. Interdits
Ne modifie pas : `package.json` (script build), `public/index.php`, `public/.htaccess`, `mw-cms/build/`
(geres par le kit), `mw-config.json` (sauf `pages` si incoherent), `publier.txt`, `deploy.yml`, `restore.yml`.

## 9. Fin
Verifie que l'apercu est visuellement identique, puis reponds avec : la liste des champs modifiables par page,
et la suite : « GitHub > Actions > MW CMS > Run workflow : installer, puis activer ».
