# MW CMS kit

Rend un site MW Lovable existant (deja livrable en DIST) administrable avec WordPress,
dans le meme emplacement Infomaniak : `<site>/front` (site, moteur deploy@v2) + `<site>/cms` (WordPress).
WordPress = source des contenus ; Lovable = design et fonctionnalites. Un redeploiement n'ecrase jamais les contenus du client.

## Activation (< 30 min)
Procédure pas à pas, avec la distinction entre manipulations humaines et automatiques : **[PROCEDURE.md](PROCEDURE.md)**.

## Fonctions
| Besoin | Solution |
|---|---|
| Textes et images des pages | champs ACF gratuits, crees seuls depuis la structure du site (cles stables derivees du chemin du champ : un redeploiement ne perd rien) |
| SEO (titre, description) des pages et articles | Yoast SEO gratuit, un seul endroit ; valeurs initiales reprises du site Lovable |
| Blog | articles WordPress natifs (Gutenberg), liste `/blog/`, article `/blog/<slug>/`, ajoutes au sitemap |
| Langues | une page WordPress par langue et par page (aucune extension multilingue) |
| Images | tailles WordPress en WebP, `srcset` automatique (mobile = petite image) |
| Droits | client = Editeur (contenus, articles, medias ; ni creation ni suppression des pages du site) ; administrateurs MW : tous les droits |
| Contenus du client | jamais ecrases : seul un champ jamais initialise recoit la valeur du site Lovable ; un texte vide volontairement reste vide |

## Contenu
| Element | Fichier |
|---|---|
| Passerelle PHP (HTML complet, SEO, cache vide a chaque modification WordPress, dernier contenu valide conserve, brouillons et pages protegees jamais exposes) | `front/public/index.php` |
| Build : pages prerendues, gabarits, champs ACF (`_mw/acf.json`) | `front/mw-cms/build/mw-build.mjs` |
| Apercu Lovable = contenus WordPress actuels (API REST publique, navigateur) | `front/src/lib/mw-preview.tsx` |
| Champs ACF sans import, pages, remplissage initial (champs jamais initialises seulement), droits Editeur, WebP, headless, durcissement | `wordpress/mw-kit.php` (mu-plugin) |
| Installation et activation (SSH + WP-CLI officiel verifie, perimetre controle) | `.github/workflows/mw-cms.yml` |
| Skill Lovable, workflow d'appel | `lovable/`, `modeles/` |

Mode DIST : rien de tout cela n'est utilise. Version : tag `v1`.
