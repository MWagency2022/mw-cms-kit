# MW CMS : du projet Lovable au site livré sous WordPress

Durée : environ 30 minutes. Aucune ligne de code et aucun fichier à modifier à la main.

**[TOI]** : manipulation humaine. **[AUTO]** : fait automatiquement, il suffit d'attendre.

## Avant de commencer (vérification, 1 min)
- Le site est déjà en ligne avec le déploiement MW (mode DIST) : `mw-config.json` et l'onglet GitHub *Actions > Deploiement* existent.
- Le projet Lovable est un projet TanStack Start (le standard MW actuel). Un ancien projet « React Router / SPA » n'est pas compatible : Lovable le signale à l'étape 1 et ne modifie rien.

## 1. Lovable (5 min)
1. **[TOI]** Dans le projet Lovable, envoyer : `Utilise le skill mw-activer-cms` (ajouter `avec un blog` si le client veut un blog).
2. **[AUTO]** Lovable regroupe les textes et images, ajoute les fichiers du kit et le bouton *MW CMS* dans GitHub. Le design ne change pas.
3. **[TOI]** Vérifier que l'aperçu est identique, puis lire la liste des champs modifiables que Lovable affiche. Ne pas publier depuis Lovable.

## 2. Infomaniak (10 min)
1. **[TOI]** Manager > Hébergement > le site > *WordPress* > Installer :
   - adresse : `https://<domaine>/cms` (dossier `cms` du site) ;
   - langue : français ;
   - administrateur : compte MW Agency (mot de passe dans le gestionnaire de mots de passe).
2. **[TOI]** GitHub > dépôt du site > *Settings > Secrets and variables > Actions* > `SFTP_REMOTE_PATH` > *Update* :
   ajouter `front/` à la fin de la valeur actuelle (exemple : `sites/exemple.ch/` devient `sites/exemple.ch/front/`).

## 3. GitHub (10 min, surtout de l'attente)
1. **[TOI]** *Actions > MW CMS > Run workflow* > choisir `installer` > *Run*.
2. **[AUTO]** Le kit est installé et vérifié, puis le *Deploiement* démarre seul. Attendre que les deux soient verts (environ 5 min). Le site reste en ligne pendant ce temps.
3. **[TOI]** *Actions > MW CMS > Run workflow* > choisir `activer` > *Run*.
4. **[AUTO]** Sauvegarde complète (base de données et fichiers), installation d'ACF et de Yoast SEO, création des pages WordPress, remplissage avec les textes, images et SEO du site Lovable, bascule du site sur WordPress.

## 4. Contrôle et remise au client (5 min)
1. **[TOI]** Ouvrir `https://<domaine>/cms/wp-admin`, modifier un texte, cliquer *Mettre à jour*, recharger le site : la modification est visible tout de suite. Remettre le texte d'origine.
2. **[TOI]** *Actions > MW CMS > Run workflow* > `performance`. Les notes mobiles s'affichent dans le résumé du run.
3. **[TOI]** WordPress > *Utilisateurs > Ajouter* : compte du client avec le rôle **Éditeur**. Le client reçoit son lien par e-mail.
4. **[TOI]** Si le site était encore en `chantier` : livraison MW habituelle (`status` passe à `livre` dans `mw-config.json`, procédure §7).

## Ce que le client peut faire seul (compte Éditeur)
- Modifier les textes, les images et le SEO (Yoast) de chaque page. Les changements sont en ligne immédiatement.
- Écrire, publier ou dépublier des articles de blog (éditeur WordPress normal). Les images sont converties en WebP automatiquement.
- Vider volontairement un texte : il disparaît du site. Les images et les liens restent obligatoires.
- Le client ne peut ni supprimer les pages du site ni toucher au design. Les administrateurs MW gardent tous les droits.

## Après la livraison
| Besoin | Que faire |
|---|---|
| Changement de design ou nouvelle section | **[TOI]** Lovable, puis publication MW habituelle (`publier.txt`). Les textes du client sont conservés. |
| Nouveau texte ou nouvelle page modifiable | **[TOI]** Lovable, puis *MW CMS* : `installer`, puis `activer`. Seuls les nouveaux champs sont remplis. |
| Nouvelle langue | **[TOI]** Lovable : « ajoute la version anglaise de la page X » (une page par langue, hreflang automatique), puis `installer` et `activer`. |
| Mise à jour du kit MW CMS | **[TOI]** `installer`, puis `activer`. Rien n'est écrasé et une sauvegarde est faite avant. |
| Revenir en arrière sur le site | *Actions > Restauration* (moteur MW). Sauvegardes WordPress : `.mw-private/` sur le serveur. |

## Limites connues
- Renommer un libellé dans WordPress ne perd rien. En revanche, déplacer ou renommer un champ dans le code Lovable crée un nouveau champ, rempli avec la valeur Lovable.
- Une image commune à plusieurs langues est importée une fois par langue dans la médiathèque.
