# MW CMS kit

Rend un site MW Lovable existant (deja livrable en DIST) administrable avec WordPress,
dans le meme emplacement Infomaniak : `<site>/front` (site, moteur deploy@v2) + `<site>/cms` (WordPress).
WordPress = source des contenus ; Lovable = design et fonctionnalites. Un redeploiement n'ecrase jamais les contenus du client.

## Activation (< 30 min)
1. **Lovable** : demander « Utilise le skill mw-activer-cms ». Relire la liste des champs.
2. **Infomaniak** : installer WordPress (installateur du Manager) dans le dossier `cms` du site ;
   `SFTP_REMOTE_PATH` du depot = `<site>/front/` (compte FTP+SSH).
3. **GitHub** : Actions > MW CMS > Run workflow : `installer` (attendre la fin du deploiement), puis `activer`.
4. Donner au client un compte WordPress **Editeur**.

## Contenu
| Element | Fichier |
|---|---|
| Passerelle PHP (HTML complet, SEO, cache 2 s, dernier contenu valide conserve, brouillons et pages protegees jamais exposes) | `front/public/index.php` |
| Build : pages prerendues, gabarits, champs ACF (`_mw/acf.json`) | `front/mw-cms/build/mw-build.mjs` |
| Apercu Lovable = contenus WordPress actuels (API REST publique, navigateur) | `front/src/lib/mw-preview.tsx` |
| Champs ACF sans import, pages, remplissage initial (champs jamais initialises seulement), droits Editeur, WebP, headless, durcissement | `wordpress/mw-kit.php` (mu-plugin) |
| Installation et activation (SSH + WP-CLI officiel verifie, perimetre controle) | `.github/workflows/mw-cms.yml` |
| Skill Lovable, workflow d'appel | `lovable/`, `modeles/` |

Mode DIST : rien de tout cela n'est utilise. Version : tag `v1`.
