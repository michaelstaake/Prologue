# Causette

[Read in English](README.md)

Causette donne aux groupes un espace pour discuter, partager des fichiers et ranger des documents sur un hébergement web mutualisé. Vous pouvez l’installer vous-même avec un navigateur et le panneau de votre hébergeur. Causette propose des messages directs, des groupes, des publications, des sondages et des appels audio ou vidéo avec partage d’écran.

## Les nouveautés de Causette 2

- **Retrouver une conversation.** Appuyez sur `Ctrl+K` ou `Commande+K` pour rechercher une conversation par nom ou numéro. Ajoutez jusqu’à huit conversations aux Favoris, regroupez les non-lus en haut de la barre latérale ou choisissez **Marquer comme non lu** dans le menu d’une conversation pour y revenir plus tard.
- **Répondre dans un fil.** Ouvrez un fil depuis un message pour y répondre, modifier ou supprimer vos réponses, partager des fichiers ou réagir. La rubrique **Fils suivis** de la barre latérale permet de les retrouver. Une notification dans Causette ou une notification push Web peut ouvrir directement la réponse concernée.
- **Rechercher et enregistrer des messages.** Les filtres `from:`, `in:`, `before:`, `after:` et `on:` s’appliquent aux messages et aux réponses. Chaque résultat ouvre le message ou la réponse correspondante. Vos messages enregistrés restent privés et accessibles tant que vous avez accès à la conversation.
- **Reprendre un brouillon sur un autre navigateur.** Le texte saisi dans la zone de rédaction principale est enregistré par compte et par conversation. Si deux navigateurs modifient le même brouillon, vous pouvez choisir la version à conserver. Les messages envoyés apparaissent pendant la confirmation du serveur.
- **Partager des fichiers dans Documents.** La bibliothèque facultative propose des dossiers partagés, des filtres par nom et par format, des aperçus, des téléchargements et une date d’expiration. Vous pouvez donner un nom d’affichage à un document partagé tout en conservant son nom de fichier au téléchargement. La liste des documents d’un groupe renvoie aux messages d’origine. La suppression d’un dossier remet ses fichiers à la racine.
- **Suivre les envois et agrandir les vidéos.** La zone de rédaction indique la progression des envois et le traitement des fichiers par le serveur, y compris après un glisser-déposer. Les vidéos s’ouvrent en format compact, avec une vue large, le plein écran et le téléchargement. Les formats MP4, WebM et MKV peuvent être activés dans les réglages. La lecture dépend du navigateur et des codecs du fichier.
- **Faire un tirage au sort.** Utilisez `/hasard rouge, bleu` pour tirer un choix, ou `/hasard membres` dans un groupe pour tirer un membre actuel. Le résultat apparaît dans la conversation.
- **Adapter l’interface.** Suivez le thème de votre appareil ou choisissez le vôtre. Réglez l’espacement des messages, la largeur des conversations, l’affichage des miniatures et des non-lus. Les réglages courants s’enregistrent à mesure. L’interface, les notifications et les courriels du compte sont disponibles en français et en anglais. Les catalogues se modifient avec Poedit.

L’[inventaire des fonctionnalités de Causette 2](docs/v2-feature-coverage.md), la [couverture fonctionnelle](docs/functional-coverage.md) et le [suivi des vérifications de sécurité](docs/security-verification.md) sont en anglais.

## Hébergement

Causette fonctionne sur un hébergement mutualisé avec Apache, PHP et MySQL. Un navigateur, le panneau d’hébergement, un gestionnaire de base de données et un outil de transfert de fichiers suffisent pour l’installer, le mettre à jour et le restaurer.

Servez `public_html/` en HTTPS. Placez `storage/` à côté, hors de la racine web, sans alias Apache. Causette sert les pièces jointes, les avatars et les émojis. Utilisez un compte MySQL dédié à la base de Causette.

Causette demande PHP 8.4 ou une version ultérieure. L’intégration continue vérifie PHP 8.4, 8.5 et 8.6. Répétez l’installation et la mise à jour sur un site de recette distinct à partir du ZIP vérifié. Le ZIP contient les ressources compilées, les dépendances d’exécution, les empreintes des fichiers et l’inventaire des dépendances.

Cette version de développement utilise le schéma `1.0.13`. Vérifiez les droits nécessaires selon votre schéma de départ avant d’ouvrir `/update`. [Mettre à jour vers Causette 2](docs/maintenance.md#update-to-causette-2)

[Installation et reprise de l’installation](docs/install.md) · [Import d’une sauvegarde du projet amont](docs/import.md) · [Sauvegarde, mise à jour et restauration](docs/maintenance.md)

## Vérifications de développement

Dans une copie Git avec PHP et Node.js, lancez les vérifications du code source.

```sh
node scripts/check-syntax.mjs
node --test tests/source-distribution.test.mjs
```

Si `php` ne figure pas dans `PATH`, indiquez le chemin de l’exécutable avec `CAUSETTE_PHP`. L’installation, la mise à jour et les parcours navigateur font l’objet de tests d’intégration distincts.

Pour traduire Causette avec Poedit, consultez le [guide de traduction](docs/localization.md#contribute-a-translation).

## Licence et projet amont

Causette est un fork de [Prologue v1.0.1](https://github.com/michaelstaake/Prologue), de Michael Staake et des contributeurs du projet. Causette 2 ajoute notamment les fils de discussion, les documents partagés et les brouillons synchronisés entre navigateurs. Consultez la [licence GPL](LICENSE), les notices des composants et les [références conservées au projet amont](docs/branding.md).
